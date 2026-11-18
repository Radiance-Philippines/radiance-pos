<?php
/*
 * A table's form (#392, T2), in the slide-over: name (30 characters), area, seats, shape. Short, so one step. The server
 * answers a problem with this form again (the fields marked, the words in #error_message_box), and success with a toast, the
 * list lit up and the dialog closed (Config::save_mesa_table).
 * @var array<string, mixed>|null $table the stored one, null for a new table
 * @var array<string, string> $values
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var list<array{area_id: int, name: string, sort: int, deleted: int, tables: int}> $areas
 */
use RposConfig\Form;
use RposConfig\Mesa;

$rpos_id = $table !== null ? (int) $table['dinner_table_id'] : 0;
$rpos_action = rpos_url('config/save_mesa_table/' . $rpos_id);
$rpos_row = static function (string $field, string $label, string $control, bool $required = true, string $help = '') use ($errors): string {
    return '<div class="' . Form::ROW . (isset($errors[$field]) ? ' has-error' : '') . '">'
        . '<label for="mesa-' . $field . '" class="tw-form-label tw-col-3' . ($required ? ' required' : '') . '">' . rpos_t($label) . '</label>'
        . '<div class="tw-col-8">' . $control . ($help !== '' ? '<p class="rpos-mesa-help">' . rpos_t($help) . '</p>' : '') . '</div></div>';
};
$rpos_areas = [];
foreach ($areas as $rpos_a) {
    $rpos_areas[(string) $rpos_a['area_id']] = $rpos_a['name'];
}
$rpos_shapes = [];
foreach (Mesa::SHAPES as $rpos_s) {
    $rpos_shapes[$rpos_s] = \Radiance\Lang::line('rpos_mesa_shape_' . $rpos_s);
}
?>
<div id="rpos-mesa-form-wrap" class="rpos-office-form rpos-mesa-form" data-rpos-dialog-default="submit">
    <div id="required_fields_message"><?php echo rpos_t('common_fields_required_message'); ?></div>
    <ul id="error_message_box" class="error_message_box"<?php echo $errors !== [] ? ' role="alert"' : ' hidden'; ?>>
        <?php foreach ($errors as $rpos_field => [$rpos_key, $rpos_args]) : ?>
            <li><label class="has-error"<?php echo $rpos_field !== '_' ? ' for="mesa-' . rpos_e((string) $rpos_field) . '"' : ''; ?>><?php echo rpos_t($rpos_key, ...$rpos_args); ?></label></li>
        <?php endforeach; ?>
    </ul>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos-mesa-form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos-mesa-form-wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
        <fieldset>
            <?php echo $rpos_row('name', 'rpos_mesa_col_name', Form::input('name', (string) ($values['name'] ?? ''), ['id' => 'mesa-name', 'maxlength' => (string) Mesa::NAME_MAX, 'required' => true, 'autocomplete' => 'off']), true, 'rpos_mesa_name_help'); ?>
            <?php echo $rpos_row('area_id', 'rpos_mesa_col_area', Form::select('area_id', $rpos_areas, (string) ($values['area_id'] ?? ''), ['id' => 'mesa-area_id'])); ?>
            <?php echo $rpos_row('seats', 'rpos_mesa_col_seats', Form::input('seats', (string) ($values['seats'] ?? ''), ['id' => 'mesa-seats', 'type' => 'number', 'min' => '1', 'max' => (string) Mesa::SEATS_MAX, 'step' => '1', 'inputmode' => 'numeric', 'required' => true])); ?>
            <?php echo $rpos_row('shape', 'rpos_mesa_col_shape', Form::select('shape', $rpos_shapes, (string) ($values['shape'] ?? 'square'), ['id' => 'mesa-shape'])); ?>
        </fieldset>
    </form>
</div>
