<?php
/*
 * The customer's service slip of a cash-in or cash-out (#212; the owner's dialog: on by default): plainly not an
 * invoice (the fee's invoice is the register's own): the shop, when and who, the service and its amount, the customer's
 * number masked (only its last 4 digits are kept), the wallet, the reference no., the fee's invoice no., and "THIS
 * DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX" (RMC 77-2024's words for a document that is not an invoice). 80 mm,
 * black on white; the buttons are not printed.
 * @var array $entry Wallet_store::entry()
 */
$rpos_kind = (string) $entry['kind'];
$rpos_type = (string) $entry['payment_type'];
$rpos_void = $entry['voided_at'] !== null;
?>
<!doctype html>
<html lang="<?php echo rpos_e(\Radiance\Lang::code()); ?>" id="rpos">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title><?php echo rpos_e(($shop !== '' ? $shop . ' | ' : '') . 'E-WALLET SERVICE SLIP'); ?></title>
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/radiance-base.css')); ?>">
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-icons.css')); ?>">
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/tailwind.css')); ?>">
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-office.css')); ?>">
    <style>@page { size: 80mm auto; margin: 3mm; }</style>
</head>
<body class="rpos-cashup-slip-page rpos-cashup-slip-80">
    <div class="rpos-cashup-slip-bar print_hide">
        <button type="button" class="tw-btn tw-btn-primary tw-btn-sm" onclick="(window.RposPrinter ? window.RposPrinter.print(true) : window.print())"><?php echo rpos_icon('print'); ?><?php echo rpos_t('rpos_ewallet_print_slip'); ?></button>
        <button type="button" class="tw-btn tw-btn-sm" onclick="window.close()"><?php echo rpos_icon('remove'); ?><?php echo rpos_t('rpos_ewallet_close'); ?></button>
    </div>
    <main class="rpos-cashup-slip" data-rpos-escpos="slip" data-rpos-direct-failed="<?php echo rpos_t('common_direct_print_failed'); ?>" data-rpos-direct-reasons="<?php echo rpos_e((string) json_encode(['usb_held' => \Radiance\Lang::line('common_direct_print_usb_held'), 'usb_busy' => \Radiance\Lang::line('common_direct_print_usb_busy'), 'no_bluetooth' => \Radiance\Lang::line('common_direct_print_no_bluetooth'), 'serial_open' => \Radiance\Lang::line('common_direct_print_serial_open')], JSON_UNESCAPED_UNICODE)); ?>" aria-labelledby="rpos-ew-slip-title">
        <header class="rpos-cashup-slip-head">
            <?php if ($shop !== '') : ?><div class="rpos-cashup-slip-shop"><?php echo rpos_e($shop); ?></div><?php endif; ?>
            <?php if ($address !== '') : ?><div class="rpos-cashup-slip-address"><?php echo nl2br(rpos_e($address)); ?></div><?php endif; ?>
            <h1 class="rpos-cashup-slip-title" id="rpos-ew-slip-title">E-WALLET SERVICE SLIP</h1>
            <?php if ($rpos_void) : ?><div class="rpos-cashup-slip-deleted">VOID</div><?php endif; ?>
        </header>
        <table class="rpos-cashup-slip-table">
            <tbody>
                <tr><th scope="row"><?php echo rpos_e($when); ?></th><td><?php echo rpos_e(trim((string) ($entry['first_name'] ?? '') . ' ' . (string) ($entry['last_name'] ?? ''))); ?></td></tr>
                <tr class="rpos-cashup-slip-strong"><th scope="row"><?php echo rpos_e($rpos_type . ($rpos_kind === 'cash_in' ? ' cash-in' : ' cash-out')); ?></th><td><?php echo rpos_e($amount_text((int) $entry['amount'])); ?></td></tr>
                <?php if ((string) $entry['customer_last4'] !== '') : ?>
                    <tr><th scope="row"><?php echo $rpos_kind === 'cash_in' ? 'Sent to' : 'Received from'; ?></th><td>09•• ••• <?php echo rpos_e((string) $entry['customer_last4']); ?></td></tr>
                <?php endif; ?>
                <tr><th scope="row"><?php echo $rpos_kind === 'cash_in' ? 'From' : 'To'; ?></th><td><?php echo rpos_e((string) $entry['wallet_name']); ?></td></tr>
                <tr><th scope="row">Ref. No.</th><td><?php echo rpos_e((string) $entry['reference']); ?></td></tr>
                <?php if ($invoice !== null) : ?>
                    <tr><th scope="row">Fee <?php echo rpos_e($amount_text((int) $entry['fee'])); ?></th><td>Invoice # <?php echo rpos_e($invoice); ?></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        <p class="rpos-cashup-slip-printed"><?php echo rpos_t($rpos_kind === 'cash_in' ? 'rpos_ewallet_slip_keep_in' : 'rpos_ewallet_slip_keep_out', $rpos_type); ?></p>
        <p class="rpos-cashup-slip-verdict"><b>THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX</b></p>
    </main>
<script src="<?php echo rpos_e(rpos_asset('js/rpos-escpos.js')); ?>" defer></script>
<script src="<?php echo rpos_e(rpos_asset('js/rpos-printer.js')); ?>" defer></script>
</body>
</html>
