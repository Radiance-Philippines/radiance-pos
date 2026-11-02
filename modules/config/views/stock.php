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
<?php if (!empty($clock_on)) : /* the branches' time clock spots, while the shop's time clock is on (#210, the Time clock tab) */ ?>
<?php $oob = false; require __DIR__ . '/stock_spots.php'; ?>
<?php endif; ?>
