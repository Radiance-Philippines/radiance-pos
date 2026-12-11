<?php
/*
 * Radiance SDK for PHP (github.com/Radiance-Philippines/radiance-sdk, MIT; Packagist radiance/sdk), copied here
 * because this app has no Composer: namespace Radiance\Sdk\ in src/. The version is in VERSION; update it with
 * tools/radiance-sdk-update.sh <tag>, never by hand. The Laravel provider is left out (this app is not Laravel).
 */
spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'Radiance\\Sdk\\', 13) !== 0) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 13)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
