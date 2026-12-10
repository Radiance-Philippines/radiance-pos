<?php
namespace Radiance;

/**
 * A shop's brand colour, read from its logo (owner, 2026-10-25: "if theres a brand logo is it possible to use it???
 * and make the theme relative to the brand???", #79): the customer email takes it for its header, its labels and the
 * footer's tint. No logo, or a logo with no colour, keeps Radiance's blue.
 * - The colour: the most common strong colour of the logo; white, near-white, black, greys and see-through pixels are
 *   left out (a logo's background and outlines are not its brand). A logo in black and grey only gets its dark grey.
 * - Always readable: darkened until white text on it has at least 4.5 : 1 (WCAG AA).
 * - Read once per logo file (its size and time), kept in the shop's cache folder.
 */
final class Brand
{
    public const DEFAULT = '#0369a1';

    /** The brand colour of a logo file, from the cache when that file was read before */
    public static function color(string $file, ?string $cache_dir = null): string
    {
        if (!is_file($file)) {
            return self::DEFAULT;
        }
        $key = $cache_dir !== null ? rtrim($cache_dir, '/') . '/brand-' . hash('sha256', $file . '|' . filesize($file) . '|' . filemtime($file)) . '.txt' : null;
        if ($key !== null && is_file($key)) {
            $hex = trim((string) @file_get_contents($key));
            if (preg_match('/^#[0-9a-f]{6}$/', $hex) === 1) {
                return $hex;
            }
        }
        $hex = self::from_logo($file) ?? self::DEFAULT;
        if ($key !== null && (is_dir($cache_dir) || @mkdir($cache_dir, 0700, true))) {
            @file_put_contents($key, $hex);
        }

        return $hex;
    }

    /** The logo's brand colour, readable under white text; null when the file is not a picture GD reads */
    public static function from_logo(string $file): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $data = @file_get_contents($file);
        $im = is_string($data) && $data !== '' ? @imagecreatefromstring($data) : false;
        if ($im === false) {
            return null;
        }
        $rgb = self::dominant($im);

        return $rgb === null ? null : self::readable(self::hex($rgb));
    }

    /**
     * The most common strong colour of a picture (its pixels on a grid of at most 80 x 80), averaged within its
     * colour group; or, with no strong colour, its most common dark one; null when it is all white or see-through
     * @return array{0: int, 1: int, 2: int}|null
     */
    public static function dominant(\GdImage $im): ?array
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $step = max(1, (int) ceil(max($w, $h) / 80));
        $strong = [];
        $dark = [];
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));
                if ($c['alpha'] > 64) {
                    continue; // see-through
                }
                [$hue, $sat, $light] = self::hsl($c['red'], $c['green'], $c['blue']);
                if ($light > .92) {
                    continue; // white, the background
                }
                if ($sat >= .25 && $light >= .12 && $light <= .88) {
                    $bucket = (int) floor($hue / 15);
                    $strong[$bucket][] = [$c['red'], $c['green'], $c['blue']];
                } elseif ($light < .5) {
                    $dark[] = [$c['red'], $c['green'], $c['blue']];
                }
            }
        }
        $pick = static function (array $pixels): array {
            $n = count($pixels);

            return [(int) round(array_sum(array_column($pixels, 0)) / $n), (int) round(array_sum(array_column($pixels, 1)) / $n), (int) round(array_sum(array_column($pixels, 2)) / $n)];
        };
        if ($strong !== []) {
            uasort($strong, static fn (array $a, array $b): int => count($b) <=> count($a));

            return $pick(reset($strong));
        }

        return $dark !== [] ? $pick($dark) : null;
    }

    /** The colour darkened (its lightness lowered) until white text on it has at least 4.5 : 1 */
    public static function readable(string $hex): string
    {
        [$r, $g, $b] = self::rgb($hex);
        [$hue, $sat, $light] = self::hsl($r, $g, $b);
        while (self::contrast_with_white([$r, $g, $b]) < 4.5 && $light > 0) {
            $light = max(0, $light - .02);
            [$r, $g, $b] = self::from_hsl($hue, $sat, $light);
        }

        return self::hex([$r, $g, $b]);
    }

    /** A light tint of the colour (mixed with white), for a soft background */
    public static function tint(string $hex, float $white = .92): string
    {
        [$r, $g, $b] = self::rgb($hex);

        return self::hex([(int) round($r + (255 - $r) * $white), (int) round($g + (255 - $g) * $white), (int) round($b + (255 - $b) * $white)]);
    }

    public static function contrast_with_white(array $rgb): float
    {
        $lum = static function (int $v): float {
            $c = $v / 255;

            return $c <= .03928 ? $c / 12.92 : (($c + .055) / 1.055) ** 2.4;
        };
        $l = .2126 * $lum($rgb[0]) + .7152 * $lum($rgb[1]) + .0722 * $lum($rgb[2]);

        return 1.05 / ($l + .05);
    }

    /** @return array{0: int, 1: int, 2: int} */
    public static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    public static function hex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', max(0, min(255, $rgb[0])), max(0, min(255, $rgb[1])), max(0, min(255, $rgb[2])));
    }

    /** @return array{0: float, 1: float, 2: float} hue 0-360, saturation and lightness 0-1 */
    private static function hsl(int $r, int $g, int $b): array
    {
        $r /= 255;
        $g /= 255;
        $b /= 255;
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max === $min) {
            return [0.0, 0.0, $l];
        }
        $d = $max - $min;
        $s = $l > .5 ? $d / (2 - $max - $min) : $d / ($max + $min);
        $h = match ($max) {
            $r => fmod(($g - $b) / $d + ($g < $b ? 6 : 0), 6),
            $g => ($b - $r) / $d + 2,
            default => ($r - $g) / $d + 4,
        };

        return [$h * 60, $s, $l];
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function from_hsl(float $h, float $s, float $l): array
    {
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r, $g, $b] = match (true) {
            $h < 60 => [$c, $x, 0],
            $h < 120 => [$x, $c, 0],
            $h < 180 => [0, $c, $x],
            $h < 240 => [0, $x, $c],
            $h < 300 => [$x, 0, $c],
            default => [$c, 0, $x],
        };

        return [(int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255)];
    }
}
