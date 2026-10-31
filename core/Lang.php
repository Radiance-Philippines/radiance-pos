<?php
namespace Radiance;

/**
 * OSPOS's own wording: language/<code>/<file>_lang.php are RadOSPOS's language files as they are
 * ($lang['key'] = '...'), so every label reads the way the shops know it. en-US is the fallback.
 */
final class Lang
{
    /**
     * The languages radiance-pos speaks (owner, 2026-10-25: "we only support 3 languages right now", #90), the one list
     * Settings > Wika at rehiyon, Profile and the employee form offer: "<code>:<CodeIgniter folder name>" => the name
     * shown, in that language's own words. A language is added with ONE line here plus its folder language/<code>/
     * (the same files as en-US); a choice whose folder is missing falls back to English (use()).
     */
    public const SUPPORTED = [
        'en-US:english' => 'English',
        'tl-PH:talong' => 'Taglish',
    ];

    /** @var array<string, string> */
    private static array $lines = [];
    /** @var array<string, bool> */
    private static array $loaded = [];
    /** @var array<string, array<string, string>> in()'s lines, per "<code>/<file>" */
    private static array $other = [];
    private static string $code = 'en-US';

    public static function use(string $code): void
    {
        $code = preg_replace('/[^A-Za-z-]/', '', $code);
        self::$code = is_dir(self::dir($code)) ? $code : 'en-US';
    }

    /** The language in use after the fallback (en-US when the asked one has no folder): the page's lang attribute */
    public static function code(): string
    {
        return self::$code;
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

    /**
     * A line with its placeholders filled: OSPOS's numbered %1, %2 (most OSPOS lines) or printf's %s (radiance-pos's
     * own). A line whose placeholders do not fit the arguments comes back unfilled rather than failing the page.
     */
    public static function line(string $key, string ...$args): string
    {
        return self::fill(self::$lines[$key] ?? $key, $args);
    }

    /**
     * A line in a language other than the page's, the page's own left as it is (a phone alert in its person's language,
     * core/Push): language/<code>/<file>_lang.php over en-US's, filled as line() does
     */
    public static function in(string $code, string $file, string $key, string ...$args): string
    {
        $code = (string) preg_replace('/[^A-Za-z-]/', '', $code);
        $code = $code !== '' && is_dir(self::dir($code)) ? $code : 'en-US';
        $file = (string) preg_replace('/[^a-z_]/', '', $file);
        $id = $code . '/' . $file;
        if (!isset(self::$other[$id])) {
            self::$other[$id] = [];
            foreach (array_unique(['en-US', $code]) as $c) {
                $path = self::dir($c) . '/' . $file . '_lang.php';
                if (is_file($path)) {
                    $lang = [];
                    include $path;
                    self::$other[$id] = array_merge(self::$other[$id], array_filter($lang, static fn ($v) => $v !== ''));
                }
            }
        }

        return self::fill(self::$other[$id][$key] ?? $key, $args);
    }

    /** @param list<string> $args */
    private static function fill(string $line, array $args): string
    {
        if ($args === []) {
            return $line;
        }
        // printf's own numbered form (%1$s) goes to vsprintf; OSPOS's bare %1, %2 are filled here
        if (preg_match('/%[1-9][0-9]?(?!\$)/', $line) && !preg_match('/%[1-9][0-9]?\$/', $line)) {
            return (string) preg_replace_callback('/%([1-9][0-9]?)/', static fn (array $m): string => $args[(int) $m[1] - 1] ?? $m[0], $line);
        }
        try {
            return vsprintf($line, $args);
        } catch (\ValueError | \ArgumentCountError) {
            return $line;
        }
    }

    private static function dir(string $code): string
    {
        return dirname(__DIR__) . '/language/' . $code;
    }
}
