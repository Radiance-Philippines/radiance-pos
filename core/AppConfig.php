<?php
namespace Radiance;

/**
 * The shop's settings table ({app_config}: key, value), read once per request. A switch of a feature the admin has off
 * (core/Features::SWITCHES: Time clock, E-wallets, Invoice) reads as '0' here while it's off; its value is kept as it is.
 */
final class AppConfig
{
    /** @var array<string, string>|null */
    private static ?array $values = null;

    /** @param object $db modules/db Db (select) */
    public static function load(object $db): void
    {
        DeployedConfig::forget();
        self::$values = [];
        foreach ($db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
            self::$values[(string) $row['key']] = (string) $row['value'];
        }
    }

    /** For tests and for a page that already has the values */
    public static function set_all(array $values): void
    {
        DeployedConfig::forget();
        self::$values = array_map('strval', $values);
    }

    public static function get(string $key, string $default = ''): string
    {
        if (self::$values === null) {
            throw new \LogicException('radiance-pos: AppConfig::load() first');
        }
        // the admin has its feature off (#326): the shop's own switch matters only while the feature is on
        if (isset(Features::SWITCHES[$key]) && Features::masked($key)) {
            return '0';
        }

        // what Radiance Flow deployed for the shop wins (core/DeployedConfig, #393); never a secret
        $deployed = DeployedConfig::app_config();
        if (isset($deployed[$key])) {
            return $deployed[$key];
        }

        return self::$values[$key] ?? $default;
    }

    public static function enabled(string $key): bool
    {
        $value = strtolower(self::get($key));

        return $value !== '' && $value !== '0' && $value !== 'false';
    }
}
