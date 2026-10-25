<?php
/*
 * The shop's database, from its .env (DECISIONS.md: SQLite):
 * - SQLite (the default): DB_PATH, or pos.sqlite in the shop's settings folder (RPOS_TENANT_DIR);
 * - MySQL only while a shop has not been copied over yet: DB_DRIVER=mysql, or MYSQL_DB_NAME set without DB_DRIVER
 *   (MYSQL_HOST_NAME may be host:port).
 */
$rpos_env = $GLOBALS['rpos_env'] ?? [];
$rpos_driver = strtolower((string) ($rpos_env['DB_DRIVER'] ?? (empty($rpos_env['MYSQL_DB_NAME']) ? 'sqlite' : 'mysql')));

if ($rpos_driver === 'mysql') {
    $rpos_host = $rpos_env['MYSQL_HOST_NAME'] ?? 'localhost';
    $rpos_port = '3306';
    if (strpos($rpos_host, ':') !== false) {
        [$rpos_host, $rpos_port] = explode(':', $rpos_host, 2);
    }
    $databases = [
        'default' => [
            'driver' => 'mysql',
            'host' => $rpos_host,
            'port' => $rpos_port,
            'user' => $rpos_env['MYSQL_USERNAME'] ?? '',
            'password' => $rpos_env['MYSQL_PASSWORD'] ?? '',
            'database' => $rpos_env['MYSQL_DB_NAME'] ?? '',
        ],
    ];
} else {
    $databases = [
        'default' => [
            'driver' => 'sqlite',
            'path' => !empty($rpos_env['DB_PATH']) ? $rpos_env['DB_PATH'] : (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/pos.sqlite' : ''),
            // SQLITE_MMAP_MB: read the file through memory-mapped I/O, up to this many MB (#117; off when unset, a value
            // that is not a whole number from 1 to 2047 is ignored: Db::mmap_bytes; DECISIONS.md: SQLite)
            'mmap_mb' => $rpos_env['SQLITE_MMAP_MB'] ?? null,
        ],
    ];
}
