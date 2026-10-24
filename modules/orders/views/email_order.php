<?php
/*
 * An order to the supplier by email (owner, 2026-10-25: "but make it not for email receipt. can email suppliers for
 * orders."; #77), in the customer email's design (modules/sales/views/email_message.php, #79): the shop's logo or
 * name on its brand colour, the headline (what it is, the number, the date), a greeting, who is ordering and where it
 * goes, each item with its quantity (packs x pack size) and cost, the total, the shop's note, then the shop's address
 * and phone. Made for mail programs: tables, inline styles, 600 px at most, web-safe fonts, no pictures in the mail.
 * $m: Order_mail::data()
 */
use Radiance\Lang;

$brand = Sales_mail::brand((string) $m['logo']);
$tint = \Radiance\Brand::tint($brand);
$ink = '#0f172a';
$muted = '#64748b';
$line = '#e2e8f0';
$font = "font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
$logo = Sales_mail::logo_src((string) $m['logo']);
$label = static fn (string $text): string => '<div style="font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:' . $muted . ';">' . rpos_e($text) . '</div>';
?>
<!doctype html>
<html lang="<?php echo rpos_e(substr(Lang::code(), 0, 2)); ?>">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title><?php echo rpos_e($m['subject']); ?></title></head>
<body style="margin:0;padding:0;background:#f4f7fb;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f7fb;">
<tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border:1px solid <?php echo $line; ?>;border-radius:16px;border-collapse:separate;overflow:hidden;">
    <tr>
        <td style="background:<?php echo $brand; ?>;padding:22px 28px;<?php echo $font; ?>">
            <?php if ($logo !== '') : ?>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td style="background:#ffffff;border-radius:10px;padding:6px 10px;"><img src="<?php echo rpos_e($logo); ?>" alt="<?php echo rpos_e($m['company']); ?>" height="44" style="display:block;height:44px;max-width:220px;border:0;"></td></tr></table>
            <div style="margin-top:10px;font-size:18px;font-weight:700;color:#ffffff;"><?php echo rpos_e($m['company']); ?></div>
            <?php else : ?>
            <div style="font-size:22px;font-weight:700;color:#ffffff;letter-spacing:-.01em;"><?php echo rpos_e($m['company']); ?></div>
            <?php endif; ?>
        </td>
    </tr>
    <tr>
        <td style="padding:26px 28px 8px;<?php echo $font; ?>">
            <div style="font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:<?php echo $brand; ?>;"><?php echo rpos_t('rpos_orders_email_title'); ?></div>
            <div style="margin-top:4px;font-size:34px;line-height:1.15;font-weight:800;color:<?php echo $ink; ?>;"><?php echo rpos_e($m['number']); ?></div>
            <div style="margin-top:6px;font-size:14px;color:<?php echo $muted; ?>;"><?php echo rpos_e($m['date'] . ' · ' . Order_mail::items_text(count($m['lines']))); ?></div>
            <p style="margin:18px 0 0;font-size:15px;line-height:1.55;color:#334155;"><?php echo rpos_e($m['hello']); ?><br><?php echo rpos_e($m['intro']); ?></p>
        </td>
    </tr>
    <tr>
        <td style="padding:16px 28px 4px;<?php echo $font; ?>">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
                <td valign="top" width="50%" style="padding:0 12px 0 0;<?php echo $font; ?>"><?php echo $label(Lang::line('rpos_orders_email_to')); ?><div style="margin-top:3px;font-size:14px;line-height:1.45;color:<?php echo $ink; ?>;"><?php echo nl2br(rpos_e($m['supplier_block'])); ?></div></td>
                <td valign="top" width="50%" style="<?php echo $font; ?>"><?php echo $label(Lang::line('rpos_orders_deliver_to')); ?><div style="margin-top:3px;font-size:14px;line-height:1.45;color:<?php echo $ink; ?>;"><?php echo nl2br(rpos_e($m['deliver_block'])); ?></div></td>
            </tr></table>
        </td>
    </tr>
    <tr>
        <td style="padding:14px 28px 0;<?php echo $font; ?>">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px solid <?php echo $line; ?>;">
                <?php foreach ($m['lines'] as $item) : ?>
                <tr>
                    <td style="padding:12px 0;border-bottom:1px solid <?php echo $line; ?>;<?php echo $font; ?>">
                        <div style="font-size:15px;font-weight:600;color:<?php echo $ink; ?>;"><?php echo rpos_e($item['name']); ?></div>
                        <div style="margin-top:2px;font-size:13px;color:<?php echo $muted; ?>;"><?php echo rpos_e($item['sub']); ?></div>
                        <?php if ($item['left'] !== '') : ?><div style="margin-top:2px;font-size:13px;font-weight:600;color:<?php echo $brand; ?>;"><?php echo rpos_e($item['left']); ?></div><?php endif; ?>
                    </td>
                    <td align="right" valign="top" style="padding:12px 0 12px 12px;border-bottom:1px solid <?php echo $line; ?>;<?php echo $font; ?>">
                        <div style="font-size:15px;font-weight:700;color:<?php echo $ink; ?>;white-space:nowrap;"><?php echo rpos_e($item['quantity']); ?></div>
                        <?php if ($item['total'] !== '') : ?><div style="margin-top:2px;font-size:13px;color:<?php echo $muted; ?>;white-space:nowrap;"><?php echo rpos_e($item['total']); ?></div><?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </td>
    </tr>
    <?php if ($m['total'] !== '') : ?>
    <tr>
        <td style="padding:12px 28px 4px;<?php echo $font; ?>">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                <tr><td style="<?php echo $font; ?>padding:10px 0 4px;font-size:17px;font-weight:800;color:<?php echo $ink; ?>;"><?php echo rpos_t('rpos_orders_email_total'); ?></td>
                    <td align="right" style="<?php echo $font; ?>padding:10px 0 4px;font-size:17px;font-weight:800;color:<?php echo $ink; ?>;white-space:nowrap;"><?php echo rpos_e($m['total']); ?></td></tr>
            </table>
        </td>
    </tr>
    <?php endif; ?>
    <?php if ($m['note'] !== '') : ?>
    <tr><td style="padding:14px 28px 0;<?php echo $font; ?>"><div style="padding:12px 14px;background:#f8fafc;border-left:3px solid <?php echo $brand; ?>;border-radius:0 10px 10px 0;font-size:14px;line-height:1.5;color:#334155;"><?php echo nl2br(rpos_e($m['note'])); ?></div></td></tr>
    <?php endif; ?>
    <tr>
        <td style="padding:24px 28px 26px;<?php echo $font; ?>">
            <div style="padding:16px 18px;background:<?php echo $tint; ?>;border-radius:12px;text-align:center;font-size:15px;line-height:1.5;font-weight:600;color:<?php echo $brand; ?>;"><?php echo rpos_e($m['confirm']); ?></div>
            <div style="margin-top:18px;text-align:center;font-size:12px;line-height:1.6;color:<?php echo $muted; ?>;">
                <strong style="color:#334155;"><?php echo rpos_e($m['company']); ?></strong><br>
                <?php echo nl2br(rpos_e((string) $m['address'])); ?><?php if ((string) $m['phone'] !== '') : ?><br><?php echo rpos_e((string) $m['phone']); ?><?php endif; ?><?php if ((string) $m['email'] !== '') : ?><br><?php echo rpos_e((string) $m['email']); ?><?php endif; ?>
            </div>
        </td>
    </tr>
</table>
<div style="margin-top:14px;<?php echo $font; ?>font-size:11px;color:#94a3b8;"><?php echo rpos_e(Lang::line('rpos_orders_email_sent_by', (string) $m['company'], (string) $m['employee'])); ?></div>
</td></tr>
</table>
</body>
</html>
