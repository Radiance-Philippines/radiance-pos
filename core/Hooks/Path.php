<?php
namespace Radiance\Hooks;

/**
 * Reading a webhook's payload (#382): the body as JSON or an urlencoded form, a field by its dotted path ("order.id",
 * "lines.0.sku"), a template with {paths} in it ("Order {order.id} from {customer.name}"), and a payload shown with its
 * secrets masked. Plain PHP, no framework, unit-tested (tests/HooksPathTest.php).
 */
final class Path
{
    /** What replaces a secret's value on screen */
    public const MASK = '••••••';

    /** A key holding one of these words is a secret: its value is never shown (the delivery's detail) */
    private const SECRET_KEY = '/pass|secret|token|key|auth|card|cvv|cvc|pin\b|otp|signature|sig\b/i';

    /**
     * The body as an array: JSON (an object or a list) or an urlencoded form; null when it is neither (or is a JSON
     * scalar). $content_type only chooses where it is ambiguous.
     * @return array<mixed>|null
     */
    public static function parse(string $body, string $content_type): ?array
    {
        $type = strtolower(trim(explode(';', $content_type)[0]));
        if ($type === 'application/x-www-form-urlencoded') {
            parse_str($body, $form);

            return $form === [] ? null : $form;
        }
        if ($type === 'multipart/form-data') {
            return null;
        }
        $json = json_decode($body, true);

        return is_array($json) ? $json : null;
    }

    /**
     * The value at a dotted path, or null when the path is not there. A segment is a key, or an index into a list.
     * @param array<mixed> $data
     */
    public static function get(array $data, string $path): mixed
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }
        $at = $data;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($at) || !array_key_exists($segment, $at)) {
                return null;
            }
            $at = $at[$segment];
        }

        return $at;
    }

    /**
     * Text for a mapping entry: a path (its scalar value as text) or, when the entry has {paths} in it, a template
     * with each filled from the data (a missing part is left out). null: nothing there.
     * @param array<mixed> $data
     */
    public static function text(array $data, mixed $spec): ?string
    {
        if (!is_string($spec) || trim($spec) === '') {
            return null;
        }
        if (str_contains($spec, '{')) {
            $filled = false;
            $out = (string) preg_replace_callback('/\{([^{}]+)\}/', static function (array $m) use ($data, &$filled): string {
                $value = self::get($data, $m[1]);
                if (!is_scalar($value) || $value === '') {
                    return '';
                }
                $filled = true;

                return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }, $spec);

            return $filled && trim($out) !== '' ? trim($out) : null;
        }
        $value = self::get($data, $spec);
        if (!is_scalar($value) || $value === '') {
            return null;
        }

        return is_bool($value) ? ($value ? 'true' : 'false') : trim((string) $value);
    }

    /**
     * The payload for the screen: pretty JSON with every secret-looking key's value masked (at any depth), or for a body
     * that is not JSON or a form its first characters with the same words masked
     * @return array{0: string, 1: bool} the text, and whether it was read as data
     */
    public static function pretty(string $body, string $content_type): array
    {
        $data = self::parse($body, $content_type);
        if ($data === null) {
            $text = mb_substr($body, 0, 4000);
            $text = (string) preg_replace('/("?[A-Za-z_-]*(?:pass|secret|token|key|auth|card|cvv|cvc|otp|signature)[A-Za-z_-]*"?\s*[:=]\s*)("[^"]*"|[^\s,&}]+)/i', '$1' . self::MASK, $text);

            return [$text, false];
        }

        return [(string) json_encode(self::masked($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), true];
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function masked(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key) === 1) {
                $data[$key] = is_array($value) ? [self::MASK] : self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = self::masked($value);
            }
        }

        return $data;
    }

    /** A path as the mapping form accepts it: letters, digits, dots, dashes and underscores; or a template of them */
    public static function valid(string $spec): bool
    {
        $spec = trim($spec);
        if ($spec === '' || mb_strlen($spec) > 200) {
            return false;
        }
        if (str_contains($spec, '{')) {
            return preg_match('/\{[A-Za-z0-9_.\-]+\}/', $spec) === 1;
        }

        return preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $spec) === 1;
    }
}
