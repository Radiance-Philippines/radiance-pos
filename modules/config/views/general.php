<?php
/*
 * Settings > Pangkalahatan. Application status and its notice are shown to
 * person 1 only, and only person 1's save writes them (register C-034 / C-052). The bootstrap-toggle (% / ₱), the
 * bootstrap-select of file types and the Backup button are drawn natively.
 */
use RposConfig\Form;
use RposConfig\Options;

$rpos_discount = static function (string $name, string $label, string $value, bool $fixed) use ($v): string {
    $symbol = $v('currency_symbol', '₱');
    $toggle = '<span class="tw-input-group-btn">'
        . '<input type="hidden" name="' . $name . '_type" value="" data-rpos-off-for="' . $name . '_type">'
        . '<label class="toggle btn rpos-toggle' . ($fixed ? '' : ' off') . '" title="' . rpos_e($symbol) . ' / %">'
        . '<input type="checkbox" name="' . $name . '_type" id="' . $name . '_type" value="1"' . ($fixed ? ' checked' : '') . ' data-rpos-discount-toggle>'
        . '<span class="rpos-toggle-on"><b>' . rpos_e($symbol) . '</b></span><span class="rpos-toggle-off"><b>%</b></span>'
        . '</label></span>';

    return Form::row(
        Form::label($label, $name, true),
        Form::col('tw-col-2', '<div class="input-group tw-input-group">' . Form::input($name, $value, ['type' => 'number', 'min' => '0', 'max' => '100', 'step' => 'any', 'class' => 'tw-input tw-input-sm required']) . $toggle . '</div>')
    );
};
$rpos_restriction = static function (string $name, string $icon, string $tip, int $min, int $max) use ($v): string {
    return '<div class="tw-col-sm-2"><div class="input-group tw-input-group">'
        . '<span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-' . $icon . '"></span></span>'
        . Form::input($name, $v($name), ['type' => 'number', 'min' => (string) $min, 'max' => (string) $max, 'class' => 'tw-input tw-input-sm required', 'data-toggle' => 'tooltip', 'data-placement' => 'top', 'title' => \Radiance\Lang::line($tip), 'aria-label' => \Radiance\Lang::line($tip)])
        . '</div></div>';
};
$rpos_allowed = explode('|', $v('image_allowed_types'));
$rpos_suggestion = static function (string $name, string $label, bool $with_none) use ($v): string {
    return '<div class="tw-col-sm-3"><div class="input-group tw-input-group">'
        . '<span class="tw-input-group-addon tw-input-group-addon-sm">' . rpos_t($label) . '</span>'
        . Form::select($name, Options::suggestion_columns($with_none), $v($name), ['aria-label' => \Radiance\Lang::line($label)])
        . '</div></div>';
};

echo Form::open('save_general', 'general_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('general'); ?>

            <?php if (!empty($super)) : /* person 1 = the super user, Radiance support (core/Support, C-034) */ ?>
                <div class="<?php echo Form::ROW; ?>">
                    <?php echo Form::label('config_application_status', 'application_status'); ?>
                    <div class="tw-col-1">
                        <?php echo Form::checkbox('application_status', $v('application_status', '1') === '1' || strtolower($v('application_status')) === 'true', ['data-toggle' => 'switch']); ?>
                        &nbsp;
                        <?php echo Form::tip('config_application_status_tooltip'); ?>
                    </div>
                </div>

                <div class="<?php echo Form::ROW; ?>">
                    <?php echo Form::label('config_application_notice', 'application_notice'); ?>
                    <div class="tw-col-sm-10">
                        <?php echo Form::textarea('application_notice', html_entity_decode($v('application_notice'), ENT_QUOTES, 'UTF-8'), ['class' => 'tw-input', 'rows' => '5']); ?>
                        &nbsp;
                        <?php echo Form::tip('config_application_notice_tooltip'); ?>
                    </div>
                </div>

                <?php /* item attributes (#155): hidden unless turned on here, by Radiance support only */ ?>
                <?php echo Form::checkbox_row('rpos_config_attributes_shown', \Radiance\ItemAttributes::KEY, $v(\Radiance\ItemAttributes::KEY) === '1', 'rpos_config_attributes_shown_tip'); ?>
            <?php endif; ?>

            <?php echo Form::select_row('config_login_form', 'login_form', Options::translated(Options::LOGIN_FORMS), $v('login_form')); ?>

            <?php echo $rpos_discount('default_sales_discount', 'config_default_sales_discount', $v('default_sales_discount'), $v('default_sales_discount_type') === '1'); ?>
            <?php echo $rpos_discount('default_receivings_discount', 'config_default_receivings_discount', $v('default_receivings_discount'), $v('default_receivings_discount_type') === '1'); ?>

            <?php echo Form::checkbox_row('config_enforce_privacy', 'enforce_privacy', $v('enforce_privacy') === '1', 'config_enforce_privacy_tooltip'); ?>
            <?php echo Form::checkbox_row('config_receiving_calculate_average_price', 'receiving_calculate_average_price', $v('receiving_calculate_average_price') === '1'); ?>
            <?php echo Form::checkbox_row('rpos_config_live', 'rpos_live', $v('rpos_live') !== '0', 'rpos_config_live_tooltip'); ?>
            <?php // a field of a feature the admin has off for the shop (#326, core/Features::FIELDS) is not shown, nor saved ?>
            <?php if (\Radiance\Features::on('chat')) : ?>
            <?php require_once dirname(__DIR__, 2) . '/chat/lib/Chat_store.php'; ?>
            <?php echo Form::text_row('rpos_config_chat_retention', 'rpos_chat_retention_months', $v('rpos_chat_retention_months') !== '' ? $v('rpos_chat_retention_months') : (string) Chat_store::RETENTION_MONTHS, 'tw-col-2', true, ['type' => 'number', 'min' => '1', 'max' => '24']); ?>
            <?php endif; ?>
            <?php if (\Radiance\Features::on('notices')) : ?>
            <?php // Update notices (stock, SRP, receiving) kept for this many months, removed nightly; the other categories stay (#107) ?>
            <?php require_once dirname(__DIR__, 2) . '/notices/lib/Notice_store.php'; ?>
            <?php echo Form::text_row('rpos_config_notice_update_months', Notice_store::UPDATE_RETENTION_SETTING, (string) Notice_store::update_retention_months($v(Notice_store::UPDATE_RETENTION_SETTING)), 'tw-col-2', true, ['type' => 'number', 'min' => '1', 'max' => '24', 'step' => '1'], null, null, 'rpos_config_notice_update_months_help'); ?>
            <?php endif; ?>
            <?php if (\Radiance\Features::on('supplier_orders')) : ?>
            <?php // orders to suppliers, Start from Low stock (#78): Radiance Store's lead time default (7), store-loco's cover (14) ?>
            <?php require_once dirname(__DIR__, 2) . '/orders/lib/Order_rules.php'; ?>
            <?php echo Form::text_row('rpos_config_order_lead_days', 'rpos_order_lead_days', (string) Order_rules::days($v('rpos_order_lead_days'), Order_rules::LEAD_DAYS), 'tw-col-2', true, ['type' => 'number', 'min' => '0', 'max' => '365', 'step' => '1']); ?>
            <?php echo Form::text_row('rpos_config_order_cover_days', 'rpos_order_cover_days', (string) Order_rules::days($v('rpos_order_cover_days'), Order_rules::COVER_DAYS), 'tw-col-2', true, ['type' => 'number', 'min' => '0', 'max' => '365', 'step' => '1']); ?>
            <?php endif; ?>

            <?php echo Form::text_row('config_lines_per_page', 'lines_per_page', $v('lines_per_page'), 'tw-col-2', true, ['type' => 'number', 'min' => '10', 'max' => '1000']); ?>

            <div class="<?php echo Form::ROW; ?>">
                <?php echo Form::label('config_image_restrictions', 'image_max_width'); ?>
                <div class="tw-col-sm-10">
                    <div class="<?php echo Form::ROW; ?> tw-row">
                        <?php echo $rpos_restriction('image_max_width', 'resize-horizontal', 'config_image_max_width_tooltip', 128, 3840); ?>
                        <?php echo $rpos_restriction('image_max_height', 'resize-vertical', 'config_image_max_height_tooltip', 128, 3840); ?>
                        <?php echo $rpos_restriction('image_max_size', 'hdd', 'config_image_max_size_tooltip', 128, 2048); ?>
                        <div class="tw-col-sm-4">
                            <div class="input-group tw-input-group">
                                <span class="tw-input-group-addon tw-input-group-addon-sm"><?php echo rpos_t('config_image_allowed_file_types'); ?></span>
                                <input type="hidden" name="image_allowed_types_shown" value="1">
                                <?php
                                // a selectpicker (multiple, data-selected-text-format "count > 1", data-width 100%): one
                                // column of ticks; closed it names the one type chosen, or says "3 items selected"
                                $rpos_chosen = array_values(array_intersect(Options::IMAGE_TYPES, $rpos_allowed));
                                $rpos_count = \Radiance\Lang::line('rpos_config_items_selected');
                                $rpos_text = count($rpos_chosen) === 0 ? \Radiance\Lang::line('common_none_selected_text') : (count($rpos_chosen) === 1 ? $rpos_chosen[0] : str_replace('{0}', (string) count($rpos_chosen), $rpos_count));
                                ?>
                                <div class="dropdown bootstrap-select show-tick input-group-btn show-menu-arrow bs3 rpos-multiselect" style="width: 100%;" data-rpos-multiselect data-none="<?php echo rpos_t('common_none_selected_text'); ?>" data-count="<?php echo rpos_e($rpos_count); ?>">
                                    <button type="button" class="btn dropdown-toggle btn-default btn-sm<?php echo $rpos_chosen === [] ? ' bs-placeholder' : ''; ?>" data-toggle="dropdown" aria-haspopup="listbox" aria-expanded="false" data-id="image_allowed_types" title="<?php echo rpos_e($rpos_text); ?>"><div class="filter-option"><div class="filter-option-inner"><div class="filter-option-inner-inner"><?php echo rpos_e($rpos_text); ?></div></div> </div><span class="bs-caret"><span class="caret"></span></span></button>
                                    <div class="dropdown-menu open"><ul class="dropdown-menu inner" role="listbox" aria-multiselectable="true" id="image_allowed_types" aria-label="<?php echo rpos_t('config_image_allowed_file_types'); ?>">
                                        <?php foreach (Options::IMAGE_TYPES as $rpos_type) : ?>
                                        <?php $rpos_on = in_array($rpos_type, $rpos_allowed, true); ?>
                                        <li class="<?php echo $rpos_on ? 'selected' : ''; ?>"><label class="rpos-option"><input type="checkbox" name="image_allowed_types[]" value="<?php echo rpos_e($rpos_type); ?>"<?php echo $rpos_on ? ' checked' : ''; ?>><span class="glyphicon glyphicon-ok check-mark" aria-hidden="true"></span><span class="text"><?php echo rpos_e($rpos_type); ?></span></label></li>
                                        <?php endforeach; ?>
                                    </ul></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php echo Form::checkbox_row('config_gcaptcha_enable', 'gcaptcha_enable', $v('gcaptcha_enable') === '1', 'config_gcaptcha_tooltip', 'tw-col-1', 'info-sign', 'https://www.google.com/recaptcha/admin'); ?>
            <?php $rpos_captcha = $v('gcaptcha_enable') === '1'; ?>
            <?php echo Form::row(Form::label('config_gcaptcha_site_key', 'gcaptcha_site_key', $rpos_captcha, 'tw-col-2', ['id' => 'config_gcaptcha_site_key']), Form::col('tw-col-4', Form::input('gcaptcha_site_key', $v('gcaptcha_site_key'), ['class' => 'tw-input tw-input-sm' . ($rpos_captcha ? ' required' : '')]))); ?>
            <?php echo Form::row(Form::label('config_gcaptcha_secret_key', 'gcaptcha_secret_key', $rpos_captcha, 'tw-col-2', ['id' => 'config_gcaptcha_secret_key']), Form::col('tw-col-4', Form::input('gcaptcha_secret_key', $v('gcaptcha_secret_key'), ['class' => 'tw-input tw-input-sm' . ($rpos_captcha ? ' required' : '')]))); ?>

            <div class="<?php echo Form::ROW; ?>">
                <?php echo Form::label('config_suggestions_layout', 'suggestions_first_column'); ?>
                <div class="tw-col-sm-10">
                    <div class="<?php echo Form::ROW; ?> tw-row">
                        <?php echo $rpos_suggestion('suggestions_first_column', 'config_suggestions_first_column', false); ?>
                        <?php echo $rpos_suggestion('suggestions_second_column', 'config_suggestions_second_column', true); ?>
                        <?php echo $rpos_suggestion('suggestions_third_column', 'config_suggestions_third_column', true); ?>
                    </div>
                </div>
            </div>

            <?php if (\Radiance\Features::on('giftcards')) : ?>
            <div class="<?php echo Form::ROW; ?>">
                <?php echo Form::label('config_giftcard_number', 'giftcard_number'); ?>
                <div class="tw-col-8">
                    <?php echo Form::radio('giftcard_number', 'series', $v('giftcard_number') === 'series', 'config_giftcard_series'); ?>
                    <?php echo Form::radio('giftcard_number', 'random', $v('giftcard_number') === 'random', 'config_giftcard_random'); ?>
                </div>
            </div>
            <?php endif; ?>

            <?php echo Form::checkbox_row('config_derive_sale_quantity', 'derive_sale_quantity', $v('derive_sale_quantity') === '1', 'config_derive_sale_quantity_tooltip'); ?>
            <?php echo Form::checkbox_row('config_show_office_group', 'show_office_group', $office_group); ?>
            <?php echo Form::checkbox_row('config_multi_pack_enabled', 'multi_pack_enabled', $v('multi_pack_enabled') === '1'); ?>
            <?php echo Form::checkbox_row('config_include_hsn', 'include_hsn', $v('include_hsn') === '1'); ?>
            <?php echo Form::checkbox_row('config_category_dropdown', 'category_dropdown', $v('category_dropdown') === '1'); ?>

            <div class="<?php echo Form::ROW; ?>">
                <?php echo Form::label('config_backup_database', 'backup_db'); ?>
                <div class="tw-col-2">
                    <a id="backup_db" class="tw-btn tw-btn-sm" href="<?php echo rpos_e(rpos_url('config/backup_db')); ?>" download><?php echo rpos_icon('download-alt'); ?><?php echo rpos_t('config_backup_button'); ?></a>
                </div>
            </div>

            <?php
            // the Sales register's view (#188, core/RegisterView): List or Tiles for everyone who has not picked their own
            // in their Profile; a segmented pair of radios, saved with the tab
            $rpos_view = \Radiance\RegisterView::shop_default($v(\Radiance\RegisterView::SHOP_KEY));
            ?>
            <div class="rpos-config-cash rpos-config-register" id="rpos-config-register">
                <h4 class="rpos-config-cash-title"><?php echo rpos_t('rpos_config_register_heading'); ?></h4>
                <p class="rpos-config-cash-help"><?php echo rpos_t('rpos_config_register_help'); ?></p>
                <div class="<?php echo Form::ROW; ?>">
                    <?php echo Form::label('rpos_config_register_view', 'rpos_register_view_list', false, 'tw-col-2', ['id' => 'rpos_register_view_label']); ?>
                    <div class="tw-col-8">
                        <div class="rpos-seg" role="radiogroup" aria-labelledby="rpos_register_view_label" aria-describedby="rpos_register_view_help">
                            <?php foreach ([\Radiance\RegisterView::LIST => ['list', 'rpos_config_register_list'], \Radiance\RegisterView::TILES => ['layout-grid', 'rpos_config_register_tiles']] as $rpos_value => [$rpos_icon_name, $rpos_label]) : ?>
                                <label class="rpos-seg-option">
                                    <input type="radio" name="<?php echo \Radiance\RegisterView::SHOP_KEY; ?>" id="rpos_register_view_<?php echo $rpos_value; ?>" value="<?php echo $rpos_value; ?>"<?php echo $rpos_view === $rpos_value ? ' checked' : ''; ?>>
                                    <span class="rpos-seg-face"><?php echo rpos_icon($rpos_icon_name); ?><?php echo rpos_t($rpos_label); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="rpos-config-cash-note" id="rpos_register_view_help"><?php echo rpos_t('rpos_config_register_view_help'); ?></p>
                    </div>
                </div>
            </div>

            <?php // the opening cash before selling (#94): the same block as the new-shop setup wizard's (Cashup_settings) ?>
            <?php require_once dirname(__DIR__, 2) . '/cashups/lib/Cashup_settings.php'; ?>
            <?php echo Cashup_settings::render(['required' => $v(Cashup_settings::REQUIRED), 'default' => $v(Cashup_settings::DEFAULT)]); ?>

            <?php echo Form::submit('submit_general'); ?>
        </fieldset>
    </div>
</form>
