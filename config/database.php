<?php
/* The shop's own database, from its .env (the same keys as OSPOS's tenant .env). */
$rpos_host = $GLOBALS['rpos_env']['MYSQL_HOST_NAME'] ?? 'localhost';
$rpos_port = '3306';
if (strpos($rpos_host, ':') !== false) {
    [$rpos_host, $rpos_port] = explode(':', $rpos_host, 2);
}
$databases = [
    'default' => [
        'host' => $rpos_host,
        'port' => $rpos_port,
        'user' => $GLOBALS['rpos_env']['MYSQL_USERNAME'] ?? '',
        'password' => $GLOBALS['rpos_env']['MYSQL_PASSWORD'] ?? '',
        'database' => $GLOBALS['rpos_env']['MYSQL_DB_NAME'] ?? '',
    ],
];
