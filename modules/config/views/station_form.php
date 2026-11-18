<?php
/*
 * A kitchen station's form (#392, T9), in the slide-over: its name (1 to 30 letters) and the ticket copies it prints (1 to 5).
 * Kitchen_store::parse checks them; Config::save_station saves.
 * @var array<string, mixed>|null $station the stored one, null for a new station
 * @var array<string, string> $values what was sent (a form back with what to fix)
 * @var array<string, string> $errors field => language key
 */
use RposConfig\Form;

$rpos_id = $station !== null ? (int) $station['station_id'] : 0;
$rpos_action = rpos_url('config/save_station/' . $rpos_id);
$rpos_name = $values['name'] ?? ($station !== null ? (string) $station['name'] : '');
$rpos_copies = $values['copies'] ?? ($station !== null ? (string) (int) $station['copies'] : '1');
$rpos_row = static function (string $field, string $label, string $control, string $help) use ($errors): string {
    return '<div class="' . Form::ROW . (isset($errors[$field]) ? ' has-error' : '') . '">'
        . '<label for="rpos-station-' . $field . '" class="tw-form-label required">' . rpos_t($label) . '</label>'
        . '<div class="rpos-station-control">' . $control . '<p class="rpos-kitchen-help">' . rpos_t($help) . '</p></div></div>';
};
?>
<div id="rpos-station-form-wrap" class="rpos-office-form rpos-station-form" data-rpos-dialog-default="submit">
    <div id="required_fields_message"><?php echo rpos_t('common_fields_required_message'); ?></div>
    <ul class="error_message_box"<?php echo $errors !== [] ? ' role="alert"' : ''; ?>>
        <?php foreach ($errors as $rpos_field => $rpos_key) : ?>
            <li><label class="has-error" data-field="<?php echo rpos_e((string) $rpos_field); ?>"><?php echo rpos_t($rpos_key); ?></label></li>
        <?php endforeach; ?>
    </ul>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos-station-form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos-station-form-wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <fieldset>
            <?php echo $rpos_row('name', 'rpos_kitchen_field_name', Form::input('name', $rpos_name, ['id' => 'rpos-station-name', 'maxlength' => '30', 'required' => true, 'class' => 'tw-input tw-input-sm']), 'rpos_kitchen_field_name_help'); ?>
            <?php echo $rpos_row('copies', 'rpos_kitchen_field_copies', Form::input('copies', $rpos_copies, ['id' => 'rpos-station-copies', 'type' => 'number', 'min' => '1', 'max' => '5', 'step' => '1', 'inputmode' => 'numeric', 'required' => true, 'class' => 'tw-input tw-input-sm']), 'rpos_kitchen_field_copies_help'); ?>
        </fieldset>
    </form>
</div>
