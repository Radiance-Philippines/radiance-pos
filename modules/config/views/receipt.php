<?php
/*
 * Settings > Resibo. The printer lists, margins, header / footer and silent
 * printing need Firefox's jsPrintSetup add-on: without it they are disabled (the printers show N/A) and saving first
 * asks. A disabled field is not posted, so it keeps its value. The printers are this browser's own choice
 * (localStorage), never saved in the shop.
 * Direct printer (this device, #383): the same kind of device-local choice for a 58 / 80 mm thermal printer that takes
 * the receipt as ESC/POS over USB, Bluetooth or serial, no print window (ts/rpos-printer.ts, ts/rpos-printer-settings.ts,
 * docs/PRINTERS.md). Its controls have no name, so nothing of them is posted; their words ride on the box as data-*.
 */
use RposConfig\Form;
use RposConfig\Options;

$rpos_px = static function (string $label, string $name, int $max, string $unit, bool $print) use ($v): string {
    return Form::text_row($label, $name, $v($name), 'tw-col-2', true, ['type' => 'number', 'min' => '0', 'max' => (string) $max] + ($print ? ['data-rpos-jsprint' => true] : []), null, $unit);
};
$rpos_behaviour = static function (string $name) use ($v): string {
    $html = '';
    foreach (Options::CHECK_BEHAVIOURS as $choice) {
        $html .= Form::radio($name, $choice, $v($name) === $choice, 'config_' . $name . '_' . $choice) . "\n"; // the labels one per line (a space between them)
    }

    return Form::row(Form::label('config_' . $name, $name), Form::col('tw-col-8', $html));
};
$rpos_printer = static function (string $label, string $name): string {
    return Form::row(Form::label($label, $name), Form::col('tw-col-2', '<select name="' . $name . '" id="' . $name . '" class="tw-input" data-rpos-jsprint data-rpos-printer></select>'));
};

/** The direct printer's box (#383): a status line, the connect buttons, paper width, cut, Test print and Forget */
$rpos_direct = static function (): string {
    $texts = [
        'none' => 'status_none', 'ready' => 'status_ready', 'away' => 'status_away', 'printing' => 'status_printing',
        'error' => 'status_error', 'denied' => 'status_denied', 'cancelled' => 'status_cancelled', 'usbheld' => '=common_direct_print_usb_held', 'usbbusy' => '=common_direct_print_usb_busy',
        'nobluetooth' => '=common_direct_print_no_bluetooth', 'serialopen' => '=common_direct_print_serial_open', 'nolinuxble' => 'no_ble_linux', 'noapi' => 'no_api',
        'noapiany' => 'no_api_any', 'sent' => 'test_sent', 'forgotten' => 'forgotten', 'kindusb' => 'kind_usb',
        'kindble' => 'kind_ble', 'kindserial' => 'kind_serial',
    ];
    $data = ' data-shop="' . rpos_e(\Radiance\AppConfig::get('company')) . '"';
    foreach ($texts as $attr => $key) {
        // a key starting with = is a whole language key (the lines shared with the receipt pages' failed-print toast)
        $data .= ' data-' . $attr . '="' . rpos_t($key[0] === '=' ? substr($key, 1) : 'rpos_config_direct_' . $key) . '"';
    }
    $button = static fn (string $id, string $icon, string $key, string $kind = ''): string => '<button type="button" class="tw-btn tw-btn-default tw-btn-sm" id="' . $id . '"' . ($kind !== '' ? ' data-kind="' . $kind . '"' : '') . '>' . rpos_icon($icon) . rpos_t('rpos_config_direct_' . $key) . '</button>';
    $paper = '<select id="rpos_direct_paper" class="tw-input tw-input-sm"><option value="58">' . rpos_t('rpos_config_direct_paper_58') . '</option><option value="80">' . rpos_t('rpos_config_direct_paper_80') . '</option></select>';
    $body = '<div class="rpos-direct" id="rpos_direct_printer" data-rpos-direct' . $data . '>'
        . '<p class="rpos-help" id="rpos_direct_status" role="status" aria-live="polite"></p>'
        . '<div class="rpos-direct-buttons" style="display:flex;flex-wrap:wrap;gap:8px;margin:8px 0">'
        . $button('rpos_direct_usb', 'hdd', 'usb', 'usb') . $button('rpos_direct_ble', 'link-2', 'ble', 'ble') . $button('rpos_direct_serial', 'monitor', 'serial', 'serial')
        . '</div>'
        . Form::row(Form::label('rpos_config_direct_paper', 'rpos_direct_paper'), Form::col('tw-col-4', $paper))
        . Form::row('<label class="tw-form-label tw-col-2" for="rpos_direct_cut">' . rpos_t('rpos_config_direct_cut') . '</label>', Form::col('tw-col-1', '<input type="checkbox" id="rpos_direct_cut" checked>'))
        . '<div class="rpos-direct-buttons" style="display:flex;flex-wrap:wrap;gap:8px;margin:8px 0">'
        . $button('rpos_direct_test', 'print', 'test') . $button('rpos_direct_forget', 'unlink', 'forget')
        . '</div></div>';

    return Form::section('direct_printer', 'rpos_config_direct_title', 'rpos_config_direct_intro', $body);
};

echo Form::open('save_receipt', 'receipt_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('receipt'); ?>

            <?php echo Form::select_row('config_receipt_template', 'receipt_template', Options::receipt_templates(), $v('receipt_template')); ?>
            <?php echo $rpos_px('config_receipt_font_size', 'receipt_font_size', 20, 'px', false); ?>
            <?php echo $rpos_px('config_print_delay_autoreturn', 'print_delay_autoreturn', 30, 's', false); ?>
            <?php echo $rpos_behaviour('email_receipt_check_behaviour'); ?>
            <?php echo $rpos_behaviour('print_receipt_check_behaviour'); ?>

            <?php foreach (['receipt_show_company_name', 'receipt_show_taxes', 'receipt_show_tax_ind', 'receipt_show_total_discount', 'receipt_show_description', 'receipt_show_serialnumber'] as $rpos_key) : ?>
                <?php echo Form::checkbox_row('config_' . $rpos_key, $rpos_key, $v($rpos_key) === '1'); ?>
            <?php endforeach; ?>
            <?php foreach (['print_silently', 'print_header', 'print_footer'] as $rpos_key) : ?>
                <?php echo Form::row(Form::label('config_' . $rpos_key, $rpos_key), Form::col('tw-col-1', Form::checkbox($rpos_key, $v($rpos_key) === '1', ['data-rpos-jsprint' => true]))); ?>
            <?php endforeach; ?>

            <?php echo $rpos_printer('config_receipt_printer', 'receipt_printer'); ?>
            <?php echo $rpos_printer('config_invoice_printer', 'invoice_printer'); ?>
            <?php echo $rpos_printer('config_takings_printer', 'takings_printer'); ?>

            <?php foreach (['top', 'left', 'bottom', 'right'] as $rpos_side) : ?>
                <?php echo $rpos_px('config_print_' . $rpos_side . '_margin', 'print_' . $rpos_side . '_margin', 20, 'px', true); ?>
            <?php endforeach; ?>

            <?php echo $rpos_direct(); ?>

            <?php echo Form::submit('submit_receipt'); ?>
        </fieldset>
    </div>
</form>
