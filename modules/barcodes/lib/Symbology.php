<?php
namespace RposBarcodes;

require_once __DIR__ . '/../../sales/Code128.php';

/**
 * The four barcodes RadOSPOS offers (Barcode_lib + the emberlabs classes in application/views/barcodes/: Code39,
 * Code128, Ean8, Ean13), ported so a drawing has the SAME pixels as RadOSPOS's PNG: the same image size, the same
 * bar positions, the same rounding (GD's imagefilledrectangle paints x1..x2 inclusive, PHP truncates the float
 * positions, the next module paints over the extra pixel). modules/barcodes/proof/ospos-patterns.json holds what
 * RadOSPOS draws; tests/BarcodeEncoderTest.php compares every case.
 *
 * Where RadOSPOS's barcode would not read back as the value printed under it, the drawing differs ON PURPOSE and says
 * why in Drawing::$fix (the test then proves RadOSPOS's reads wrong and this one reads right):
 *   code128_odd_digits    an odd number of digits: RadOSPOS put a 0 in front ("123" scanned as "0123", which the
 *                         register does not find), and its width sum left out half a symbol, so 5 digits at 250 px
 *                         lost the stop bars; here code set C for the pairs, then code A for the last digit
 *   code128_numeric_text  "1.5", "-12", " 12" (is_numeric, not digits): RadOSPOS drew them as digit pairs (garbage);
 *                         here code set A or B, as for any other text
 *   code128_charset       a character the chosen set lacks ("~" with capitals): RadOSPOS drew a space; here the other set
 *   widened               too narrow a width: RadOSPOS printed "Caught exception: …" and a broken picture (Code 128 / 39)
 *                         or cut the bars off (EAN under 204 / 134 px); here the picture is as wide as the barcode needs
 *   ean_fallback          an EAN asked to draw what is not one (RadOSPOS drew garbage): Code 128, as Barcode_lib does
 *                         for an item number that does not validate
 * A value no set can hold (Code 39 without "#", Code 128 without "Ñ") is an Unencodable error: RadOSPOS stopped the
 * whole page (Code 39: fatal error) or drew spaces (Code 128); the sheet shows the reason in that label's place.
 */
final class Symbology
{
    public const TYPES = ['Code39', 'Code128', 'Ean8', 'Ean13'];

    /** emberlabs Code39::$binMap ("|" there drew the "-" pattern, so it is left out: it would read back as "-") */
    public const CODE39 = [
        ' ' => '011000100', '$' => '010101000', '%' => '000101010', '*' => '010010100', '+' => '010001010',
        '.' => '110000100', '/' => '010100010', '-' => '010000101', '0' => '000110100', '1' => '100100001',
        '2' => '001100001', '3' => '101100000', '4' => '000110001', '5' => '100110000', '6' => '001110000',
        '7' => '000100101', '8' => '100100100', '9' => '001100100', 'A' => '100001001', 'B' => '001001001',
        'C' => '101001000', 'D' => '000011001', 'E' => '100011000', 'F' => '001011000', 'G' => '000001101',
        'H' => '100001100', 'I' => '001001100', 'J' => '000011100', 'K' => '100000011', 'L' => '001000011',
        'M' => '101000010', 'N' => '000010011', 'O' => '100010010', 'P' => '001010010', 'Q' => '000000111',
        'R' => '100000110', 'S' => '001000110', 'T' => '000010110', 'U' => '110000001', 'V' => '011000001',
        'W' => '111000000', 'X' => '010010001', 'Y' => '110010000', 'Z' => '011010000',
    ];
    private const NARROW_BAR = 20;
    private const WIDE_BAR = 55;
    private const QUIET_BAR = 35;

    /** emberlabs Ean13::$_codingmap (A, B, C sets) and $_codingmapleft (the first digit's parity) */
    public const EAN = [
        '0' => ['A' => '0001101', 'B' => '0100111', 'C' => '1110010'],
        '1' => ['A' => '0011001', 'B' => '0110011', 'C' => '1100110'],
        '2' => ['A' => '0010011', 'B' => '0011011', 'C' => '1101100'],
        '3' => ['A' => '0111101', 'B' => '0100001', 'C' => '1000010'],
        '4' => ['A' => '0100011', 'B' => '0011101', 'C' => '1011100'],
        '5' => ['A' => '0110001', 'B' => '0111001', 'C' => '1001110'],
        '6' => ['A' => '0101111', 'B' => '0000101', 'C' => '1010000'],
        '7' => ['A' => '0111011', 'B' => '0010001', 'C' => '1000100'],
        '8' => ['A' => '0110111', 'B' => '0001001', 'C' => '1001000'],
        '9' => ['A' => '0001011', 'B' => '0010111', 'C' => '1110100'],
    ];
    public const EAN13_PARITY = [
        '0' => 'AAAAAA', '1' => 'AABABB', '2' => 'AABBAB', '3' => 'AABBBA', '4' => 'ABAABB',
        '5' => 'ABBAAB', '6' => 'ABBBAA', '7' => 'ABABAB', '8' => 'ABABBA', '9' => 'ABBABA',
    ];

    /** Code 128 symbol values */
    private const START_A = 103;
    private const START_B = 104;
    private const START_C = 105;
    private const CODE_A_IN_C = 101;
    private const STOP = 106;

    /**
     * The barcode of $data as RadOSPOS draws it into an image $width x $height (Barcode_lib::generate_barcode:
     * setDimensions(barcode_width, barcode_height), draw())
     * @throws Unencodable
     */
    public static function draw(string $type, string $data, int $width, int $height): Drawing
    {
        return match ($type) {
            'Code39' => self::code39($data, $width, $height),
            'Ean13' => self::validate('Ean13', $data) ? self::ean($data, 13, $width, $height) : self::code128($data, $width, $height, 'ean_fallback'),
            'Ean8' => self::validate('Ean8', $data) ? self::ean($data, 8, $width, $height) : self::code128($data, $width, $height, 'ean_fallback'),
            default => self::code128($data, $width, $height),
        };
    }

    /**
     * BarcodeBase::validate (Code 39 / 128: anything), Ean13::validate, Ean8::validate. EAN-8 needs its 8 digits:
     * RadOSPOS also passed "1234-567" or "12.34567" (it summed "" and "." as 0) and then drew garbage.
     */
    public static function validate(string $type, ?string $barcode): bool
    {
        $barcode = (string) $barcode;
        if ($type === 'Ean13') {
            if (!preg_match('/^[0-9]{13}$/', $barcode)) {
                return false;
            }
            $even = (int) $barcode[1] + (int) $barcode[3] + (int) $barcode[5] + (int) $barcode[7] + (int) $barcode[9] + (int) $barcode[11];
            $odd = (int) $barcode[0] + (int) $barcode[2] + (int) $barcode[4] + (int) $barcode[6] + (int) $barcode[8] + (int) $barcode[10];
            $total = $even * 3 + $odd;

            return (int) (ceil($total / 10) * 10) - $total === (int) $barcode[12];
        }
        if ($type === 'Ean8') {
            if (!preg_match('/^[0-9]{8}$/', $barcode)) {
                return false;
            }
            $sum = 0;
            foreach ([3, 1, 3, 1, 3, 1, 3] as $i => $weight) {
                $sum += $weight * (int) $barcode[$i];
            }

            return ($sum + (int) $barcode[7]) % 10 === 0;
        }

        return true;
    }

    /**
     * generate(): BarcodeBase returns the seed; Ean13 '200' + the seed padded to 9 digits + the check digit; Ean8 the
     * seed padded to 7 digits + the check digit (an 8-digit seed is kept if its check digit is right, else null)
     */
    public static function generate(string $type, string $number): ?string
    {
        if ($type === 'Ean13') {
            $number = '200' . str_pad($number, 9, '0', STR_PAD_LEFT);
            $weight3 = true;
            $sum = 0;
            for ($i = strlen($number) - 1; $i >= 0; --$i) {
                $sum += (int) $number[$i] * ($weight3 ? 3 : 1);
                $weight3 = !$weight3;
            }

            return $number . ((10 - ($sum % 10)) % 10);
        }
        if ($type === 'Ean8') {
            // "$number > -1" on PHP 7.4: the string's leading number against -1
            if (!((float) $number > -1)) {
                return $number;
            }
            $barcode = str_pad($number, 7, '0', STR_PAD_LEFT);
            $sum_a = 0;
            for ($i = 1; $i < 7; $i += 2) {
                $sum_a += (int) $barcode[$i];
            }
            $sum_b = 0;
            for ($i = 0; $i < 7; $i += 2) {
                $sum_b += (int) $barcode[$i];
            }
            $r = ($sum_a + $sum_b * 3) % 10;
            if ($r > 0) {
                $r = 10 - $r;
            }
            if (strlen($barcode) === 7) {
                return $barcode . $r;
            }

            return $r !== (int) $barcode[7] ? null : $barcode;
        }

        return $number;
    }

    // ------------------------------------------------------------------ Code 128

    private static function code128(string $data, int $x, int $y, ?string $fix = null): Drawing
    {
        // Code128::resolveSubtype: digits -> C, no small letters -> A, else B
        if ($data !== '' && ctype_digit($data)) {
            $symbols = [self::START_C];
            $pairs = str_split(strlen($data) % 2 === 0 ? $data : substr($data, 0, -1), 2);
            if (strlen($data) === 1) {
                $symbols = [self::START_A, ord($data) - 32];
            } else {
                foreach ($pairs as $pair) {
                    $symbols[] = (int) $pair;
                }
                if (strlen($data) % 2 === 1) {
                    $symbols[] = self::CODE_A_IN_C;
                    $symbols[] = ord(substr($data, -1)) - 32;
                }
            }
            if (strlen($data) % 2 === 1) {
                $fix ??= 'code128_odd_digits';
            }
        } else {
            if ($data === '') {
                throw new Unencodable('Code128', '');
            }
            // PHP 7.4's is_numeric (RadOSPOS's): leading white space allowed, trailing not
            if (is_numeric($data) && rtrim($data, " \t\n\r\v\f") === $data) {
                $fix ??= 'code128_numeric_text';
            }
            $set = strtoupper($data) === $data ? 'A' : 'B';
            if (!self::holds($set, $data)) {
                $set = $set === 'A' ? 'B' : 'A';
                if (!self::holds($set, $data)) {
                    throw new Unencodable('Code128', $data);
                }
                $fix ??= 'code128_charset';
            }
            $symbols = [$set === 'A' ? self::START_A : self::START_B];
            foreach (str_split($data) as $char) {
                $byte = ord($char);
                $symbols[] = $set === 'A' && $byte < 32 ? $byte + 64 : $byte - 32;
            }
        }
        // the bars: the data symbols, 35 more modules for start (11), check (11) and stop (13)
        $bars_required = (count($symbols) - 1) * 11 + 35;
        $check = $symbols[0];
        foreach ($symbols as $k => $value) {
            $check += $value * $k;
        }
        $symbols[] = $check % 103;
        $symbols[] = self::STOP;

        $px = intdiv($x, $bars_required);
        if ($px < 1) {
            // Code128: "Not enough space on this barcode for this message, increase the width of the barcode"
            $x = $bars_required;
            $px = 1;
            $fix ??= 'widened';
        }
        $current = ($x - $bars_required * $px) / 2;
        $canvas = new Canvas($x);
        foreach ($symbols as $value) {
            foreach (str_split(self::code128_bits($value)) as $bit) {
                $canvas->fill($current, $current + $px, $bit === '1');
                $current += $px;
            }
        }

        return $canvas->drawing('Code128', $data, $y, $fix);
    }

    /** Code set A holds bytes 0-95, set B 32-127 */
    private static function holds(string $set, string $data): bool
    {
        return $set === 'A' ? !preg_match('/[^\x00-\x5F]/', $data) : !preg_match('/[^\x20-\x7F]/', $data);
    }

    /** A symbol's modules as bits ("11011001100"), from the receipt's table (modules/sales/Code128::PATTERNS) */
    private static function code128_bits(int $value): string
    {
        static $bits = [];
        if (!isset($bits[$value])) {
            $out = '';
            foreach (str_split(\Code128::PATTERNS[$value]) as $i => $width) {
                $out .= str_repeat($i % 2 === 0 ? '1' : '0', (int) $width);
            }
            $bits[$value] = $out;
        }

        return $bits[$value];
    }

    // ------------------------------------------------------------------ Code 39

    private static function code39(string $data, int $x, int $y): Drawing
    {
        $text = strtoupper(ltrim(rtrim(trim($data), '*'), '*'));
        if ($text !== '' && preg_match('/[^ $%+\-.\/0-9A-Z]/', $text)) {
            // "#", "_", "Ñ"… (RadOSPOS: fatal error), "|" (drawn as "-"), "*" inside (a stop in the middle)
            throw new Unencodable('Code39', $data);
        }
        $chars = str_split('*' . $text . '*');
        $length = count($chars);
        $fix = null;
        $per_char = ($length * ((6 * self::NARROW_BAR) + (3 * self::WIDE_BAR) + self::QUIET_BAR)) - self::QUIET_BAR;
        while (true) {
            $quotient = $x / $per_char;
            $narrow = (int) (self::NARROW_BAR * $quotient);
            $wide = (int) (self::WIDE_BAR * $quotient);
            $quiet = (int) (self::QUIET_BAR * $quotient);
            if (!($narrow < 1 || $wide < 1 || $quiet < 1 || $narrow == $quiet || $narrow == $wide || $wide == $quiet)) {
                break;
            }
            // Code39: "You need to specify a bigger width to properly display this barcode"
            $x++;
            $fix = 'widened';
        }
        $image_width = ($length * ((6 * $narrow) + (3 * $wide) + $quiet)) - $quiet;
        $current = (int) (($x - $image_width) / 2);
        $canvas = new Canvas($x);
        foreach ($chars as $k => $char) {
            $black = true;
            foreach (str_split(self::CODE39[$char]) as $bit) {
                $w = $bit === '0' ? $narrow : $wide;
                $canvas->fill($current, $current + $w, $black);
                $current += $w;
                $black = !$black;
            }
            if ($k === $length - 1) {
                break;
            }
            $canvas->fill($current, $current + $quiet, false);
            $current += $quiet;
        }

        return $canvas->drawing('Code39', $text, $y, $fix);
    }

    // ------------------------------------------------------------------ EAN-13 / EAN-8

    private static function ean(string $data, int $digits, int $x, int $y): Drawing
    {
        $px = 2;
        $barcode_width = strlen($data) * (7 * $px) + 3 * $px + 5 * $px + 3 * $px;
        $fix = null;
        if ($x < $barcode_width) {
            $x = $barcode_width;
            $fix = 'widened';
        }
        $canvas = new Canvas($x);
        $pos = ($x - $barcode_width) / 2;
        $bar = static function () use ($canvas, &$pos, $px): void {
            $canvas->fill($pos, $pos + $px - 1, true);
        };
        $modules = static function (string $bits) use ($bar, &$pos, $px): void {
            foreach (str_split($bits) as $bit) {
                if ($bit === '1') {
                    $bar();
                }
                $pos += $px;
            }
        };
        $modules('101');
        if ($digits === 13) {
            $parity = self::EAN13_PARITY[$data[0]];
            for ($i = 1; $i < 7; ++$i) {
                $modules(self::EAN[$data[$i]][$parity[$i - 1]]);
            }
        } else {
            for ($i = 0; $i < 4; ++$i) {
                $modules(self::EAN[$data[$i]]['A']);
            }
        }
        $modules('01010');
        for ($i = $digits === 13 ? 7 : 4; $i < $digits; ++$i) {
            $modules(self::EAN[$data[$i]]['C']);
        }
        $modules('101');

        return $canvas->drawing($digits === 13 ? 'Ean13' : 'Ean8', $data, $y, $fix);
    }
}

/** One row of the picture (every row is the same): GD's imagefilledrectangle on a white image */
final class Canvas
{
    private string $row;

    public function __construct(private int $width)
    {
        $this->row = str_repeat('0', $width);
    }

    /** imagefilledrectangle($img, $x1, 0, $x2, $y, colour): PHP truncates the positions, GD paints x1..x2 inclusive */
    public function fill(int|float $x1, int|float $x2, bool $black): void
    {
        $a = (int) $x1;
        $b = (int) $x2;
        if ($a > $b) {
            [$a, $b] = [$b, $a];
        }
        $a = max(0, $a);
        $b = min($this->width - 1, $b);
        if ($a > $b) {
            return;
        }
        $this->row = substr_replace($this->row, str_repeat($black ? '1' : '0', $b - $a + 1), $a, $b - $a + 1);
    }

    public function drawing(string $type, string $data, int $height, ?string $fix): Drawing
    {
        return new Drawing($type, $data, $this->width, $height, $this->row, $fix);
    }
}

/** A drawn barcode: its picture's size and row of pixels ("0" white, "1" black) */
final class Drawing
{
    public function __construct(
        public readonly string $type,
        public readonly string $data,
        public readonly int $width,
        public readonly int $height,
        public readonly string $row,
        public readonly ?string $fix,
    ) {
    }

    /** The row as runs, white first ("12,4,2,…"), as the proof fixture writes RadOSPOS's */
    public function runs(): string
    {
        preg_match_all('/0+|1+/', $this->row, $m);
        $runs = $this->row !== '' && $this->row[0] === '1' ? [0] : [];
        foreach ($m[0] as $run) {
            $runs[] = strlen($run);
        }

        return implode(',', $runs);
    }

    /** The black bars as [x, width] */
    public function bars(): array
    {
        preg_match_all('/1+/', $this->row, $m, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $bar): array => [$bar[1], strlen($bar[0])], $m[0]);
    }

    /** Inline SVG, one rect per bar, pixel for pixel the PNG RadOSPOS drew (crispEdges: no smoothing at any zoom) */
    public function svg(string $label): string
    {
        $rects = '';
        foreach ($this->bars() as [$x, $w]) {
            $rects .= '<rect x="' . $x . '" width="' . $w . '" height="' . $this->height . '"/>';
        }

        return '<svg class="rpos-barcode" xmlns="http://www.w3.org/2000/svg" width="' . $this->width . '" height="' . $this->height
            . '" viewBox="0 0 ' . $this->width . ' ' . $this->height . '" shape-rendering="crispEdges" role="img" aria-label="'
            . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"><rect width="' . $this->width . '" height="' . $this->height
            . '" fill="#fff"/><g fill="#000">' . $rects . '</g></svg>';
    }

    /** The same picture as PNG bytes (GD), for a check against RadOSPOS's own; null without GD */
    public function png(): ?string
    {
        if (!function_exists('imagecreate')) {
            return null;
        }
        $image = imagecreate($this->width, $this->height);
        imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);
        foreach ($this->bars() as [$x, $w]) {
            imagefilledrectangle($image, $x, 0, $x + $w - 1, $this->height - 1, $black);
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}

/** A value the barcode type cannot hold */
final class Unencodable extends \RuntimeException
{
    public function __construct(public readonly string $type, public readonly string $value)
    {
        parent::__construct($type . ' cannot hold ' . $value);
    }
}
