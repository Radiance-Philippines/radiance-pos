<?php
/*
 * Settings > Setup & Conf > License (RadOSPOS views/configs/license_config.php): each licence in a read-only text box,
 * its title as the box's label (floated by rpos-float.js, as RadOSPOS's radiance-float.js does). Nothing to save.
 *
 * $licenses  RposConfig\Licenses::all()
 */
use RposConfig\Form;
?>
<br>
<div id="license_config_form">
    <div id="config_wrapper">
        <fieldset>
            <?php foreach ($licenses as $rpos_i => $rpos_license) : ?>
            <div class="<?php echo Form::ROW; ?>">
                <label for="license_<?php echo (int) $rpos_i; ?>" class="tw-form-label tw-col-3"><?php echo rpos_e($rpos_license['title']); ?></label>
                <div class="tw-col-6">
                    <textarea name="license" cols="40" rows="10" id="license_<?php echo (int) $rpos_i; ?>" class="tw-input" readonly><?php echo rpos_e($rpos_license['text']); ?></textarea>
                </div>
            </div>
            <?php endforeach; ?>
        </fieldset>
    </div>
</div>
