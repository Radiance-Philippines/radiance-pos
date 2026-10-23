<?php
/*
 * Settings > Resibo (RadOSPOS views/configs/receipt_config.php). The printer lists, margins, header / footer and silent
 * printing need Firefox's jsPrintSetup add-on: without it they are disabled (the printers show N/A) and saving first
 * asks, as on OSPOS. A disabled field is not posted, so it keeps its value. The printers are this browser's own choice
 * (localStorage), never saved in the shop.
 */
use RposConfig\Form;
use RposConfig\Options;

$rpos_px = static function (string $label, string $name, int $max, string $unit, bool $print) use ($v): string {
    return Form::text_row($label, $name, $v($name), 'tw-col-2', true, ['type' => 'number', 'min' => '0', 'max' => (string) $max] + ($print ? ['data-rpos-jsprint' => true] : []), null, $unit);
};
$rpos_behaviour = static function (string $name) use ($v): string {
    $html = '';
    foreach (Options::CHECK_BEHAVIOURS as $choice) {
        $html .= Form::radio($name, $choice, $v($name) === $choice, 'config_' . $name . '_' . $choice) . "\n"; // RadOSPOS: the labels one per line (a space between them)
    }

    return Form::row(Form::label('config_' . $name, $name), Form::col('tw-col-8', $html));
};
$rpos_printer = static function (string $label, string $name): string {
    return Form::row(Form::label($label, $name), Form::col('tw-col-2', '<select name="' . $name . '" id="' . $name . '" class="tw-input" data-rpos-jsprint data-rpos-printer></select>'));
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

            <?php echo Form::submit('submit_receipt'); ?>
        </fieldset>
    </div>
</form>
