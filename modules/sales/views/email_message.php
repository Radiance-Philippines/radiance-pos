<?php
/*
 * The customer email (owner, 2026-10-25: "can the email receipt different??? make it more beaiutiful", "so as the
 * invoice", "keep both"; #79): one design for the receipt, invoice, tax invoice, quote and work order.
 * - The header: the shop's logo (a link to the shop's own uploads: mail programs do not show pictures written into
 *   the mail) or its name.
 * - The headline: what it is, the amount, the number and the time; a greeting, or the shop's own invoice message.
 * - The items, the totals with VAT, how it was paid, the change.
 * - The footer: the shop's footer line (Return Policy, the shops' own tagline) on a receipt or an invoice only, as
 *   they print (a quote or a work order has none: "SERVES AS A SALES INVOICE" is never on a quote, #76), its
 *   address and phone.
 * Made for mail programs: tables, inline styles, 600 px at most, web-safe fonts, no pictures in the mail itself.
 * $r: Sales::receipt_data() (+ kind for a document), $kind: receipt | invoice | tax_invoice | quote | work_order,
 * $intro: the opening line (plain text)
 */
use Radiance\Lang;
use Radiance\Pos\Line;

$p = $r['page'];
$d = $r['display'];
// the shop's brand colour from its logo (#79: "make the theme relative to the brand"), else Radiance's blue
$brand = Sales_mail::brand((string) $r['logo']);
$tint = \Radiance\Brand::tint($brand);
$ink = '#0f172a';
$muted = '#64748b';
$line = '#e2e8f0';
$font = "font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
$title = Lang::line(['receipt' => 'sales_receipt', 'invoice' => 'sales_invoice', 'tax_invoice' => 'sales_tax_invoice', 'quote' => 'sales_quote', 'work_order' => 'sales_work_order'][$kind] ?? 'sales_receipt');
$number = match ($kind) {
    'invoice', 'tax_invoice' => (string) ($r['invoice_number'] ?? ''),
    'quote' => (string) ($r['quote_number'] ?? ''),
    'work_order' => (string) ($r['work_order_number'] ?? ''),
    default => '',
};
$number = $number !== '' ? $number : (string) $r['number'];
$prices = $kind !== 'work_order' || !empty($r['print_price_info']);
// a link to the shop's uploads, or on a local shop (http) the picture in the mail, so the preview shows it
$logo = Sales_mail::logo_src((string) $r['logo']);
$change = $r['amount_change'];
$row = static fn (string $label, string $value, string $style = ''): string => '<tr><td style="' . $font . 'padding:4px 0;font-size:14px;color:#334155;' . $style . '">' . rpos_e($label) . '</td>'
    . '<td align="right" style="' . $font . 'padding:4px 0;font-size:14px;color:' . $ink . ';white-space:nowrap;' . $style . '">' . rpos_e($value) . '</td></tr>';
// the stock placeholders are not the shop's words
$placeholders = ['this is a default comment', 'this is a default quote comment'];
$note = trim((string) ($r['comments'] ?? ''));
// the shop's footer line, without the rows typed to divide a paper receipt (the stored text is not changed)
$footer = in_array($kind, ['receipt', 'invoice', 'tax_invoice'], true) ? Sales_mail::footer_text((string) $r['return_policy']) : '';
?>
<!doctype html>
<html lang="<?php echo rpos_e(substr(\Radiance\Lang::code(), 0, 2)); ?>">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title><?php echo rpos_e($title . ' ' . $number); ?></title></head>
<body style="margin:0;padding:0;background:#f4f7fb;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f7fb;">
<tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border:1px solid <?php echo $line; ?>;border-radius:16px;border-collapse:separate;overflow:hidden;">
    <tr>
        <td style="background:<?php echo $brand; ?>;padding:22px 28px;<?php echo $font; ?>">
            <?php if ($logo !== '') : ?>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td style="background:#ffffff;border-radius:10px;padding:6px 10px;"><img src="<?php echo rpos_e($logo); ?>" alt="<?php echo rpos_e($r['company']); ?>" height="44" style="display:block;height:44px;max-width:220px;border:0;"></td></tr></table>
            <?php if ($r['show_company']) : ?><div style="margin-top:10px;font-size:18px;font-weight:700;color:#ffffff;"><?php echo rpos_e($r['company']); ?></div><?php endif; ?>
            <?php else : ?>
            <div style="font-size:22px;font-weight:700;color:#ffffff;letter-spacing:-.01em;"><?php echo rpos_e($r['company']); ?></div>
            <?php endif; ?>
        </td>
    </tr>
    <tr>
        <td style="padding:26px 28px 8px;<?php echo $font; ?>">
            <div style="font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:<?php echo $brand; ?>;"><?php echo rpos_e($title); ?></div>
            <?php if ($prices) : ?><div style="margin-top:4px;font-size:34px;line-height:1.15;font-weight:800;color:<?php echo $ink; ?>;"><?php echo rpos_e($p['display']['total'] ?? ''); ?></div><?php endif; ?>
            <div style="margin-top:6px;font-size:14px;color:<?php echo $muted; ?>;"><?php echo rpos_e($number . ' · ' . $r['time']); ?></div>
            <?php if ($intro !== '') : ?><p style="margin:18px 0 0;font-size:15px;line-height:1.55;color:#334155;"><?php echo nl2br(rpos_e($intro)); ?></p><?php endif; ?>
        </td>
    </tr>
    <tr>
        <td style="padding:16px 28px 4px;<?php echo $font; ?>">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
                <?php if ($r['customer'] !== null) : ?>
                <td valign="top" style="padding:0 12px 0 0;<?php echo $font; ?>"><div style="font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:<?php echo $muted; ?>;"><?php echo rpos_t('customers_customer'); ?></div><div style="margin-top:3px;font-size:14px;line-height:1.45;color:<?php echo $ink; ?>;"><?php echo nl2br(rpos_e($kind === 'receipt' ? (string) $r['customer'] : (string) ($r['customer_info'] ?? $r['customer']))); ?></div></td>
                <?php endif; ?>
                <td valign="top" align="right" style="<?php echo $font; ?>"><div style="font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:<?php echo $muted; ?>;"><?php echo rpos_t('rpos_sales_email_rep'); ?></div><div style="margin-top:3px;font-size:14px;color:<?php echo $ink; ?>;"><?php echo rpos_e((string) $r['employee']); ?></div></td>
            </tr></table>
        </td>
    </tr>
    <tr>
        <td style="padding:14px 28px 0;<?php echo $font; ?>">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px solid <?php echo $line; ?>;">
                <?php foreach ($r['lines'] as $item) : ?>
                <?php if ((int) $item['print_option'] !== Line::PRINT_YES) {
                    continue;
                } ?>
                <?php
                $sub = $item['shown']['quantity'] . ($prices ? ' × ' . $item['shown']['price'] : '');
                if ($item['discount']->gt(0)) {
                    $sub .= ' · ' . ((int) $item['discount_type'] === Line::FIXED ? $d->currency($item['discount']) : $d->decimals($item['discount']) . '%') . ' ' . Lang::line('sales_discount');
                }
                ?>
                <tr>
                    <td style="padding:12px 0;border-bottom:1px solid <?php echo $line; ?>;<?php echo $font; ?>">
                        <div style="font-size:15px;font-weight:600;color:<?php echo $ink; ?>;"><?php echo rpos_e(ucfirst((string) $item['name'])); ?></div>
                        <div style="margin-top:2px;font-size:13px;color:<?php echo $muted; ?>;"><?php echo rpos_e($sub); ?></div>
                        <?php if (!empty($r['show_description']) && (string) $item['description'] !== '') : ?><div style="margin-top:2px;font-size:13px;color:<?php echo $muted; ?>;"><?php echo rpos_e((string) $item['description']); ?></div><?php endif; ?>
                        <?php if (!empty($r['show_serialnumber']) && (string) $item['serialnumber'] !== '') : ?><div style="margin-top:2px;font-size:12px;color:<?php echo $muted; ?>;"><?php echo rpos_e((string) $item['serialnumber']); ?></div><?php endif; ?>
                    </td>
                    <td align="right" valign="top" style="padding:12px 0;border-bottom:1px solid <?php echo $line; ?>;font-size:15px;font-weight:600;color:<?php echo $ink; ?>;white-space:nowrap;<?php echo $font; ?>"><?php echo $prices ? rpos_e($item['shown']['discounted_total']) : ''; ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
        </td>
    </tr>
    <?php if ($prices) : ?>
    <tr>
        <td style="padding:12px 28px 4px;<?php echo $font; ?>">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                <?php echo $row(Lang::line('sales_sub_total'), (string) ($p['display']['subtotal'] ?? '')); ?>
                <?php if (isset($p['discount']) && $p['discount']->gt(0)) : ?>
                    <?php echo $row(Lang::line('sales_discount'), (string) ($p['display']['discount_negated'] ?? '')); ?>
                <?php endif; ?>
                <?php foreach ($r['taxes'] as $tax) : ?>
                    <?php echo $row((string) $tax['label'], (string) $tax['amount']); ?>
                <?php endforeach; ?>
                <tr><td colspan="2" style="padding:6px 0 0;border-bottom:1px solid <?php echo $line; ?>;font-size:0;line-height:0;">&nbsp;</td></tr>
                <?php echo $row(Lang::line('sales_total'), (string) ($p['display']['total'] ?? ''), 'padding-top:10px;font-size:17px;font-weight:800;color:' . $ink . ';'); ?>
                <?php foreach ($r['payments'] as $payment) : ?>
                    <?php echo $row((string) $payment['type'], (string) $payment['paid'], 'color:' . $muted . ';'); ?>
                <?php endforeach; ?>
                <?php if ($r['giftcard_balance'] !== null) : ?>
                    <?php echo $row(Lang::line('sales_giftcard_balance'), (string) $r['giftcard_balance'], 'color:' . $muted . ';'); ?>
                <?php endif; ?>
                <?php if ($kind === 'receipt' || $r['payments'] !== []) : ?>
                    <?php echo $row(Lang::line($change->sign() >= 0 ? (!empty($r['only_check']) ? 'sales_check_balance' : 'sales_change_due') : 'sales_amount_due'), (string) ($p['display']['amount_change'] ?? ''), 'color:' . $muted . ';'); ?>
                <?php endif; ?>
            </table>
        </td>
    </tr>
    <?php endif; ?>
    <?php if ($note !== '' && !in_array(strtolower($note), $placeholders, true)) : ?>
    <tr><td style="padding:14px 28px 0;<?php echo $font; ?>"><div style="padding:12px 14px;background:#f8fafc;border-left:3px solid <?php echo $brand; ?>;border-radius:0 10px 10px 0;font-size:14px;line-height:1.5;color:#334155;"><?php echo nl2br(rpos_e($note)); ?></div></td></tr>
    <?php endif; ?>
    <tr>
        <td style="padding:24px 28px 26px;<?php echo $font; ?>">
            <?php if (\Radiance\Plan::free() && in_array($kind, ['receipt', 'invoice', 'tax_invoice'], true)) : /* a free shop's receipt is not an official one (core/Plan) */ ?>
            <div style="margin-bottom:12px;text-align:center;font-size:13px;font-weight:700;color:#334155;"><?php echo rpos_e(\Radiance\Plan::not_official()); ?></div>
            <?php endif; ?>
            <?php if ($footer !== '') : ?>
            <div style="padding:16px 18px;background:<?php echo $tint; ?>;border-radius:12px;text-align:center;font-size:15px;line-height:1.5;font-weight:600;color:<?php echo $brand; ?>;"><?php echo nl2br(rpos_e($footer)); ?></div>
            <?php endif; ?>
            <div style="margin-top:18px;text-align:center;font-size:12px;line-height:1.6;color:<?php echo $muted; ?>;">
                <strong style="color:#334155;"><?php echo rpos_e($r['company']); ?></strong><br>
                <?php echo nl2br(rpos_e((string) $r['address'])); ?><?php if ((string) $r['phone'] !== '') : ?><br><?php echo rpos_e((string) $r['phone']); ?><?php endif; ?>
            </div>
        </td>
    </tr>
</table>
<div style="margin-top:14px;<?php echo $font; ?>font-size:11px;color:#94a3b8;"><?php echo rpos_e(Lang::line('rpos_sales_email_sent_by', $r['company'])); ?></div>
</td></tr>
</table>
</body>
</html>
