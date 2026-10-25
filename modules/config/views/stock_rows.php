<?php
/*
 * The stock location rows (RadOSPOS partial/stock_locations.php); redrawn after a save ($oob). With no location at all
 * an empty new row is shown, so + is always there.
 * A saved location is not removed with − any more but archived (#123; owner, 2026-10-26: "branch archive only not
 * deleted. contact radiance support to return."): its Archive button opens the confirm (stock_archived.php), for the
 * one who may change the locations ($can_archive: person 1, register C-033) while another location stays. A row added
 * here keeps its −.
 */
use RposConfig\Form;

$rpos_rows = 'stock_location';
$rpos_list = $locations === [] ? [null => ''] : $locations;
$rpos_i = 0;
$rpos_archive = !empty($can_archive) && count($locations) > 1;
?>
<div id="stock_locations" data-rpos-rows="stock_location" data-rpos-label="<?php echo rpos_t('config_stock_location'); ?>" data-rpos-min="1"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <?php foreach ($rpos_list as $rpos_id => $rpos_name) : ?>
        <?php
        $rpos_i++;
        $rpos_saved = !($rpos_id === '' || $rpos_id === null);
        $rpos_field = $rpos_saved ? 'stock_location_' . (int) $rpos_id : 'stock_location_new_0';
        $rpos_post = $rpos_saved ? 'stock_location[' . (int) $rpos_id . ']' : 'stock_location_new[]';
        ?>
        <div class="<?php echo Form::ROW; ?>" data-rpos-row<?php echo $rpos_saved ? ' data-rpos-saved' : ''; ?>>
            <label for="<?php echo $rpos_field; ?>" class="required tw-form-label tw-col-2"><?php echo rpos_t('config_stock_location') . ' ' . $rpos_i; ?></label>
            <div class="tw-col-2">
                <?php echo Form::input($rpos_post, (string) $rpos_name, ['id' => $rpos_field, 'class' => 'stock_location valid_chars tw-input tw-input-sm required']); ?>
            </div>
            <?php require __DIR__ . '/row_buttons.php'; ?>
            <?php if ($rpos_saved && $rpos_archive) : ?>
                <button type="button" class="tw-btn tw-btn-default tw-btn-xs rpos-stock-archive" data-rpos-archive-open="rpos-archive-<?php echo (int) $rpos_id; ?>"
                        title="<?php echo rpos_e(\Radiance\Lang::line('rpos_config_stock_archive_title', (string) $rpos_name)); ?>"><span class="glyphicon glyphicon-lock" aria-hidden="true"></span> <?php echo rpos_t('rpos_config_stock_archive'); ?></button>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
