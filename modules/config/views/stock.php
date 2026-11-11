<?php
/*
 * Settings > Lokasyon: one row per location,
 * + adds a row after it, − removes a row added here (− is hidden while only one is left). Only person 1 may save
 * (register C-033). A saved location is archived, never deleted (#123: stock_rows.php, stock_archived.php).
 */
use RposConfig\Form;

echo Form::open('save_locations', 'location_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('stock'); ?>

            <?php $oob = false; require __DIR__ . '/stock_rows.php'; ?>

            <?php echo Form::submit('submit_stock'); ?>
        </fieldset>
    </div>
</form>
<?php require __DIR__ . '/stock_archived.php'; ?>
<?php if (!empty($clock_on)) : /* the branches' time clock spots moved to the Time clock tab (#328; owner, 2026-11-12: "Move them to Time clock"): the way there, while it is on */ ?>
<p class="rpos-clock-spots-moved" data-rpos-clock-spots-moved>
    <span><?php echo rpos_icon('map-pin'); ?><?php echo rpos_t('rpos_config_spot_moved'); ?></span>
    <a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e(rpos_url('config/tab/clock') . '#rpos-clock-spots'); ?>"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_config_spot_moved_button'); ?></a>
</p>
<?php endif; ?>
