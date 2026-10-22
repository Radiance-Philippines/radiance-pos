<?php
/*
 * The invoice / quote / work order by email (RadOSPOS sent views/sales/<type>_email.php as a PDF attachment made with
 * dompdf; radiance-pos has no PDF library, so the document is the mail itself): the printed page with
 * css/invoice.css inline in a <style> block (mail programs keep it), the logo as a picture in the mail.
 */
$r = $receipt;
if ($r['logo'] !== '' && defined('RPOS_TENANT_DIR') && is_file(RPOS_TENANT_DIR . '/uploads/' . $r['logo']) && preg_match('/\.(png|jpe?g|gif|webp)$/i', $r['logo'], $m)) {
    $r['logo_data'] = 'data:image/' . strtolower(str_replace('jpg', 'jpeg', $m[1])) . ';base64,' . base64_encode((string) file_get_contents(RPOS_TENANT_DIR . '/uploads/' . $r['logo']));
}
$r['logo'] = ''; // a link to the shop's site would not show in the mail
?>
<style>
    #page-wrap { width: 100%; margin: 0 auto; max-width: 800px; font-family: Arial, Helvetica, sans-serif; }
    #page-wrap table { border-collapse: collapse; }
    #page-wrap table td, #page-wrap table th { border: 1px solid black; padding: 5px; }
    #header { margin: 20px 0; background: #222; text-align: center; color: white; font-size: 2.0em; font-weight: bold; letter-spacing: 4px; padding: 10px 0; }
    #logo { text-align: right; margin-top: 15px; float: left; max-height: 150px; overflow: hidden; }
    #customer-title { height: 100px; float: right; margin-top: 40px; }
    #block2 { overflow: hidden; width: 100%; }
    #company-title { float: left; }
    #meta { margin-top: 1px; width: 300px; float: right; }
    #meta td { text-align: right; }
    #meta td.meta-head { text-align: left; background: #eee; }
    #items { clear: both; width: 100%; margin: 30px 0 0 0; border: 1px solid black; }
    #items th { background: #eee; text-align: center; }
    #items tr.item-row td { border: 0; vertical-align: top; }
    #items td.total-line { border-right: 0; text-align: right; }
    #items td.total-value { border-left: 0; padding: 10px; }
    #items td.blank { border: 0; }
    #terms { text-align: center; margin: 20px 0 0 0; }
    #terms h5 { text-transform: uppercase; font-size: 13px; letter-spacing: 10px; border-bottom: 1px solid black; padding: 0 0 8px 0; margin: 0 0 8px 0; }
</style>
<?php if (!empty($r['logo_data'])) : ?>
    <div style="text-align:left;"><img src="<?php echo $r['logo_data']; ?>" alt="company_logo" style="max-height:150px;max-width:270px;" /></div>
<?php endif; ?>
<?php $r['barcode'] = ($png = Code128::png($r['number'], 50)) === null ? '' : '<img src="data:image/png;base64,' . base64_encode($png) . '" alt="' . rpos_e($r['number']) . '" />'; ?>
<?php require __DIR__ . '/document_page.php'; ?>
