<?php
/* Settings > Mesa (RadOSPOS views/configs/table_config.php + partial/dinner_tables.php): edited only while tables are on */
use RposConfig\Form;

$enabled = $v('dinner_table_enable') === '1';
echo Form::open('save_tables', 'table_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('table'); ?>

            <?php echo Form::checkbox_row('config_dinner_table_enable', 'dinner_table_enable', $enabled); ?>

            <?php $oob = false; require __DIR__ . '/table_rows.php'; ?>

            <?php echo Form::submit('submit_table'); ?>
        </fieldset>
    </div>
</form>
