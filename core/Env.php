<?php
namespace Radiance;

/**
 * A shop's settings file (tenants/<slug>/.env), read without Composer.
 *
 * The keys and quoting are the ones the OSPOS shared core already uses (phpdotenv style: KEY=value,
 * 'literal', "escaped \" \\ \$"), so a shop moving to radiance-pos keeps its .env: MYSQL_HOST_NAME,
 * MYSQL_USERNAME, MYSQL_PASSWORD, MYSQL_DB_NAME, ENCRYPTION_KEY, plus BASE_URL and DB_PREFIX.
 */
final class Env
{
    /** @return array<string, string> */
    public static function parse(string $text): array
    {
        $values = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (strncmp($line, 'export ', 7) === 0) {
                $line = trim(substr($line, 7));
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }
            $values[$key] = self::value(trim(substr($line, $eq + 1)));
        }

        return $values;
    }

    /** @return array<string, string> */
    public static function load(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('radiance-pos: no settings file at ' . $path);
        }

        return self::parse((string) file_get_contents($path));
    }

    private static function value(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        $quote = $raw[0];
        if ($quote === "'" || $quote === '"') {
            $end = strrpos($raw, $quote);
            $inner = $end > 0 ? substr($raw, 1, $end - 1) : substr($raw, 1);
            if ($quote === "'") {
                return $inner;
            }

            return preg_replace_callback('/\\\\(.)/s', static function (array $m): string {
                switch ($m[1]) {
                    case 'n':
                        return "\n";
                    case 'r':
                        return "\r";
                    case 't':
                        return "\t";
                    default:
                        return $m[1];
                }
            }, $inner);
        }
        // unquoted: a " #" starts a comment
        $hash = strpos($raw, ' #');

        return rtrim($hash === false ? $raw : substr($raw, 0, $hash));
    }
}
