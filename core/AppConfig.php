<?php
namespace Radiance;

/**
 * The shop's settings table ({app_config}: key, value), read once per request. The same rows old OSPOS uses,
 * so a setting changed in either app holds in both.
 */
final class AppConfig
{
    /** @var array<string, string>|null */
    private static ?array $values = null;

    /** @param object $db modules/db Db (select) */
    public static function load(object $db): void
    {
        self::$values = [];
        foreach ($db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
            self::$values[(string) $row['key']] = (string) $row['value'];
        }
    }

    /** For tests and for a page that already has the values */
    public static function set_all(array $values): void
    {
        self::$values = array_map('strval', $values);
    }

    public static function get(string $key, string $default = ''): string
    {
        if (self::$values === null) {
            throw new \LogicException('radiance-pos: AppConfig::load() first');
        }

        return self::$values[$key] ?? $default;
    }

    public static function enabled(string $key): bool
    {
        $value = strtolower(self::get($key));

        return $value !== '' && $value !== '0' && $value !== 'false';
    }
}
