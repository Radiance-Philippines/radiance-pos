<?php
namespace RposBarcodes;

require_once __DIR__ . '/Symbology.php';

/**
 * Reads a barcode back from one row of its picture ("0" white, "1" black), as a scanner would: Code 128 (sets A, B, C
 * and their switches, check symbol), Code 39 (start / stop *), EAN-13 and EAN-8 (guards, parity, check digit).
 * Independent of the drawing code: it only knows the symbologies' tables. Used by the tests (the reference pictures and
 * radiance-pos's) and by proof/decode-png.php (a screenshot of the printed sheet).
 */
final class Decoder
{
    /** @return array{type: string, text: string}|null */
    public static function read(string $row): ?array
    {
        foreach (['code128', 'ean13', 'ean8', 'code39'] as $reader) {
            $text = self::$reader($row);
            if ($text !== null) {
                return ['type' => ['code128' => 'Code128', 'ean13' => 'Ean13', 'ean8' => 'Ean8', 'code39' => 'Code39'][$reader], 'text' => $text];
            }
        }

        return null;
    }

    /** The row's runs between the first and the last black pixel: [[black?, length], …] */
    private static function runs(string $row): array
    {
        $row = trim($row, '0');
        preg_match_all('/0+|1+/', $row, $m);

        return array_map(static fn (string $run): array => [$run[0] === '1', strlen($run)], $m[0]);
    }

    public static function code128(string $row): ?string
    {
        $runs = self::runs($row);
        if (count($runs) < 19 || (count($runs) - 1) % 6 !== 0) {
            return null;
        }
        if ($runs[0][1] < 2 || $runs[0][1] % 2 !== 0) {
            return null;
        }
        $px = intdiv($runs[0][1], 2); // every start symbol begins with a 2-module bar
        $widths = [];
        $last = count($runs) - 1;
        foreach ($runs as $i => [$black, $length]) {
            if ($i === $last && $length === 2 * $px + 1) {
                $length--; // the stop's last bar (2 modules): GD paints it one pixel wider, unless the picture's edge cut it
            }
            if ($length % $px !== 0 || $length < $px || $length > 4 * $px) {
                return null;
            }
            $widths[] = intdiv($length, $px);
        }
        $table = array_flip(\Code128::PATTERNS);
        $values = [];
        for ($i = 0; $i < count($widths) - 7; $i += 6) {
            $key = implode('', array_slice($widths, $i, 6));
            if (!isset($table[$key])) {
                return null;
            }
            $values[] = $table[$key];
        }
        if (implode('', array_slice($widths, -7)) !== \Code128::PATTERNS[106] || count($values) < 3) {
            return null;
        }
        $check = array_pop($values);
        $sum = $values[0];
        foreach ($values as $k => $value) {
            $sum += $k * $value;
        }
        if ($sum % 103 !== $check) {
            return null;
        }
        $set = [103 => 'A', 104 => 'B', 105 => 'C'][$values[0]] ?? null;
        if ($set === null) {
            return null;
        }
        $text = '';
        foreach (array_slice($values, 1) as $value) {
            if ($set === 'C') {
                if ($value < 100) {
                    $text .= str_pad((string) $value, 2, '0', STR_PAD_LEFT);
                } elseif ($value === 100) {
                    $set = 'B';
                } elseif ($value === 101) {
                    $set = 'A';
                } else {
                    return null;
                }
                continue;
            }
            if ($value < 96) {
                $text .= $set === 'A' ? chr($value < 64 ? $value + 32 : $value - 64) : chr($value + 32);
            } elseif ($value === 99) {
                $set = 'C';
            } elseif ($value === 100 && $set === 'A') {
                $set = 'B';
            } elseif ($value === 101 && $set === 'B') {
                $set = 'A';
            } else {
                return null; // FNC / shift: never drawn here
            }
        }

        return $text;
    }

    public static function code39(string $row): ?string
    {
        $runs = self::runs($row);
        if ((count($runs) + 1) % 10 !== 0) {
            return null;
        }
        // GD paints the final bar one pixel wider, unless the picture's edge cut it: try both
        $shorter = $runs;
        $shorter[count($runs) - 1][1]--;

        return self::code39_runs($shorter) ?? self::code39_runs($runs);
    }

    private static function code39_runs(array $runs): ?string
    {
        $map = array_flip(Symbology::CODE39);
        $text = '';
        $chars = (count($runs) + 1) / 10;
        for ($c = 0; $c < $chars; $c++) {
            $elements = array_column(array_slice($runs, $c * 10, 9), 1);
            $sorted = $elements;
            rsort($sorted);
            if ($sorted[2] === $sorted[3]) {
                return null; // no clear 3 wide elements
            }
            $bits = '';
            foreach ($elements as $length) {
                $bits .= $length >= $sorted[2] ? '1' : '0';
            }
            if (!isset($map[$bits])) {
                return null;
            }
            $text .= $map[$bits];
        }
        if (strlen($text) < 2 || $text[0] !== '*' || substr($text, -1) !== '*' || strpos(substr($text, 1, -1), '*') !== false) {
            return null;
        }

        return substr($text, 1, -1);
    }

    public static function ean13(string $row): ?string
    {
        return self::ean($row, 13);
    }

    public static function ean8(string $row): ?string
    {
        return self::ean($row, 8);
    }

    private static function ean(string $row, int $digits): ?string
    {
        $runs = self::runs($row);
        if ($runs === []) {
            return null;
        }
        $px = $runs[0][1];
        $bits = '';
        foreach ($runs as [$black, $length]) {
            if ($length % $px !== 0) {
                return null;
            }
            $bits .= str_repeat($black ? '1' : '0', intdiv($length, $px));
        }
        $half = $digits === 13 ? 6 : 4; // EAN-13's first digit is in the left half's parity, not in bars
        if (strlen($bits) !== 3 + 7 * 2 * $half + 5 + 3 || substr($bits, 0, 3) !== '101' || substr($bits, 3 + 7 * $half, 5) !== '01010' || substr($bits, -3) !== '101') {
            return null;
        }
        $find = static function (string $code, array $sets): ?array {
            foreach (Symbology::EAN as $digit => $patterns) {
                foreach ($sets as $set) {
                    if ($patterns[$set] === $code) {
                        return [(string) $digit, $set];
                    }
                }
            }

            return null;
        };
        $left = '';
        $parity = '';
        for ($i = 0; $i < $half; $i++) {
            $found = $find(substr($bits, 3 + 7 * $i, 7), $digits === 13 ? ['A', 'B'] : ['A']);
            if ($found === null) {
                return null;
            }
            $left .= $found[0];
            $parity .= $found[1];
        }
        $right = '';
        for ($i = 0; $i < $half; $i++) {
            $found = $find(substr($bits, 3 + 7 * $half + 5 + 7 * $i, 7), ['C']);
            if ($found === null) {
                return null;
            }
            $right .= $found[0];
        }
        $text = $left . $right;
        if ($digits === 13) {
            $first = array_search($parity, Symbology::EAN13_PARITY, true);
            if ($first === false) {
                return null;
            }
            $text = $first . $text;
        }

        return Symbology::validate($digits === 13 ? 'Ean13' : 'Ean8', $text) ? $text : null;
    }
}
