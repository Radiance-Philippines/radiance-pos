<?php
/*
 * The domain services (core/, namespace Radiance\): plain PHP with no framework calls, so the money, tax and
 * stock rules can be tested on their own (tests/). Loaded by config/config.php before anything else.
 */
spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'Radiance\\', 9) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 9)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once __DIR__ . '/helpers.php';
