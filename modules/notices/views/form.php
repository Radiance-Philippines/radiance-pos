<?php
/*
 * The notice form: Author (who saves it, read only), Title, Category, Employee/s
 * (EMPLOYEE only: a multiple picker, bootstrap-select's look; drawn only for a notice already sent as EMPLOYEE,
 * which is no longer offered for a new one, #107: a line under Category points to the chat instead), Location
 * (MEMO, UPDATE, WARNING: "All" or one of the author's locations; SYSTEM: "All", fixed), Message. The same markup and
 * classes; rpos-float.js floats the labels; rpos-home.js shows the rows the category needs, as the form's script did.
 * Posted with HTMX into the dialog; a problem comes back as this form again, a success closes it and refreshes the list.
 * $notice_id (null: new), $categories (Notice_store::offered), $author, $values (category, title, message,
 * stock_location), $picked (person ids), $employees id => name, $locations id => name, $errors field => [key, args]
 */
$rpos_action = rpos_url('notices/save' . ($notice_id !== null ? '/' . $notice_id : ''));
$rpos_row = static fn (string $field): string => 'form-group tw-form-group form-group-sm tw-form-group-sm' . (isset($errors[$field]) ? ' has-error' : '');
$rpos_category = $values['category'];
$rpos_categories = ['' => \Radiance\Lang::line('common_none_selected_text')];
foreach ($categories as $rpos_code) {
    $rpos_categories[$rpos_code] = \Radiance\Lang::line('radiance_notice_category_' . strtolower($rpos_code));
}
$rpos_locations = ['' => \Radiance\Lang::line('common_none_selected_text'), (string) Notice_store::ALL => \Radiance\Lang::line('rpos_home_notice_all')];
foreach ($locations as $rpos_id => $rpos_name) {
    $rpos_locations[(string) $rpos_id] = $rpos_name;
}
$rpos_location = $rpos_category === 'SYSTEM' ? (string) Notice_store::ALL : ($rpos_category === 'EMPLOYEE' || $rpos_category === '' ? '' : $values['stock_location']);
// the employee picker: the shared "[Select]" multi-select (modules/table), its live search and Select All kept
// the picker fills the input group (input-group-btn form-control, not fit-width);
// only for a notice already sent as EMPLOYEE (#107)
$rpos_with_picker = in_array('EMPLOYEE', $categories, true);
$rpos_picker = $rpos_with_picker ? str_replace(
    ['bootstrap-select show-tick show-menu-arrow bs3 fit-width rpos-multiselect', 'btn dropdown-toggle btn-default btn-sm'],
    ['bootstrap-select show-tick input-group-btn form-control bs3 rpos-multiselect', 'btn dropdown-toggle btn-default'],
    Table_list::multiselect('employee', 'employee', $employees, $picked, \Radiance\Lang::line('rpos_home_nothing_selected'))
) : '';
?>
<div id="notice_form_wrap" class="rpos-notice-form" data-rpos-dialog-default="submit" data-rpos-notice-form>
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : ' role="alert"' ?>>
    <?php foreach ($errors as $rpos_for => [$rpos_key, $rpos_args]) : ?>
    <?php $rpos_args = array_map(static fn (string $a): string => \Radiance\Lang::line($a), $rpos_args); ?>
    <li><label class="has-error"<?= $rpos_for !== '_' ? ' for="' . rpos_e((string) $rpos_for) . '"' : '' ?>><?= rpos_t($rpos_key, ...$rpos_args) ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?= rpos_e($rpos_action) ?>" id="notice_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#notice_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="notice_info"<?= !empty($readonly) ? ' disabled' : '' ?>>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <label for="author" class="tw-form-label tw-col-3"><?= rpos_t('notices_author') ?></label>
            <div class="tw-col-8">
                <div class="input-group tw-input-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-user"></span></span>
                    <input type="text" name="author" value="<?= rpos_e($author) ?>" id="author" class="tw-input tw-input-sm" readonly>
                </div>
            </div>
        </div>

        <div class="<?= $rpos_row('title') ?>">
            <label for="title" class="required tw-form-label tw-col-3"><?= rpos_t('notices_title') ?></label>
            <div class="tw-col-8">
                <input type="text" name="title" value="<?= rpos_e($values['title']) ?>" id="title" class="tw-input tw-input-sm">
            </div>
        </div>

        <div class="<?= $rpos_row('category') ?>">
            <label for="category" class="required tw-form-label tw-col-3"><?= rpos_t('notices_category') ?></label>
            <div class="tw-col-8">
                <div class="input-group tw-input-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-tag"></span></span>
                    <select name="category" class="tw-input" id="category"<?= \Radiance\Features::on('chat') ? ' aria-describedby="category_chat"' : '' ?>>
                        <?php foreach ($rpos_categories as $rpos_value => $rpos_text) : ?>
                        <option value="<?= rpos_e((string) $rpos_value) ?>"<?= (string) $rpos_value === $rpos_category ? ' selected="selected"' : '' ?>><?= rpos_e($rpos_text) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php /* a notice to picked people is a chat message now (#107): the chat, in this dialog (while the admin has it on, #326) */ ?>
                <?php if (\Radiance\Features::on('chat')) : ?>
                <p class="rpos-notice-chat" id="category_chat"><?= str_replace(' data-rpos-dialog', ' data-rpos-dialog-width="980" data-rpos-dialog', Table_list::dialog_link(
                    rpos_url('chat'),
                    \Radiance\Lang::line('rpos_chat_title'),
                    '<span class="glyphicon glyphicon-comment" aria-hidden="true"></span> ' . rpos_t('rpos_home_notice_chat_hint'),
                    [],
                    'a',
                    'modal-dlg',
                    'cards'
                )) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($rpos_with_picker) : ?>
        <div class="<?= $rpos_row('employee') ?><?= $rpos_category !== 'EMPLOYEE' ? ' hidden' : '' ?>" id="employee_input_group">
            <label for="employee" class="tw-form-label tw-col-3"><?= rpos_t('notices_employee') ?></label>
            <div class="tw-col-8">
                <div class="input-group tw-input-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-user"></span></span>
                    <?= $rpos_picker ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="<?= $rpos_row('stock_location') ?><?= $rpos_category === '' || $rpos_category === 'EMPLOYEE' ? ' hidden' : '' ?>" id="location_input_group">
            <label for="stock_location" class="required tw-form-label tw-col-3"><?= rpos_t('notices_location') ?></label>
            <div class="tw-col-8">
                <div class="input-group tw-input-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-shopping-cart"></span></span>
                    <select name="stock_location" class="tw-input" id="stock_location" data-rpos-stored="<?= rpos_e($values['stock_location'] !== (string) Notice_store::TARGET_EMPLOYEES ? $values['stock_location'] : '') ?>"<?= $rpos_category === 'SYSTEM' ? ' disabled' : '' ?>>
                        <?php foreach ($rpos_locations as $rpos_value => $rpos_text) : ?>
                        <option value="<?= rpos_e((string) $rpos_value) ?>"<?= (string) $rpos_value === $rpos_location ? ' selected="selected"' : '' ?>><?= rpos_e($rpos_text) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <div class="<?= $rpos_row('message') ?>">
            <label for="message" class="required tw-form-label tw-col-3"><?= rpos_t('notices_message') ?></label>
            <div class="tw-col-8">
                <textarea name="message" cols="40" rows="10" id="message" class="tw-input tw-input-sm"><?= rpos_e($values['message']) ?></textarea>
            </div>
        </div>
    </fieldset>
</form>
</div>
