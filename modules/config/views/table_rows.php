<?php
/* The table rows: dinner_table[<id>], an added one dinner_table_new[]; at most 30 characters (the column's varchar(30)) */
use RposConfig\Form;

$rpos_rows = 'dinner_table';
$rpos_list = $tables === [] ? ['' => ''] : $tables;
$rpos_i = 0;
?>
<div id="dinner_tables" data-rpos-rows="dinner_table" data-rpos-label="<?php echo rpos_t('config_dinner_table'); ?>" data-rpos-min="1" data-rpos-enabled-by="dinner_table_enable"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <?php foreach ($rpos_list as $rpos_id => $rpos_name) : ?>
        <?php
        $rpos_i++;
        $rpos_new = $rpos_id === '';
        $rpos_field = $rpos_new ? 'dinner_table_new_0' : 'dinner_table_' . (int) $rpos_id;
        ?>
        <div class="<?php echo Form::ROW; ?>" data-rpos-row>
            <label for="<?php echo $rpos_field; ?>" class="required tw-form-label tw-col-2"><?php echo rpos_t('config_dinner_table') . ' ' . $rpos_i; ?></label>
            <div class="tw-col-2">
                <?php echo Form::input($rpos_new ? 'dinner_table_new[]' : 'dinner_table[' . (int) $rpos_id . ']', (string) $rpos_name, ['id' => $rpos_field, 'class' => 'dinner_table valid_chars tw-input tw-input-sm required', 'maxlength' => '30', 'disabled' => !$enabled]); ?>
            </div>
            <?php require __DIR__ . '/row_buttons.php'; ?>
        </div>
    <?php endforeach; ?>
</div>
