#!/bin/sh
# Report golden master, step 1: a scratch copy of the reference app that reads a shop's MySQL copy and can never write it.
#
#   REF_SRC=<reference checkout> DATASETS="pgt=<database> hss=<database>" MYSQL_BIN=<mariadb bin> RG_SOCKET=<socket> \
#       PHP74=<php 7.4> tests/reports-golden/setup.sh
#
# What it does (nothing outside RG_ROOT, the fixtures folder and one MariaDB account is written):
#   1. copies the reference app (application/, public/index.php, vendor/) into $RG_ROOT/app (a scratch folder, never a
#      repository), gives it its own .env and adds the harness controller (harness/Rg_reports.php);
#   2. creates (or refreshes) the MariaDB account $RO_USER with SELECT and CREATE TEMPORARY TABLES only, on the
#      shop copies named in DATASETS. The reference app's report models build MEMORY temporary tables (and UPDATE one of them),
#      which MariaDB refuses inside a READ ONLY transaction; an account without INSERT/UPDATE/DELETE/DDL rights on
#      the shop's tables gives the same guarantee: the recorder cannot change a shop row.
#
# Settings (environment): REF_SRC, DATASETS ("name=database ..."), MYSQL_BIN, RG_SOCKET, PHP74 (required); RG_ROOT,
# FIXTURES, RO_USER; REF_ENV_EXTRA, extra lines for the reference app's .env (the switches it needs to run as a paid,
# open shop).
set -eu

HARNESS_DIR=$(cd "$(dirname "$0")" && pwd)
REF_SRC=${REF_SRC:?set REF_SRC to the reference checkout}
RG_ROOT=${RG_ROOT:-/tmp/claude-1000/rg}
FIXTURES=${FIXTURES:-$HOME/.local/share/radiance-pos-bench/report-fixtures}
DATASETS=${DATASETS:?set DATASETS to "name=database ..." (the shop copies)}
RO_USER=${RO_USER:-rpos_report_ro}
MYSQL_BIN=${MYSQL_BIN:?set MYSQL_BIN to the MariaDB bin folder}
RG_SOCKET=${RG_SOCKET:?set RG_SOCKET to the MariaDB socket}
PHP74=${PHP74:?set PHP74 to a PHP 7.4 binary}
REF_ENV_EXTRA=${REF_ENV_EXTRA:-}

case "$RG_ROOT" in
    /tmp/*|/var/tmp/*|"$HOME"/.cache/*) ;;
    *) echo "RG_ROOT must be a scratch directory (/tmp, /var/tmp or ~/.cache), not $RG_ROOT" >&2; exit 2 ;;
esac

SQL="$MYSQL_BIN/mariadb -S $RG_SOCKET -uroot"

echo "== 1. scratch copy of $REF_SRC in $RG_ROOT/app"
rm -rf "$RG_ROOT/app"
mkdir -p "$RG_ROOT/app/public" "$RG_ROOT/app/logs" "$FIXTURES"
chmod 700 "$FIXTURES"
cp -a "$REF_SRC/application" "$RG_ROOT/app/application"
cp -a "$REF_SRC/public/index.php" "$RG_ROOT/app/public/index.php"
cp -a "$REF_SRC/composer.json" "$RG_ROOT/app/composer.json"
cp -rL "$REF_SRC/vendor" "$RG_ROOT/app/vendor"
rm -f "$RG_ROOT/app/application/config/.env"
cp "$HARNESS_DIR/harness/Rg_reports.php" "$RG_ROOT/app/application/controllers/Rg_reports.php"

# the read-only account's password lives next to the fixtures (outside git), made once
PASS_FILE="$FIXTURES/.ro-password"
if [ ! -s "$PASS_FILE" ]; then
    umask 077
    head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$PASS_FILE"
fi
RO_PASS=$(cat "$PASS_FILE")

# The database is set per request by boot.php (MYSQL_DB_NAME); phpdotenv is immutable, so a value set first wins.
cat > "$RG_ROOT/app/application/config/.env" <<EOF
CI_ENV=production
ENCRYPTION_KEY=0000000000000000000000000000000000000000000000000000000000000000
MYSQL_HOST_NAME=$RG_SOCKET
MYSQL_USERNAME=$RO_USER
MYSQL_PASSWORD=$RO_PASS
MYSQL_DB_NAME=none
LOG_DB_ENABLED=false
LOG_THRESHOLD=1
$REF_ENV_EXTRA
EOF
chmod 600 "$RG_ROOT/app/application/config/.env"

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
    if [ "$commit" = unknown ] && [ -z "$ref" ]; then commit=$(cat "$gitdir/HEAD"); fi
elif [ -d "$src_git" ]; then
    ref=$(sed -n 's/^ref: //p' "$src_git/HEAD")
    if [ -n "$ref" ] && [ -f "$src_git/$ref" ]; then commit=$(cat "$src_git/$ref"); fi
fi
app_hash=$(cd "$RG_ROOT/app/application" && find . -type f -name '*.php' ! -path './controllers/Rg_*' | LC_ALL=C sort | xargs sha256sum | sha256sum | cut -c1-16)
php_version=$("$PHP74" -r 'echo PHP_VERSION, " ICU ", INTL_ICU_VERSION;')
db_version=$($SQL -N -e 'SELECT VERSION()')

echo "== 2. read-only account $RO_USER (SELECT, CREATE TEMPORARY TABLES)"
$SQL -e "CREATE USER IF NOT EXISTS '$RO_USER'@'localhost' IDENTIFIED BY '$RO_PASS'; ALTER USER '$RO_USER'@'localhost' IDENTIFIED BY '$RO_PASS';"
dbs=""
for pair in $DATASETS; do
    db=${pair#*=}
    dbs="$dbs $db"
    $SQL -e "GRANT SELECT, CREATE TEMPORARY TABLES ON \`$db\`.* TO '$RO_USER'@'localhost';"
done
$SQL -e "SHOW GRANTS FOR '$RO_USER'@'localhost';"

cat > "$RG_ROOT/app/RG_SOURCE.json" <<EOF
{"reference_source": "<reference checkout>", "reference_commit": "$commit", "application_sha256_16": "$app_hash", "php": "$php_version", "database": "MariaDB $db_version", "account": "$RO_USER (SELECT, CREATE TEMPORARY TABLES on$dbs)"}
EOF
cat "$RG_ROOT/app/RG_SOURCE.json"
echo "setup done: $RG_ROOT/app; fixtures go to $FIXTURES"
