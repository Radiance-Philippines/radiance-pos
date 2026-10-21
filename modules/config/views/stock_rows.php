<?php
/*
 * The stock location rows (RadOSPOS partial/stock_locations.php); redrawn after a save ($oob). With no location at all
 * an empty new row is shown, so + is always there.
 */
use RposConfig\Form;

$rpos_rows = 'stock_location';
$rpos_list = $locations === [] ? [null => ''] : $locations;
$rpos_i = 0;
?>
<div id="stock_locations" data-rpos-rows="stock_location" data-rpos-label="<?php echo rpos_t('config_stock_location'); ?>" data-rpos-min="1"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <?php foreach ($rpos_list as $rpos_id => $rpos_name) : ?>
        <?php
        $rpos_i++;
        $rpos_field = $rpos_id === '' || $rpos_id === null ? 'stock_location_new_0' : 'stock_location_' . (int) $rpos_id;
        $rpos_post = $rpos_id === '' || $rpos_id === null ? 'stock_location_new[]' : 'stock_location[' . (int) $rpos_id . ']';
        ?>
        <div class="<?php echo Form::ROW; ?>" data-rpos-row>
            <label for="<?php echo $rpos_field; ?>" class="required tw-form-label tw-col-2"><?php echo rpos_t('config_stock_location') . ' ' . $rpos_i; ?></label>
            <div class="tw-col-2">
                <?php echo Form::input($rpos_post, (string) $rpos_name, ['id' => $rpos_field, 'class' => 'stock_location valid_chars tw-input tw-input-sm required']); ?>
            </div>
            <?php require __DIR__ . '/row_buttons.php'; ?>
        </div>
    <?php endforeach; ?>
</div>
