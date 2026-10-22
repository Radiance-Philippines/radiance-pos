<?php
/*
 * The expected output for tests/BarcodeEncoderTest.php, made by RadOSPOS's OWN barcode code (application/libraries/
 * Barcode_lib.php and the emberlabs classes in application/views/barcodes/, CodeIgniter's character_limiter) on the
 * PHP RadOSPOS runs on (7.4). Nothing here is radiance-pos code; it only draws, reads the pictures back and writes JSON.
 *
 *   ~/.local/share/ospos-dev/php74.sh modules/barcodes/proof/ospos-reference.php /home/bassi/Github/RadOSPOS-rel \
 *       > modules/barcodes/proof/ospos-patterns.json
 *
 * For every (type, value, width, height): the PNG RadOSPOS would put on the sheet, read back pixel by pixel: its size,
 * row 0 as runs of white/black pixels ("w,b,w,b,...", starting with white), whether every row equals row 0, or the
 * exception / error RadOSPOS stops with. Plus Barcode_lib::barcode_instance (which symbology and which seed) for item
 * rows x settings, generate() and validate() per type, and character_limiter(…, 40).
 */
if (PHP_MAJOR_VERSION !== 7) {
    fwrite(STDERR, "run this with RadOSPOS's PHP 7.4 (php74.sh)\n");
    exit(1);
}
$rel = rtrim($argv[1] ?? '', '/');
if ($rel === '' || !is_file($rel . '/application/libraries/Barcode_lib.php')) {
    fwrite(STDERR, "usage: php74.sh ospos-reference.php <RadOSPOS folder>\n");
    exit(1);
}
define('BASEPATH', $rel . '/vendor/codeigniter/framework/system/');
define('APPPATH', $rel . '/application/');
require APPPATH . 'libraries/Barcode_lib.php';
require BASEPATH . 'helpers/text_helper.php';

$GLOBALS['notices'] = [];
set_error_handler(static function (int $no, string $message): bool {
    $GLOBALS['notices'][] = $message;

    return true;
});

/** One drawing, read back */
function rpos_ref_draw(string $type, string $value, int $width, int $height): array
{
    $class = 'emberlabs\\Barcode\\' . $type;
    $barcode = new $class();
    $barcode->setData($value);
    $barcode->setDimensions($width, $height);
    $GLOBALS['notices'] = [];
    $case = ['type' => $type, 'value' => $value, 'width' => $width, 'height' => $height];
    try {
        $barcode->draw();
    } catch (Throwable $e) {
        return $case + ['error' => get_class($e) . ': ' . $e->getMessage()];
    }
    $image = imagecreatefromstring(base64_decode($barcode->base64()));
    $w = imagesx($image);
    $h = imagesy($image);
    $row = static function (int $y) use ($image, $w): string {
        $bits = '';
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            $bits .= ($c['red'] + $c['green'] + $c['blue']) < 384 ? '1' : '0';
        }

        return $bits;
    };
    $first = $row(0);
    $equal = true;
    for ($y = 1; $y < $h; $y++) {
        if ($row($y) !== $first) {
            $equal = false;
            break;
        }
    }
    preg_match_all('/0+|1+/', $first, $m);
    $runs = [];
    if ($first !== '' && $first[0] === '1') {
        $runs[] = 0;
    }
    foreach ($m[0] as $run) {
        $runs[] = strlen($run);
    }

    return $case + ['image_width' => $w, 'image_height' => $h, 'rows_equal' => $equal, 'runs' => implode(',', $runs), 'notices' => count($GLOBALS['notices'])];
}

/** A valid EAN of $len digits from a seed of $len - 1 digits */
function rpos_ref_ean(string $body): string
{
    $sum = 0;
    $weight = 3;
    for ($i = strlen($body) - 1; $i >= 0; $i--) {
        $sum += (int) $body[$i] * $weight;
        $weight = $weight === 3 ? 1 : 3;
    }

    return $body . ((10 - $sum % 10) % 10);
}

mt_srand(20261022);
$digits = static function (int $n): string {
    $s = '';
    for ($i = 0; $i < $n; $i++) {
        $s .= (string) mt_rand(0, 9);
    }

    return $s;
};

$code128 = [
    // even-length digits (code set C)
    '00', '10', '99', '1234', '1465', '1466', '3103', '0123', '123456', '000001', '48001234', '480011122233', '12345678901234', '20000000146572',
    // odd-length digits (RadOSPOS puts a 0 in front)
    '5', '7', '000', '123', '999', '12345', '1234567', '4800016644795', '2000000014658',
    // "numeric" strings that are not digits (is_numeric)
    '1.5', '-12', '12.50', '1e5', ' 12',
    // capitals, digits, punctuation (code set A)
    'KIT 5', 'KIT 12', 'KIT 123', 'POS 123', 'ABC-123', 'A1', 'X', 'HELLO WORLD', 'PARA-500', 'SKU/001', 'A_B', 'AB#12', '100MG', 'A+B=C', "AB\tC", '[X]', 'Q&A',
    // lowercase (code set B)
    'abc', 'Paracetamol', 'kit 5', 'Item#7', 'a{b}', 'Mixed Case 123', 'hello world', 'x', 'biogesic500', 'sku-abc', 'a~b', 'tab	x',
    // characters the chosen code set has not got
    'A~B', 'A{B}', 'ABC|1', "\xC3\x91123", 'caf' . "\xC3\xA9",
    // more everyday item numbers
    'ITEM-001', 'BATCH 22', 'MED/2026', 'X-RAY', 'LOT 7A', 'pcs', 'Box of 10', 'Rx-1', 'CAP 500MG', 'abc123', 'Kit-A', 'A B C', 'ZZ9', 'Q', '9X',
    '12AB', '00A', 'aa', 'Hello-World', 'SOAP 3S',
    // long (19 symbols fit 250 px at 1 px a module; 20 do not)
    'ABCDEFGHIJKLMNOPQRS', 'ABCDEFGHIJKLMNOPQRST', 'abcdefghijklmnopqrstuvwxyz', '1234567890123456789012345678901234567890',
];
$code39 = [
    '1', '12', '123', '1465', '3103', '12345', '0', '9', '42', '007', '2026',
    'ABC', 'A', 'Z', 'KIT 5', 'POS 123', 'A-B', 'A.B', 'A B', '$1', '100%', 'A+B', 'A/B', 'PARA', 'X1Y2', 'Q9', 'HELLO', 'MED-01', 'SKU.9', 'AB CD',
    '*ABC*', '*12*', ' 12 ', 'abc', 'Hello', 'kit 5', 'HELLO WORLD',
    'ABCDEFGHIJKL', 'ABCDEFGHIJKLMNOPQRS', '1234567890123',
    // not in Code 39 (RadOSPOS: fatal error) / drawn as another character
    'A#B', 'A_B', 'A,B', 'A|B', 'A*B', "\xC3\x91", 'A&B', 'A:B',
    'M', 'N', 'O', 'P', 'R', 'S', 'T', 'U', 'V', 'W',
    'LOT 7A', 'X-RAY', 'BOX 10', 'RX-1', '9X', '12AB', '00A', 'Q-1', 'CAP 5', 'B.12', 'TAB 2', 'MED/2', 'Z9', 'K+1', '50%', 'A1B2C3', 'E', 'F', 'G', 'H',
];
$ean13 = ['4800016644795', '0000000000000', '9780201379624', '4006381333931'];
foreach (['1', '1465', '1466', '3103'] as $id) {
    $ean13[] = (new emberlabs\Barcode\Ean13())->generate($id); // what generate-if-empty writes for these items
}
for ($i = 0; count($ean13) < 56; $i++) {
    $ean13[] = rpos_ref_ean(($i % 3 === 0 ? '480' : ($i % 3 === 1 ? '200' : $digits(3))) . $digits(9));
}
$ean8 = ['96385074', '12345670', '00000000', '55123457', '40170725'];
foreach (['1', '1465', '3103'] as $id) {
    $ean8[] = (new emberlabs\Barcode\Ean8())->generate($id);
}
for ($i = 0; count($ean8) < 56; $i++) {
    $ean8[] = rpos_ref_ean($digits(7));
}

$cases = [];
foreach ($code128 as $v) {
    foreach ([250, 300, 350, 150] as $w) {
        $cases[] = rpos_ref_draw('Code128', $v, $w, 50);
    }
}
$cases[] = rpos_ref_draw('Code128', 'KIT 5', 250, 30);
$cases[] = rpos_ref_draw('Code128', '1465', 60, 10);
foreach ($code39 as $v) {
    foreach ([250, 300, 350] as $w) {
        $cases[] = rpos_ref_draw('Code39', $v, $w, 50);
    }
}
$cases[] = rpos_ref_draw('Code39', '1465', 60, 20);
foreach ($ean13 as $v) {
    foreach ([250, 300, 205, 150] as $w) {
        $cases[] = rpos_ref_draw('Ean13', $v, $w, 50);
    }
}
foreach ($ean8 as $v) {
    foreach ([250, 301, 150, 60] as $w) {
        $cases[] = rpos_ref_draw('Ean8', $v, $w, 50);
    }
}
// an EAN asked to draw a seed that is not one (barcode_content id with a valid EAN item number, no generate)
foreach (['1465', '12', 'KIT 5'] as $v) {
    $cases[] = rpos_ref_draw('Ean13', $v, 250, 50);
    $cases[] = rpos_ref_draw('Ean8', $v, 250, 50);
}

// Barcode_lib::barcode_instance: which class draws, and what (the seed)
$instances = [];
$rows = [
    ['item_id' => '1465', 'item_number' => null],
    ['item_id' => '1465', 'item_number' => ''],
    ['item_id' => '7', 'item_number' => '0'],
    ['item_id' => '1465', 'item_number' => '4800016644795'],
    ['item_id' => '1465', 'item_number' => '4800016644796'],
    ['item_id' => '1465', 'item_number' => '96385074'],
    ['item_id' => '1465', 'item_number' => '1234-567'],
    ['item_id' => '1465', 'item_number' => 'ABC-1'],
    ['item_id' => '123', 'item_number' => '123'],
    ['item_id' => '9999999', 'item_number' => null],
    ['item_id' => '1234567890', 'item_number' => null],
    ['item_id' => 'KIT 5', 'item_number' => 'KIT 5'],
];
foreach (['Code39', 'Code128', 'Ean8', 'Ean13', 'Unknown'] as $type) {
    foreach (['id', 'number'] as $content) {
        foreach (['1', '0', ''] as $generate) {
            foreach ($rows as $row) {
                $GLOBALS['notices'] = [];
                $instance = Barcode_lib::barcode_instance($row, ['barcode_type' => $type, 'barcode_content' => $content, 'barcode_generate_if_empty' => $generate]);
                $instances[] = ['type' => $type, 'content' => $content, 'generate' => $generate, 'item_id' => $row['item_id'], 'item_number' => $row['item_number'],
                    'class' => substr(strrchr(get_class($instance), '\\'), 1), 'seed' => $instance->getData()];
            }
        }
    }
}

// generate() and validate() of each class
$generated = [];
foreach (['Ean13', 'Ean8', 'Code128', 'Code39'] as $type) {
    $class = 'emberlabs\\Barcode\\' . $type;
    foreach (['1', '7', '42', '1465', '3103', '99999', '1234567', '12345678', '123456789', '9999999999', 'KIT 5', '0'] as $seed) {
        $GLOBALS['notices'] = [];
        $generated[] = ['type' => $type, 'seed' => $seed, 'result' => (new $class())->generate($seed)];
    }
}
$validated = [];
$candidates = array_merge($ean13, $ean8, ['', '0', '1465', '480001664479', '4800016644796', '96385075', '1234-567', '1234 567', '12.34567', 'ABCDEFGH', '+1234567', ' 1234567', 'KIT 5', '4800016644795 ']);
foreach (['Ean13', 'Ean8', 'Code128', 'Code39'] as $type) {
    $class = 'emberlabs\\Barcode\\' . $type;
    foreach ($candidates as $candidate) {
        $GLOBALS['notices'] = [];
        $validated[] = ['type' => $type, 'value' => $candidate, 'valid' => (new $class())->validate($candidate)];
    }
}

// character_limiter($text, 40), as Barcode_lib::manage_display_layout cuts every text row
$limited = [];
foreach ([
    'Item Name 1 CC SYRINGE',
    'Item Name ACETONE/NAIL POLISH REMOVER 60ML',
    'Item Name ACETYLCYSTEINE 200MG EFFERVESCENT TAB 10S',
    'Item Name ABCDEFGHIJKLMNOPQRSTUVWXYZABCDEFGHIJKLMNOPQRSTUVWXYZ',
    'Category BABY NEEDS',
    'Item Name exactly forty characters long..',
    'Item Name exactly thirty-nine chars long',
    "Item Name tabs\tand\nnew lines   and   spaces in a long name here",
    'Item Name ÑAÑO ÑAÑO ÑAÑO ÑAÑO ÑAÑO ÑAÑO ÑAÑO ÑAÑO',
    'Item Name Paracetamol 500mg (Biogesic) tablet x 100',
    'PGT Pharmacy',
    'Item Name a b c d e f g h i j k l m n o p q r s t u',
    '                                                  x',
    'Item Name word-with-no-spaces-that-goes-on-for-ever-and-ever',
] as $text) {
    $limited[] = ['text' => $text, 'result' => character_limiter($text, 40)];
}

echo json_encode([
    'made_by' => 'RadOSPOS ' . $rel . ' (Barcode_lib + emberlabs, PHP ' . PHP_VERSION . ')',
    'draw' => $cases,
    'instances' => $instances,
    'generate' => $generated,
    'validate' => $validated,
    'character_limiter' => $limited,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
