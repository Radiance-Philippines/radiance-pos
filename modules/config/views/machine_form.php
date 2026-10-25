<?php
/*
 * A BIR machine's form (#86), in the slide-over: its name, stock location, MIN, serial number, PTU number and the PTU's
 * date issued (modules/reports/bir/Bir_machines::parse checks them). The counters are never typed: they move only with
 * the sales and the Z-Readings. A machine that has issued a number keeps its MIN and serial number once set.
 * @var array<string, mixed>|null $machine the stored one, null for a new machine
 * @var array<string, string> $values
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var array<int, string> $locations
 */
use RposConfig\Form;

$rpos_id = $machine !== null ? (int) $machine['machine_id'] : 0;
$rpos_action = rpos_url('config/save_machine/' . $rpos_id);
$rpos_fixed = $machine !== null && $machine['issued'];
$rpos_row = static function (string $field, string $label, string $control, bool $required = false, string $help = '') use ($errors): string {
    return '<div class="' . Form::ROW . (isset($errors[$field]) ? ' has-error' : '') . '">'
        . '<label for="rpos-machine-' . $field . '" class="tw-form-label tw-col-3' . ($required ? ' required' : '') . '">' . rpos_t($label) . '</label>'
        . '<div class="tw-col-8">' . $control . ($help !== '' ? '<p class="rpos-machine-help">' . rpos_t($help) . '</p>' : '') . '</div></div>';
};
$rpos_input = static fn (string $field, array $attrs = []): string => Form::input($field, (string) ($values[$field] ?? ''), ['id' => 'rpos-machine-' . $field] + $attrs);
?>
<div id="rpos-machine-form-wrap" class="rpos-office-form rpos-machine-form" data-rpos-dialog-default="submit">
    <div id="required_fields_message"><?php echo rpos_t('common_fields_required_message'); ?></div>
    <ul class="error_message_box"<?php echo $errors !== [] ? ' role="alert"' : ''; ?>>
        <?php foreach ($errors as $rpos_field => [$rpos_key, $rpos_args]) : ?>
            <li><label class="has-error" data-field="<?php echo rpos_e((string) $rpos_field); ?>"><?php echo rpos_t($rpos_key, ...$rpos_args); ?></label></li>
        <?php endforeach; ?>
    </ul>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos-machine-form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos-machine-form-wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <fieldset>
            <?php echo $rpos_row('name', 'rpos_bir_machine_name', $rpos_input('name', ['maxlength' => (string) Bir_machines::MAX['name'], 'required' => true]), true, 'rpos_bir_machine_name_help'); ?>
            <?php echo $rpos_row('location_id', 'rpos_bir_machine_location', Form::select('location_id', ['' => \Radiance\Lang::line('rpos_bir_not_set')] + $locations, (string) ($values['location_id'] ?? ''), ['id' => 'rpos-machine-location_id']), true); ?>
            <?php echo $rpos_row('min', 'rpos_bir_machine_min', $rpos_input('min', ['maxlength' => (string) Bir_machines::MAX['min'], 'readonly' => $rpos_fixed && (string) $machine['min'] !== '']), false, $rpos_fixed && (string) $machine['min'] !== '' ? 'rpos_bir_machine_fixed' : 'rpos_bir_machine_min_help'); ?>
            <?php echo $rpos_row('serial_no', 'rpos_bir_machine_serial_no', $rpos_input('serial_no', ['maxlength' => (string) Bir_machines::MAX['serial_no'], 'readonly' => $rpos_fixed && (string) $machine['serial_no'] !== '']), false, 'rpos_bir_machine_serial_help'); ?>
            <?php echo $rpos_row('ptu_no', 'rpos_bir_machine_ptu_no', $rpos_input('ptu_no', ['maxlength' => (string) Bir_machines::MAX['ptu_no']]), false, 'rpos_bir_machine_ptu_help'); ?>
            <?php echo $rpos_row('ptu_date', 'rpos_bir_machine_ptu_date', $rpos_input('ptu_date', ['type' => 'date'])); ?>
        </fieldset>
    </form>
</div>
