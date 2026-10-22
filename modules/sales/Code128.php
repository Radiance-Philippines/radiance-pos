<?php
/**
 * The receipt's barcode (OSPOS Barcode_lib::generate_receipt_barcode: Code 128 of "POS 123"), drawn as an inline
 * SVG so it prints sharp and needs no image library. Code set B (printable ASCII), the mod-103 check symbol, the
 * stop pattern and a 10-module quiet zone on both sides. A scanner reads it back as "POS 123", which the register
 * takes in return mode (DECISIONS.md Q4).
 */
final class Code128
{
    /** Bar/space widths of the 107 symbols (0-102 data, 103-105 start A/B/C, 106 stop) */
    public const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    private const START_B = 104;
    private const STOP = 106;
    private const QUIET = 10;

    /** The symbol values for $text in code set B, with the start, the check symbol and the stop */
    public static function symbols(string $text): array
    {
        $values = [self::START_B];
        $sum = self::START_B;
        $text = preg_replace('/[^\x20-\x7E]/', '', $text);
        foreach (str_split($text) as $i => $char) {
            $value = ord($char) - 32;
            $values[] = $value;
            $sum += ($i + 1) * $value;
        }
        $values[] = $sum % 103;
        $values[] = self::STOP;

        return $values;
    }

    /** The bars as [start module, width in modules], and the total width in modules (quiet zones included) */
    public static function bars(string $text): array
    {
        $x = self::QUIET;
        $bars = [];
        foreach (self::symbols($text) as $value) {
            foreach (str_split(self::PATTERNS[$value]) as $k => $width) {
                if ($k % 2 === 0) {
                    $bars[] = [$x, (int) $width];
                }
                $x += (int) $width;
            }
        }

        return [$bars, $x + self::QUIET];
    }

    /** An inline SVG of $text, $height px tall, 2 px per module */
    public static function svg(string $text, int $height = 50, int $module = 2): string
    {
        [$bars, $width] = self::bars($text);
        $rects = '';
        foreach ($bars as [$x, $w]) {
            $rects .= '<rect x="' . ($x * $module) . '" y="0" width="' . ($w * $module) . '" height="' . $height . '"/>';
        }
        $label = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

        return '<svg class="rpos-barcode" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="' . $label . '" width="' . ($width * $module) . '" height="' . $height
            . '" viewBox="0 0 ' . ($width * $module) . ' ' . $height . '" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><g fill="#000">' . $rects . '</g></svg>';
    }

    /** The same barcode as PNG bytes (mail programs drop SVG); null without GD */
    public static function png(string $text, int $height = 50, int $module = 2): ?string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        [$bars, $width] = self::bars($text);
        $image = imagecreatetruecolor($width * $module, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        $black = imagecolorallocate($image, 0, 0, 0);
        foreach ($bars as [$x, $w]) {
            imagefilledrectangle($image, $x * $module, 0, ($x + $w) * $module - 1, $height - 1, $black);
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
