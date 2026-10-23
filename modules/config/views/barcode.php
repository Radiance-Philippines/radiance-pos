<?php
/*
 * Settings > Barcode (RadOSPOS views/configs/barcode_config.php). The barcode formats (bootstrap-tagsinput there) are a
 * list of tags: type one and press Enter, × removes it.
 */
use RposConfig\Form;
use RposConfig\Options;

$rpos_formats = json_decode($v('barcode_formats', 'null'), true);
$rpos_formats = is_array($rpos_formats) ? array_values(array_filter($rpos_formats, 'is_string')) : [];
$rpos_layout = static function (string $name, string $label, bool $with_item_code) use ($v): string {
    return '<label class="tw-form-label tw-col-sm-1" for="' . $name . '">' . rpos_t($label) . ' </label>'
        . '<div class="tw-col-sm-2">' . Form::select($name, Options::barcode_rows($with_item_code), $v($name)) . '</div>';
};

echo Form::open('save_barcode', 'barcode_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('barcode'); ?>

            <?php echo Form::select_row('config_barcode_type', 'barcode_type', Options::BARCODES, $v('barcode_type')); ?>
            <?php echo Form::text_row('config_barcode_width', 'barcode_width', $v('barcode_width'), 'tw-col-2', true, ['type' => 'number', 'step' => '5', 'min' => '60', 'max' => '350']); ?>
            <?php echo Form::text_row('config_barcode_height', 'barcode_height', $v('barcode_height'), 'tw-col-2', true, ['type' => 'number', 'min' => '10', 'max' => '120']); ?>

            <?php echo Form::row(
                Form::label('config_barcode_font', 'barcode_font', true),
                Form::col('tw-col-sm-2', Form::select('barcode_font', $fonts, $v('barcode_font'), ['class' => 'tw-input tw-input-sm required'])),
                Form::col('tw-col-sm-2', Form::input('barcode_font_size', $v('barcode_font_size'), ['type' => 'number', 'min' => '1', 'max' => '30', 'class' => 'tw-input tw-input-sm required', 'aria-label' => \Radiance\Lang::line('config_barcode_font') . ' (px)']))
            ); ?>

            <?php echo Form::checkbox_row('config_allow_duplicate_barcodes', 'allow_duplicate_barcodes', $v('allow_duplicate_barcodes') === '1', 'config_barcode_tooltip', 'tw-col-1', 'warning-sign'); ?>

            <div class="<?php echo Form::ROW; ?>">
                <?php echo Form::label('config_barcode_content', 'barcode_content'); ?>
                <div class="tw-col-8">
                    <?php echo Form::radio('barcode_content', 'id', $v('barcode_content') === 'id', 'config_barcode_id'); ?>
                    <?php echo Form::radio('barcode_content', 'number', $v('barcode_content') === 'number', 'config_barcode_number'); ?>
                    &nbsp;
                    &nbsp;
                    <label class="tw-checkbox-inline">
                        <?php echo Form::checkbox('barcode_generate_if_empty', $v('barcode_generate_if_empty') === '1'); ?>
                        <?php echo rpos_t('config_barcode_generate_if_empty'); ?>
                    </label>
                </div>
            </div>

            <?php /* a caption row, as bootstrap-tagsinput's box is on OSPOS (not a floating-label field) */ ?>
            <div class="<?php echo Form::ROW; ?> rf-caption">
                <?php echo Form::label('config_barcode_formats', 'barcode_formats_input', false, 'tw-col-2 rf-caption-label'); ?>
                <div class="tw-col-4">
                    <input type="hidden" name="barcode_formats_shown" value="1">
                    <div class="bootstrap-tagsinput rpos-tags" data-rpos-tags="barcode_formats[]">
                        <?php foreach ($rpos_formats as $rpos_format) : ?>
                            <span class="tag label label-info"><?php echo rpos_e($rpos_format); ?><input type="hidden" name="barcode_formats[]" value="<?php echo rpos_e($rpos_format); ?>"><span data-role="remove" role="button" tabindex="0" aria-label="×"></span></span>
                        <?php endforeach; ?>
                        <input type="text" id="barcode_formats_input" size="12" autocomplete="off" aria-label="<?php echo rpos_t('config_barcode_formats'); ?>">
                    </div>
                </div>
            </div>

            <div class="<?php echo Form::ROW; ?>">
                <?php echo Form::label('config_barcode_layout', 'barcode_first_row'); ?>
                <div class="tw-col-sm-10">
                    <div class="<?php echo Form::ROW; ?> tw-row">
                        <?php echo $rpos_layout('barcode_first_row', 'config_barcode_first_row', false); ?>
                        <?php echo $rpos_layout('barcode_second_row', 'config_barcode_second_row', true); ?>
                        <?php echo $rpos_layout('barcode_third_row', 'config_barcode_third_row', true); ?>
                    </div>
                </div>
            </div>

            <?php echo Form::text_row('config_barcode_number_in_row', 'barcode_num_in_row', $v('barcode_num_in_row'), 'tw-col-2', true, ['inputmode' => 'numeric']); ?>
            <?php echo Form::text_row('config_barcode_page_width', 'barcode_page_width', $v('barcode_page_width'), 'tw-col-sm-2', true, ['inputmode' => 'decimal'], null, '%'); ?>
            <?php echo Form::text_row('config_barcode_page_cellspacing', 'barcode_page_cellspacing', $v('barcode_page_cellspacing'), 'tw-col-sm-2', true, ['inputmode' => 'numeric'], null, 'px'); ?>

            <?php echo Form::submit('submit_barcode'); ?>
        </fieldset>
    </div>
</form>
