<?php
/*
 * The company logo picker (jasny-bootstrap's fileinput in RadOSPOS info_config.php, same classes): the stored logo or an
 * empty frame, Select / Change Image, and Remove Image. Remove Image clears a file just chosen; with a saved logo it
 * removes it from the shop (config/remove_logo; upstream OSPOS's remove_logo, which RadOSPOS had lost: register C-058).
 * Redrawn by a save ($oob) after a new logo is stored or removed. $logo_help: the id of the line explaining it (#91).
 */
$rpos_has_logo = ($logo ?? '') !== '';
?>
<div id="company_logo_block" class="fileinput <?php echo $rpos_has_logo ? 'fileinput-exists' : 'fileinput-new'; ?>" data-provides="fileinput" data-rpos-logo="<?php echo $rpos_has_logo ? 'saved' : ''; ?>"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <div class="fileinput-new thumbnail" style="width: 200px; height: 200px;"></div>
    <div class="fileinput-preview fileinput-exists thumbnail" style="max-width: 200px; max-height: 200px;">
        <img alt="<?php echo rpos_t('config_company_logo'); ?>" src="<?php echo $rpos_has_logo ? rpos_e(rpos_url('config/logo') . '?v=' . rawurlencode($logo)) : ''; ?>" style="max-height: 100%; max-width: 100%;">
    </div>
    <div class="rpos-fileinput-buttons">
        <span class="tw-btn tw-btn-sm btn-file">
            <span class="fileinput-new"><?php echo rpos_icon('image'); ?><?php echo rpos_t('config_company_select_image'); ?></span>
            <span class="fileinput-exists"><?php echo rpos_icon('image'); ?><?php echo rpos_t('config_company_change_image'); ?></span>
            <input type="file" name="company_logo" id="company_logo" accept="image/gif,image/jpeg,image/png" aria-label="<?php echo rpos_t('config_company_logo'); ?>"<?php echo !empty($logo_help) ? ' aria-describedby="' . rpos_e($logo_help) . '"' : ''; ?>>
        </span>
        <button type="button" class="tw-btn tw-btn-sm fileinput-exists" data-dismiss="fileinput" hx-post="<?php echo rpos_e(rpos_url('config/remove_logo')); ?>" hx-params="none" hx-swap="none" hx-disabled-elt="this"><?php echo rpos_icon('image-off'); ?><?php echo rpos_t('config_company_remove_image'); ?></button>
    </div>
</div>
