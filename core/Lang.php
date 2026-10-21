<?php
namespace Radiance;

/**
 * OSPOS's own wording: language/<code>/<file>_lang.php are RadOSPOS's language files as they are
 * ($lang['key'] = '...'), so every label reads the way the shops know it. en-US is the fallback.
 */
final class Lang
{
    /** @var array<string, string> */
    private static array $lines = [];
    /** @var array<string, bool> */
    private static array $loaded = [];
    private static string $code = 'en-US';

    public static function use(string $code): void
    {
        $code = preg_replace('/[^A-Za-z-]/', '', $code);
        self::$code = is_dir(self::dir($code)) ? $code : 'en-US';
    }

    public static function load(string $file): void
    {
        $file = preg_replace('/[^a-z_]/', '', $file);
        if (isset(self::$loaded[$file])) {
            return;
        }
        self::$loaded[$file] = true;
        foreach (array_unique(['en-US', self::$code]) as $code) {
            $path = self::dir($code) . '/' . $file . '_lang.php';
            if (is_file($path)) {
                $lang = [];
                include $path;
                self::$lines = array_merge(self::$lines, array_filter($lang, static fn ($v) => $v !== ''));
            }
        }
    }

    public static function line(string $key, string ...$args): string
    {
        $line = self::$lines[$key] ?? $key;

        return $args === [] ? $line : vsprintf(str_replace('%s', '%s', $line), $args);
    }

    private static function dir(string $code): string
    {
        return dirname(__DIR__) . '/language/' . $code;
    }
}
