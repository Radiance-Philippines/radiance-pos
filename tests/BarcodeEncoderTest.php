<?php
use PHPUnit\Framework\TestCase;
use RposBarcodes\Decoder;
use RposBarcodes\Sheet;
use RposBarcodes\Symbology;
use RposBarcodes\Unencodable;

/*
 * modules/barcodes against the reference barcode code: modules/barcodes/proof/patterns.json was made by the
 * reference Barcode_lib + emberlabs classes on PHP 7.4 (proof/reference.php). Every drawing is either the SAME
 * picture (size, every bar's pixels) or differs on purpose (Drawing::$fix), and then the reference picture reads back
 * wrong (or the reference failed) while radiance-pos's reads back the value. Each picture is read with an independent
 * reader (lib/Decoder.php), as a scanner would.
 */
require_once __DIR__ . '/../modules/barcodes/lib/Decoder.php';
require_once __DIR__ . '/../modules/barcodes/lib/Sheet.php';

final class BarcodeEncoderTest extends TestCase
{
    private static array $fixture;

    /** Reference answers radiance-pos changes on purpose: EAN-8 validate() of 8 characters that are not 8 digits */
    private const VALIDATE_FIXED = ['1234-567', '1234 567', '12.34567', ' 1234567'];

    public static function setUpBeforeClass(): void
    {
        self::$fixture = json_decode((string) file_get_contents(__DIR__ . '/../modules/barcodes/proof/patterns.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function row(string $runs): string
    {
        $row = '';
        foreach (explode(',', $runs) as $i => $length) {
            $row .= str_repeat($i % 2 === 0 ? '0' : '1', (int) $length);
        }

        return $row;
    }

    /** An array's keys as strings (PHP turns "123" keys into numbers) */
    private static function keys(array $values): array
    {
        return array_map('strval', array_keys($values));
    }

    /** What the reference picture reads as (null: unreadable, or the reference stopped with an error) */
    private static function reference_reads(array $case): ?string
    {
        return isset($case['runs']) ? (Decoder::read(self::row($case['runs']))['text'] ?? null) : null;
    }

    public function testEveryDrawingIsTheReferencePixelForPixelOrFixedOnPurpose(): void
    {
        $same = [];
        foreach (self::$fixture['draw'] as $case) {
            $label = $case['type'] . ' ' . json_encode($case['value']) . ' at ' . $case['width'] . 'x' . $case['height'];
            try {
                $drawing = Symbology::draw($case['type'], $case['value'], $case['width'], $case['height']);
            } catch (Unencodable $e) {
                // the reference: a fatal error (Code 39), or a barcode that reads as something else (spaces in Code 128)
                $this->assertTrue(isset($case['error']) || self::reference_reads($case) !== $case['value'], $label . ': the reference drew it right, so it must be drawn');
                continue;
            }
            $this->assertSame($drawing->data, Decoder::read($drawing->row)['text'] ?? null, $label . ': radiance-pos reads back');
            if ($drawing->fix === null) {
                $this->assertArrayNotHasKey('error', $case, $label);
                $this->assertSame([$case['image_width'], $case['image_height']], [$drawing->width, $drawing->height], $label . ': picture size');
                $this->assertTrue($case['rows_equal'], $label . ': the reference draws every row alike');
                $this->assertSame($case['runs'], $drawing->runs(), $label . ': every pixel');
                $same[$case['type']][$case['value']] = true;
                continue;
            }
            $reference = self::reference_reads($case);
            switch ($drawing->fix) {
                case 'code128_odd_digits':
                    // the reference: "0" put in front, or the stop bars cut off at the picture's edge
                    $this->assertTrue($reference === null || $reference === '0' . $case['value'], $label . ': the reference reads ' . json_encode($reference));
                    $this->assertSame($case['value'], $drawing->data);
                    break;
                case 'code128_numeric_text':
                case 'code128_charset':
                    $this->assertNotSame($case['value'], $reference, $label . ': the reference reads it right, nothing to fix');
                    break;
                case 'widened':
                    $this->assertTrue(isset($case['error']) || $reference === null, $label . ': the reference drew it whole');
                    $this->assertGreaterThan($case['width'], $drawing->width, $label);
                    break;
                case 'ean_fallback':
                    $this->assertFalse(Symbology::validate($case['type'], $case['value']), $label);
                    $this->assertSame('Code128', $drawing->type, $label);
                    $this->assertNull($reference, $label . ': the reference drew a readable EAN');
                    break;
                default:
                    $this->fail($label . ': unknown fix ' . $drawing->fix);
            }
        }
        foreach (Symbology::TYPES as $type) {
            $this->assertGreaterThanOrEqual(50, count($same[$type] ?? []), $type . ': at least 50 values pixel for pixel as the reference');
        }
    }

    public function testTheFixedCasesAreTheOnesListed(): void
    {
        $fixed = [];
        foreach (self::$fixture['draw'] as $case) {
            try {
                $fix = Symbology::draw($case['type'], $case['value'], $case['width'], $case['height'])->fix;
            } catch (Unencodable) {
                $fix = 'unencodable';
            }
            if ($fix !== null) {
                $fixed[$case['type'] . ' ' . $fix][$case['value']] = true;
            }
        }
        $this->assertSame(['5', '7', '000', '123', '999', '12345', '1234567', '4800016644795', '2000000014658'], self::keys($fixed['Code128 code128_odd_digits']));
        $this->assertSame(['1.5', '-12', '12.50', '1e5', ' 12'], self::keys($fixed['Code128 code128_numeric_text']));
        $this->assertSame(['A~B', 'A{B}', 'ABC|1'], self::keys($fixed['Code128 code128_charset']));
        $this->assertSame(['tab	x', 'Ñ123', 'café'], self::keys($fixed['Code128 unencodable']));
        $this->assertSame(['A#B', 'A_B', 'A,B', 'A|B', 'A*B', 'Ñ', 'A&B', 'A:B'], self::keys($fixed['Code39 unencodable']));
        $this->assertSame(['1465', '12', 'KIT 5'], self::keys($fixed['Ean13 ean_fallback']));
    }

    public function testPgtSettingsDrawTheItemId(): void
    {
        // every pgt / rpm-trece / hss / amaris / lr copy: Code 128, width 250, height 50, the item id
        $drawing = Symbology::draw('Code128', '1465', 250, 50);
        $this->assertNull($drawing->fix);
        $this->assertSame(250, $drawing->width);
        $this->assertSame('1465', Decoder::code128($drawing->row));
        // a 3-digit id: the reference label read "0123", which the register does not find (a leading 0 is never an id)
        $this->assertSame('123', Decoder::code128(Symbology::draw('Code128', '123', 250, 50)->row));
    }

    public function testBarcodeInstanceChoosesTheSameSymbologyAndSeed(): void
    {
        $checked = 0;
        foreach (self::$fixture['instances'] as $case) {
            $mine = Sheet::instance(['item_id' => $case['item_id'], 'item_number' => $case['item_number']], [
                'barcode_type' => $case['type'], 'barcode_content' => $case['content'], 'barcode_generate_if_empty' => $case['generate'],
            ]);
            if ($case['type'] === 'Ean8' && in_array($case['item_number'], self::VALIDATE_FIXED, true)) {
                $this->assertSame('Code128', $mine['type'], json_encode($case)); // not an EAN-8: Barcode_lib's own fallback
                continue;
            }
            $this->assertSame([$case['class'], $case['seed']], [$mine['type'], $mine['seed']], json_encode($case));
            $checked++;
        }
        $this->assertGreaterThan(300, $checked);
    }

    public function testGenerateAndValidate(): void
    {
        foreach (self::$fixture['generate'] as $case) {
            $this->assertSame($case['result'], Symbology::generate($case['type'], $case['seed']), $case['type'] . ' generate ' . $case['seed']);
        }
        foreach (self::$fixture['validate'] as $case) {
            $expected = $case['type'] === 'Ean8' && in_array($case['value'], self::VALIDATE_FIXED, true) ? false : $case['valid'];
            $this->assertSame($expected, Symbology::validate($case['type'], $case['value']), $case['type'] . ' validate ' . json_encode($case['value']));
        }
        // what generate-if-empty writes for pgt's first item under each type
        $this->assertSame('1465', Symbology::generate('Code128', '1465'));
        $this->assertSame('2000000014654', Symbology::generate('Ean13', '1465'));
        $this->assertSame('00014656', Symbology::generate('Ean8', '1465'));
    }

    public function testCharacterLimiterAsCodeIgniter(): void
    {
        foreach (self::$fixture['character_limiter'] as $case) {
            [$text, $cut] = Sheet::limit($case['text'], 40);
            $this->assertSame($case['result'], $text . ($cut ? '&#8230;' : ''), json_encode($case['text']));
        }
    }

    public function testSvgAndPngHoldTheSamePixels(): void
    {
        $drawing = Symbology::draw('Code128', 'KIT 5', 250, 30);
        $svg = $drawing->svg('KIT 5');
        $this->assertStringContainsString('width="250" height="30"', $svg);
        $this->assertStringContainsString('aria-label="KIT 5"', $svg);
        $this->assertSame(count($drawing->bars()), substr_count($svg, '<rect x='));
        preg_match_all('/<rect x="(\d+)" width="(\d+)"/', $svg, $m, PREG_SET_ORDER);
        $row = str_repeat('0', 250);
        foreach ($m as [, $x, $w]) {
            $row = substr_replace($row, str_repeat('1', (int) $w), (int) $x, (int) $w);
        }
        $this->assertSame($drawing->row, $row);
        $this->assertStringContainsString('&lt;b&gt;', Symbology::draw('Code128', 'X', 250, 30)->svg('<b>'));
        if (function_exists('imagecreatefromstring')) {
            $image = imagecreatefromstring((string) $drawing->png());
            $this->assertSame([250, 30], [imagesx($image), imagesy($image)]);
            $read = '';
            for ($x = 0; $x < 250; $x++) {
                $c = imagecolorsforindex($image, imagecolorat($image, $x, 29));
                $read .= $c['red'] < 128 ? '1' : '0';
            }
            $this->assertSame($drawing->row, $read);
        }
    }
}
