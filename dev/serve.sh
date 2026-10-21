#!/bin/sh
# Local radiance-pos on http://127.0.0.1:8096/<shop>/ (dev/tenants/<shop>/.env).
# This laptop's PHP 8.4 has no pdo_mysql package (no sudo): the extension unpacked under
# ~/.local/share/rentusbcd-mysql/php-ext is added with PHP_INI_SCAN_DIR. With php8.4-mysql installed, not needed.
cd "$(dirname "$0")/.." || exit 1
[ -d "$HOME/.local/share/rentusbcd-mysql/php-ext/conf.d" ] && export PHP_INI_SCAN_DIR=":$HOME/.local/share/rentusbcd-mysql/php-ext/conf.d"
exec php -S 127.0.0.1:8096 dev/router.php
