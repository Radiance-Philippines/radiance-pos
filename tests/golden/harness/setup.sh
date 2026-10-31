#!/bin/sh
# Golden master, step 1: a scratch copy of the reference app and its throwaway databases.
#
#   REF_SRC=<reference checkout> SOURCE_DB=<shop copy> PHP74=<php 7.4> MYSQL_BIN=<mariadb bin> GM_SOCKET=<socket> \
#       tests/golden/harness/setup.sh
#
# What it does (nothing outside GM_ROOT and the golden_* databases is written):
#   1. copies the reference app (application/, public/index.php, vendor/) into $GM_ROOT/app, gives it its own .env,
#      and adds the harness controllers (harness/reference/*.php) to its application/controllers/;
#   2. dumps the STRUCTURE of $SOURCE_DB (read only, a real shop copy) and builds golden_base from it: the shop's
#      reference rows (app_config, modules, permissions, stock locations, tax tables, reward packages, dinner tables)
#      with secrets blanked, plus one synthetic employee (person 1) holding every grant;
#   3. clones golden_base into golden_w1 .. golden_w$WORKERS, one database per parallel runner.
#
# Settings (environment): REF_SRC, SOURCE_DB, PHP74, MYSQL_BIN, GM_SOCKET (required); GM_ROOT, WORKERS; REF_ENV_EXTRA,
# extra lines for the reference app's .env (the switches it needs to run as a paid, open shop). The shop copy's table
# prefix is read from the copy itself (the table that ends in app_config).
set -eu

HARNESS_DIR=$(cd "$(dirname "$0")" && pwd)
REF_SRC=${REF_SRC:?set REF_SRC to the reference checkout}
GM_ROOT=${GM_ROOT:-/tmp/claude-1000/gm}
SOURCE_DB=${SOURCE_DB:?set SOURCE_DB to the shop copy to take the structure from}
WORKERS=${WORKERS:-4}
PHP74=${PHP74:?set PHP74 to a PHP 7.4 binary}
MYSQL_BIN=${MYSQL_BIN:?set MYSQL_BIN to the MariaDB bin folder}
GM_SOCKET=${GM_SOCKET:?set GM_SOCKET to the MariaDB socket}
REF_ENV_EXTRA=${REF_ENV_EXTRA:-}

case "$GM_ROOT" in
    /tmp/*|/var/tmp/*|"$HOME"/.cache/*) ;;
    *) echo "GM_ROOT must be a scratch directory (/tmp, /var/tmp or ~/.cache), not $GM_ROOT" >&2; exit 2 ;;
esac

SQL="$MYSQL_BIN/mariadb -S $GM_SOCKET -uroot"
DUMP="$MYSQL_BIN/mariadb-dump -S $GM_SOCKET -uroot"

# the shop copy's table prefix (P): the name of its app_config table, less "app_config"
P=$($SQL -N -e "SELECT LEFT(table_name, LENGTH(table_name) - 10) FROM information_schema.tables WHERE table_schema = '$SOURCE_DB' AND table_name LIKE '%app\\_config' ORDER BY LENGTH(table_name) LIMIT 1")
[ -n "$P" ] || { echo "no app_config table in $SOURCE_DB" >&2; exit 2; }
mkdir -p "$GM_ROOT"
echo "$P" > "$GM_ROOT/PREFIX"

echo "== 1. scratch copy of $REF_SRC in $GM_ROOT/app"
rm -rf "$GM_ROOT/app"
mkdir -p "$GM_ROOT/app/public" "$GM_ROOT/app/logs" "$GM_ROOT/runs"
cp -a "$REF_SRC/application" "$GM_ROOT/app/application"
cp -a "$REF_SRC/public/index.php" "$GM_ROOT/app/public/index.php"
cp -a "$REF_SRC/composer.json" "$GM_ROOT/app/composer.json"
cp -rL "$REF_SRC/vendor" "$GM_ROOT/app/vendor"
rm -f "$GM_ROOT/app/application/config/.env"
cp "$HARNESS_DIR"/reference/*.php "$GM_ROOT/app/application/controllers/"

# The database name is set per runner by boot.php (MYSQL_DB_NAME); phpdotenv is immutable, so it is not overwritten.
cat > "$GM_ROOT/app/application/config/.env" <<EOF
CI_ENV=production
ENCRYPTION_KEY=0000000000000000000000000000000000000000000000000000000000000000
MYSQL_HOST_NAME=$GM_SOCKET
MYSQL_USERNAME=root
MYSQL_PASSWORD=
MYSQL_DB_NAME=golden_w1
LOG_DB_ENABLED=false
LOG_THRESHOLD=1
$REF_ENV_EXTRA
EOF

# Which build this is: the commit of the source checkout and a hash of every file under application/.
src_git="$REF_SRC/.git"
commit=unknown
if [ -f "$src_git" ]; then
    gitdir=$(sed -n 's/^gitdir: //p' "$src_git")
    ref=$(sed -n 's/^ref: //p' "$gitdir/HEAD")
    common=$(cat "$gitdir/commondir" 2>/dev/null || echo .)
    case "$common" in /*) ;; *) common="$gitdir/$common" ;; esac
    if [ -n "$ref" ] && [ -f "$common/$ref" ]; then commit=$(cat "$common/$ref"); fi
    if [ "$commit" = unknown ] && [ -n "$ref" ]; then commit=$(grep " $ref\$" "$common/packed-refs" | cut -d' ' -f1); fi
elif [ -d "$src_git" ]; then
    ref=$(sed -n 's/^ref: //p' "$src_git/HEAD")
    if [ -n "$ref" ] && [ -f "$src_git/$ref" ]; then commit=$(cat "$src_git/$ref"); fi
fi
app_hash=$(cd "$GM_ROOT/app/application" && find . -type f -name '*.php' ! -path './controllers/Golden_*' | LC_ALL=C sort | xargs sha256sum | sha256sum | cut -c1-16)
php_version=$("$PHP74" -r 'echo PHP_VERSION, " ICU ", INTL_ICU_VERSION;')
db_version=$($SQL -N -e 'SELECT VERSION()')
cat > "$GM_ROOT/app/GOLDEN_SOURCE.json" <<EOF
{"reference_source": "<reference checkout>", "reference_commit": "$commit", "application_sha256_16": "$app_hash", "php": "$php_version", "database": "MariaDB $db_version", "source_db_structure": "$SOURCE_DB"}
EOF
cat "$GM_ROOT/app/GOLDEN_SOURCE.json"

echo "== 2. golden_base from the structure of $SOURCE_DB"
$DUMP --no-data --skip-triggers --skip-comments --skip-add-locks "$SOURCE_DB" | sed -e 's/ AUTO_INCREMENT=[0-9]*//' > "$GM_ROOT/structure.sql"
$SQL -e 'DROP DATABASE IF EXISTS golden_base; CREATE DATABASE golden_base CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci'
$SQL golden_base < "$GM_ROOT/structure.sql"
$SQL golden_base <<EOF
SET FOREIGN_KEY_CHECKS = 0;
INSERT INTO ${P}app_config SELECT * FROM $SOURCE_DB.${P}app_config;
INSERT INTO ${P}modules SELECT * FROM $SOURCE_DB.${P}modules;
INSERT INTO ${P}permissions SELECT * FROM $SOURCE_DB.${P}permissions;
INSERT INTO ${P}stock_locations SELECT * FROM $SOURCE_DB.${P}stock_locations;
INSERT INTO ${P}customers_packages SELECT * FROM $SOURCE_DB.${P}customers_packages;
INSERT INTO ${P}dinner_tables SELECT * FROM $SOURCE_DB.${P}dinner_tables;
INSERT INTO ${P}tax_categories SELECT * FROM $SOURCE_DB.${P}tax_categories;
INSERT INTO ${P}tax_codes SELECT * FROM $SOURCE_DB.${P}tax_codes;
INSERT INTO ${P}tax_jurisdictions SELECT * FROM $SOURCE_DB.${P}tax_jurisdictions;
INSERT INTO ${P}tax_rates SELECT * FROM $SOURCE_DB.${P}tax_rates;
INSERT INTO ${P}migrations SELECT * FROM $SOURCE_DB.${P}migrations;
-- no secrets or shop identity in the throwaway copy
UPDATE ${P}app_config SET value = '' WHERE \`key\` IN ('smtp_pass', 'smtp_user', 'smtp_host', 'msg_pwd', 'msg_uid', 'msg_src',
    'mailchimp_api_key', 'mailchimp_list_id', 'gcaptcha_secret_key', 'gcaptcha_site_key', 'email', 'phone', 'fax', 'website',
    'tax_id', 'business_tin', 'business_min', 'business_sn', 'provider_tin', 'provider_name', 'provider_address',
    'provider_accreditation', 'provider_ptu_no', 'company_logo');
UPDATE ${P}app_config SET value = 'Golden Master Shop' WHERE \`key\` = 'company';
UPDATE ${P}app_config SET value = 'Golden Street' WHERE \`key\` = 'address';
UPDATE ${P}app_config SET value = '0' WHERE \`key\` = 'gcaptcha_enable';
-- the cashier: person 1, every grant (a one-location shop, as the source)
INSERT INTO ${P}people (person_id, first_name, last_name, gender, phone_number, email, address_1, address_2, city, state, zip, country, comments)
    VALUES (1, 'Golden', 'Cashier', NULL, '', '', '', '', '', '', '', '', '');
INSERT INTO ${P}employees (username, password, person_id, deleted, hash_version) VALUES ('golden', '-', 1, 0, 2);
INSERT INTO ${P}grants (permission_id, person_id, menu_group) SELECT permission_id, 1, 'home' FROM ${P}permissions;
SET FOREIGN_KEY_CHECKS = 1;
EOF

echo "== 3. runner databases golden_w1 .. golden_w$WORKERS"
i=1
while [ "$i" -le "$WORKERS" ]; do
    db="golden_w$i"
    $SQL -e "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci"
    $SQL "$db" < "$GM_ROOT/structure.sql"
    i=$((i + 1))
done
echo "$WORKERS" > "$GM_ROOT/WORKERS"
echo "setup done: $GM_ROOT/app, golden_base, golden_w1..$WORKERS"
