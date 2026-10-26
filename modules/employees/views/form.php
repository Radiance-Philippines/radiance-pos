<?php
/*
 * The employee form (RadOSPOS views/employees/form.php): Information (the person fields), Login (username, password
 * twice, language: the employee's own, "System Language" = follow the shop), Permissions (each module with its menu
 * group and its sub-permissions; a module's group and sub-permissions are off while the module is unticked).
 * The password is never sent to the page; blank keeps it. Boxes for permissions the editor does not hold are greyed
 * out (data-rpos-locked); an employee who holds permissions the editor lacks keeps their login as it is.
 * Posted with HTMX into the dialog; a problem comes back as this form again, on the tab of the first field to fix.
 */
$row = static fn (string $field): string => 'form-group tw-form-group form-group-sm tw-form-group-sm' . (isset($errors[$field]) ? ' has-error' : '');
$action = rpos_url('employees/save' . ($person_id !== null ? '/' . $person_id : ''));
$password_required = $person_id === null ? 'required ' : '';
$languages = Employee_rules::LANGUAGES + [':' => \Radiance\Lang::line('employees_system_language')];
$field_id = static fn (string $permission): string => 'grant_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $permission);
?>
<div id="employee_form_wrap" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<?= $error_box ?>

<form action="<?= rpos_e($action) ?>" id="employee_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($action) ?>" hx-target="#employee_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <ul class="tw-tabs tw-tabs-justified" data-tabs="tabs">
        <li class="active" role="presentation">
            <a data-toggle="tab" href="#employee_basic_info"><?= rpos_t('employees_basic_information') ?></a>
        </li>
        <li role="presentation">
            <a data-toggle="tab" href="#employee_login_info"><?= rpos_t('employees_login_info') ?></a>
        </li>
        <li role="presentation">
            <a data-toggle="tab" href="#employee_permission_info"><?= rpos_t('employees_permission_info') ?></a>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade in active" id="employee_basic_info">
            <fieldset>
                <?= $basic_info ?>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_login_info">
            <fieldset>
                <?php if (!empty($support)) : /* Radiance support's own record (#124): no username or password to change */ ?>
                <p class="rpos-locked-note" data-rpos-support-login><?= rpos_t('rpos_support_no_password') ?></p>
                <?php elseif ($locked) : ?>
                <p class="rpos-locked-note"><?= rpos_t('rpos_people_login_locked') ?></p>
                <?php endif; ?>
                <div class="<?= $row('username') ?>">
                    <label for="username" class="required tw-form-label tw-col-3"><?= rpos_t('employees_username') ?></label>
                    <div class="tw-col-8">
                        <div class="input-group tw-input-group">
                            <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-user"></span></span>
                            <input type="text" name="username" value="<?= rpos_e($username) ?>" id="username" class="tw-input tw-input-sm" autocomplete="off" autocapitalize="none"<?= $locked ? ' disabled' : '' ?>>
                        </div>
                    </div>
                </div>

                <div class="<?= $row('password') ?>">
                    <label for="password" class="<?= $password_required ?>tw-form-label tw-col-3"><?= rpos_t('employees_password') ?></label>
                    <div class="tw-col-8">
                        <div class="input-group tw-input-group">
                            <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <input type="password" name="password" value="" id="password" class="tw-input tw-input-sm" autocomplete="new-password"<?= $locked ? ' disabled' : '' ?>>
                        </div>
                    </div>
                </div>

                <div class="<?= $row('repeat_password') ?>">
                    <label for="repeat_password" class="<?= $password_required ?>tw-form-label tw-col-3"><?= rpos_t('employees_repeat_password') ?></label>
                    <div class="tw-col-8">
                        <div class="input-group tw-input-group">
                            <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <input type="password" name="repeat_password" value="" id="repeat_password" class="tw-input tw-input-sm" autocomplete="new-password"<?= $locked ? ' disabled' : '' ?>>
                        </div>
                    </div>
                </div>

                <div class="<?= $row('language') ?>">
                    <label for="language" class="tw-form-label tw-col-3"><?= rpos_t('employees_language') ?></label>
                    <div class="tw-col-8">
                        <div class="input-group tw-input-group">
                            <select name="language" id="language" class="tw-input tw-input-sm">
                                <?php foreach ($languages as $value => $text) : ?>
                                <option value="<?= rpos_e($value) ?>"<?= $value === $language ? ' selected="selected"' : '' ?>><?= rpos_e($text) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_permission_info">
            <fieldset class="<?= isset($errors['grants']) ? 'has-error' : '' ?>">
                <p><?= rpos_t('employees_permission_desc') ?></p>
                <?php if ($not_held) : ?>
                <p class="rpos-not-held"><?= rpos_t('rpos_people_not_held_note') ?></p>
                <?php endif; ?>

                <ul id="permission_list">
                    <?php foreach ($tree as $module) : ?>
                    <?php $module_id = $module['module_id']; $module_locked = !$module['can_grant']; ?>
                    <li>
                        <input type="checkbox" name="grants[]" value="<?= rpos_e($module_id) ?>" id="<?= rpos_e($field_id($module_id)) ?>" class="module"<?= $module['granted'] ? ' checked="checked"' : '' ?><?= $module_locked ? ' disabled data-rpos-locked' : '' ?> aria-label="<?= rpos_t('module_' . $module_id) ?>">
                        <select name="menu_group[<?= rpos_e($module_id) ?>]" class="module" data-rpos-menu-group<?= !$module['granted'] ? ' disabled' : '' ?> aria-label="<?= rpos_t('module_' . $module_id) ?>">
                            <?php foreach (Employee_rules::MENU_GROUPS as $group => $key) : ?>
                            <option value="<?= $group ?>"<?= $group === $module['menu_group'] ? ' selected="selected"' : '' ?>><?= rpos_t($key) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="medium"><?= rpos_t('module_' . $module_id) ?>:</span>
                        <span class="tw-text-[85%]"><?= rpos_t('module_' . $module_id . '_desc') ?></span>
                        <?php foreach ($module['subs'] as $sub) : ?>
                        <ul>
                            <li>
                                <input type="checkbox" name="grants[]" value="<?= rpos_e($sub['permission_id']) ?>" id="<?= rpos_e($field_id($sub['permission_id'])) ?>"<?= $sub['granted'] && $module['granted'] ? ' checked="checked"' : '' ?><?= !$sub['can_grant'] ? ' disabled data-rpos-locked' : (!$module['granted'] ? ' disabled' : '') ?> aria-label="<?= rpos_e($sub['label']) ?>">
                                <span class="medium"><?= rpos_e($sub['label']) ?></span>
                                <?php if (($sub['help'] ?? null) !== null) : ?>
                                <span class="rpos-grant-help"><?= rpos_e($sub['help']) ?></span>
                                <?php endif; ?>
                            </li>
                        </ul>
                        <?php endforeach; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </fieldset>
        </div>
    </div>
</form>
</div>
