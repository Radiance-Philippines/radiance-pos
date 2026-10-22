<?php
/*
 * The barcode sheet (RadOSPOS views/barcodes/barcode_sheet.php + Barcode_lib::display_barcode): a page of its own, a
 * table of Settings > Barcode's width (%) and cell spacing, "number in row" labels a row; each label a small table:
 * first text row, the barcode, second and third text rows, centred. The body takes the barcode font's class and size.
 * The barcode is inline SVG drawn pixel for pixel as RadOSPOS's PNG (modules/barcodes/lib/Symbology.php), so it prints
 * sharp. public/css/rpos-barcodes.css: the fonts and the print rules. The page stays white in dark mode: it is a
 * sheet of labels.
 *
 * $config  Sheet::config()      $labels  Sheet::label() each      $not_saved  [name, number] not given (taken)
 */
use RposBarcodes\Sheet;

$rpos_per_row = max(1, (int) $config['barcode_num_in_row']);
$rpos_names = ['Code39' => 'Code 39', 'Code128' => 'Code 128', 'Ean8' => 'EAN 8', 'Ean13' => 'EAN 13'];
$rpos_text = static fn (array $row): string => rpos_e($row[0]) . ($row[1] ? '&#8230;' : '');
?>
<!DOCTYPE html>
<html lang="<?= rpos_e(\Radiance\Lang::code()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?= rpos_t('items_generate_barcodes') ?></title>
    <link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-barcodes.css')) ?>">
</head>

<body class="<?= rpos_e(Sheet::font_class((string) $config['barcode_font'])) ?>" style="font-size:<?= rpos_e((string) $config['barcode_font_size']) ?>px">
    <?php if ($not_saved !== []) : ?>
    <div class="rpos-barcodes-note" role="status">
        <?php foreach ($not_saved as [$rpos_name, $rpos_number]) : ?>
        <p><?= rpos_t('rpos_barcodes_number_taken', $rpos_name, $rpos_number) ?></p>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <table cellspacing="<?= rpos_e((string) $config['barcode_page_cellspacing']) ?>" width="<?= rpos_e($config['barcode_page_width'] . '%') ?>">
        <tr>
            <?php foreach ($labels as $rpos_i => $rpos_label) : ?>
            <?php if ($rpos_i % $rpos_per_row === 0 && $rpos_i !== 0) : ?>
        </tr>
        <tr>
            <?php endif; ?>
            <td><table class="rpos-label">
                <tr><td align="center"><?= $rpos_text($rpos_label['rows'][0]) ?></td></tr>
                <tr><td align="center"><?php if ($rpos_label['drawing'] !== null) : ?><?= $rpos_label['drawing']->svg((string) $rpos_label['seed']) ?><?php else : ?><span class="rpos-barcode-error"><?= rpos_t('rpos_barcodes_cannot_encode', $rpos_label['error']['value'], $rpos_names[$rpos_label['error']['type']] ?? $rpos_label['error']['type']) ?></span><?php endif; ?></td></tr>
                <tr><td align="center"><?= $rpos_text($rpos_label['rows'][1]) ?></td></tr>
                <tr><td align="center"><?= $rpos_text($rpos_label['rows'][2]) ?></td></tr>
            </table></td>
            <?php endforeach; ?>
        </tr>
    </table>
</body>

</html>
