<?php
/*
 * Read every barcode in a screenshot of a barcode sheet, as a scanner would: each pixel row is split where there is
 * a long white gap (more than 30 px), each piece is read with lib/Decoder.php, and every barcode found is listed
 * once with the rows it was read on.
 *
 *   php modules/barcodes/proof/decode-png.php shot.png
 */
require __DIR__ . '/../lib/Decoder.php';

$image = imagecreatefrompng($argv[1] ?? '');
if ($image === false) {
    fwrite(STDERR, "usage: php decode-png.php <screenshot.png>\n");
    exit(1);
}
$width = imagesx($image);
$height = imagesy($image);
$found = [];
for ($y = 0; $y < $height; $y++) {
    $row = '';
    for ($x = 0; $x < $width; $x++) {
        $rgb = imagecolorat($image, $x, $y);
        $row .= ((($rgb >> 16) & 255) + (($rgb >> 8) & 255) + ($rgb & 255)) < 384 ? '1' : '0';
    }
    if (!str_contains($row, '1')) {
        continue;
    }
    preg_match_all('/1(?:[01]*?1)?(?=0{31,}|$)/', $row, $pieces, PREG_OFFSET_CAPTURE);
    foreach ($pieces[0] as [$piece, $at]) {
        $read = \RposBarcodes\Decoder::read($piece);
        if ($read !== null) {
            $key = $read['type'] . ' "' . $read['text'] . '" at x=' . $at;
            $found[$key] ??= [$y, $y];
            $found[$key][1] = $y;
        }
    }
}
foreach ($found as $key => [$from, $to]) {
    echo $key, ', rows ', $from, '-', $to, "\n";
}
echo count($found), " barcodes read\n";
