#!/bin/sh
# Golden master, step 1: a scratch copy of RadOSPOS and its throwaway databases.
#
#   tests/golden/harness/setup.sh
#
# What it does (nothing outside GM_ROOT and the ospos_gm_* databases is written):
#   1. copies RadOSPOS (application/, public/index.php, vendor/) into $GM_ROOT/ospos, gives it its own .env, and adds
#      the harness controllers (harness/reference/*.php) to its application/controllers/;
#   2. dumps the STRUCTURE of $SOURCE_DB (read only, a real shop copy) and builds ospos_gm_base from it: the shop's
#      reference rows (app_config, modules, permissions, stock locations, tax tables, reward packages, dinner tables)
#      with secrets blanked, plus one synthetic employee (person 1) holding every grant;
#   3. clones ospos_gm_base into ospos_gm_w1 .. ospos_gm_w$WORKERS, one database per parallel runner.
#
# Settings (environment): OSPOS_SRC, GM_ROOT, SOURCE_DB, WORKERS, PHP74, MYSQL_BIN, GM_SOCKET.
set -eu

HARNESS_DIR=$(cd "$(dirname "$0")" && pwd)
OSPOS_SRC=${OSPOS_SRC:-/home/bassi/Github/RadOSPOS-rel}
GM_ROOT=${GM_ROOT:-/tmp/claude-1000/gm}
SOURCE_DB=${SOURCE_DB:-ospos_pgt}
WORKERS=${WORKERS:-4}
PHP74=${PHP74:-/home/bassi/.local/share/ospos-dev/php74.sh}
MYSQL_BIN=${MYSQL_BIN:-/home/bassi/.local/share/ospos-dev/mariadb/bin}
GM_SOCKET=${GM_SOCKET:-/home/bassi/.local/share/ospos-dev/run/mysql.sock}

case "$GM_ROOT" in
    /tmp/*|/var/tmp/*|"$HOME"/.cache/*) ;;
    *) echo "GM_ROOT must be a scratch directory (/tmp, /var/tmp or ~/.cache), not $GM_ROOT" >&2; exit 2 ;;
esac

SQL="$MYSQL_BIN/mariadb -S $GM_SOCKET -uroot"
DUMP="$MYSQL_BIN/mariadb-dump -S $GM_SOCKET -uroot"

echo "== 1. scratch copy of $OSPOS_SRC in $GM_ROOT/ospos"
rm -rf "$GM_ROOT/ospos"
mkdir -p "$GM_ROOT/ospos/public" "$GM_ROOT/ospos/logs" "$GM_ROOT/runs"
cp -a "$OSPOS_SRC/application" "$GM_ROOT/ospos/application"
cp -a "$OSPOS_SRC/public/index.php" "$GM_ROOT/ospos/public/index.php"
cp -a "$OSPOS_SRC/composer.json" "$GM_ROOT/ospos/composer.json"
cp -rL "$OSPOS_SRC/vendor" "$GM_ROOT/ospos/vendor"
rm -f "$GM_ROOT/ospos/application/config/.env"
cp "$HARNESS_DIR"/ospos/*.php "$GM_ROOT/ospos/application/controllers/"

# The database name is set per runner by boot.php (MYSQL_DB_NAME); phpdotenv is immutable, so it is not overwritten.
cat > "$GM_ROOT/ospos/application/config/.env" <<EOF
CI_ENV=production
ENCRYPTION_KEY=0000000000000000000000000000000000000000000000000000000000000000
MYSQL_HOST_NAME=$GM_SOCKET
MYSQL_USERNAME=root
MYSQL_PASSWORD=
MYSQL_DB_NAME=ospos_gm_w1
LOG_DB_ENABLED=false
LOG_THRESHOLD=1
RADIANCE_OSPOS_STAY_PAID=true
EOF

# Which OSPOS this is: the commit of the source checkout and a hash of every file under application/.
src_git="$OSPOS_SRC/.git"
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
app_hash=$(cd "$GM_ROOT/ospos/application" && find . -type f -name '*.php' ! -path './controllers/Golden_*' | LC_ALL=C sort | xargs sha256sum | sha256sum | cut -c1-16)
php_version=$("$PHP74" -r 'echo PHP_VERSION, " ICU ", INTL_ICU_VERSION;')
db_version=$($SQL -N -e 'SELECT VERSION()')
cat > "$GM_ROOT/ospos/GOLDEN_SOURCE.json" <<EOF
{"ospos_source": "$OSPOS_SRC", "ospos_commit": "$commit", "application_sha256_16": "$app_hash", "php": "$php_version", "database": "MariaDB $db_version", "source_db_structure": "$SOURCE_DB"}
EOF
cat "$GM_ROOT/ospos/GOLDEN_SOURCE.json"

echo "== 2. ospos_gm_base from the structure of $SOURCE_DB"
$DUMP --no-data --skip-triggers --skip-comments --skip-add-locks "$SOURCE_DB" | sed -e 's/ AUTO_INCREMENT=[0-9]*//' > "$GM_ROOT/structure.sql"
$SQL -e 'DROP DATABASE IF EXISTS ospos_gm_base; CREATE DATABASE ospos_gm_base CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci'
$SQL ospos_gm_base < "$GM_ROOT/structure.sql"
$SQL ospos_gm_base <<EOF
SET FOREIGN_KEY_CHECKS = 0;
INSERT INTO ospos_app_config SELECT * FROM $SOURCE_DB.ospos_app_config;
INSERT INTO ospos_modules SELECT * FROM $SOURCE_DB.ospos_modules;
INSERT INTO ospos_permissions SELECT * FROM $SOURCE_DB.ospos_permissions;
INSERT INTO ospos_stock_locations SELECT * FROM $SOURCE_DB.ospos_stock_locations;
INSERT INTO ospos_customers_packages SELECT * FROM $SOURCE_DB.ospos_customers_packages;
INSERT INTO ospos_dinner_tables SELECT * FROM $SOURCE_DB.ospos_dinner_tables;
INSERT INTO ospos_tax_categories SELECT * FROM $SOURCE_DB.ospos_tax_categories;
INSERT INTO ospos_tax_codes SELECT * FROM $SOURCE_DB.ospos_tax_codes;
INSERT INTO ospos_tax_jurisdictions SELECT * FROM $SOURCE_DB.ospos_tax_jurisdictions;
INSERT INTO ospos_tax_rates SELECT * FROM $SOURCE_DB.ospos_tax_rates;
INSERT INTO ospos_migrations SELECT * FROM $SOURCE_DB.ospos_migrations;
-- no secrets or shop identity in the throwaway copy
UPDATE ospos_app_config SET value = '' WHERE \`key\` IN ('smtp_pass', 'smtp_user', 'smtp_host', 'msg_pwd', 'msg_uid', 'msg_src',
    'mailchimp_api_key', 'mailchimp_list_id', 'gcaptcha_secret_key', 'gcaptcha_site_key', 'email', 'phone', 'fax', 'website',
    'tax_id', 'business_tin', 'business_min', 'business_sn', 'provider_tin', 'provider_name', 'provider_address',
    'provider_accreditation', 'provider_ptu_no', 'company_logo');
UPDATE ospos_app_config SET value = 'Golden Master Shop' WHERE \`key\` = 'company';
UPDATE ospos_app_config SET value = 'Golden Street' WHERE \`key\` = 'address';
UPDATE ospos_app_config SET value = '0' WHERE \`key\` = 'gcaptcha_enable';
-- the cashier: person 1, every grant (a one-location shop, as the source)
INSERT INTO ospos_people (person_id, first_name, last_name, gender, phone_number, email, address_1, address_2, city, state, zip, country, comments)
    VALUES (1, 'Golden', 'Cashier', NULL, '', '', '', '', '', '', '', '', '');
INSERT INTO ospos_employees (username, password, person_id, deleted, hash_version) VALUES ('golden', '-', 1, 0, 2);
INSERT INTO ospos_grants (permission_id, person_id, menu_group) SELECT permission_id, 1, 'home' FROM ospos_permissions;
SET FOREIGN_KEY_CHECKS = 1;
EOF

echo "== 3. runner databases ospos_gm_w1 .. ospos_gm_w$WORKERS"
i=1
while [ "$i" -le "$WORKERS" ]; do
    db="ospos_gm_w$i"
    $SQL -e "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci"
    $SQL "$db" < "$GM_ROOT/structure.sql"
    i=$((i + 1))
done
echo "$WORKERS" > "$GM_ROOT/WORKERS"
echo "setup done: $GM_ROOT/ospos, ospos_gm_base, ospos_gm_w1..$WORKERS"
