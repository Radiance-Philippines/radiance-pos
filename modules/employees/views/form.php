<?php
/*
 * The employee form: Information (the person fields), Login (username, password
 * twice, language: the employee's own, "System Language" = follow the shop), Permissions (#177, Employee_rules::layout:
 * the job, the branch picked once, the switches in five groups; a switch that needs another is off while that one is).
 * The password is never sent to the page; blank keeps it. Boxes for permissions the editor does not hold are greyed
 * out (data-rpos-locked); an employee who holds permissions the editor lacks keeps their login as it is.
 * Posted with HTMX into the dialog; a problem comes back as this form again, on the tab of the first field to fix.
 * The tab's browser part: ts/rpos-people.ts (the jobs, the branches, the switches that need another).
 * A NEW employee is added step by step instead (#253; owner: "add employee gawen na syang step by step wizard", "edit
 * stays the same"): $steps (Employees::wizard_steps) Information, Sign-in, Job and branch, one step per permission
 * group, Review; a rail of them, the footer's Back / Next / Save (data-rpos-dialog-buttons). Every step's fields are in
 * the one form, the others hidden; Next asks employees/check (the same rules as Save, nothing stored) and stays on the
 * step a problem is on. $step_at: the step it opens on (sent back by Save: the first step with a problem);
 * $step_reached: the last step open on the rail.
 * Who holds which module is the system user's to change ($system, core/Support::SYSTEM_ONLY; owner, 2026-11-09): to
 * the rest an employee's Permissions are read-only, and a new employee gets one of the jobs (no Custom, no group steps:
 * the switches follow the job, hidden; owner's dialog: "Role on add only").
 */
$row = static fn (string $field): string => 'form-group tw-form-group form-group-sm tw-form-group-sm' . (isset($errors[$field]) ? ' has-error' : '');
$action = rpos_url('employees/save' . ($person_id !== null ? '/' . $person_id : ''));
$password_required = $person_id === null ? 'required ' : '';
$languages = Employee_rules::LANGUAGES + [':' => \Radiance\Lang::line('employees_system_language')];
$wizard = $steps !== [];
$rpos_step_name = static fn (string $step): string => \Radiance\Lang::line(match (true) {
    $step === 'info' => 'employees_basic_information',
    $step === 'signin' => 'employees_login_info',
    $step === 'job' => 'rpos_people_wiz_job',
    $step === 'review' => 'rpos_people_wiz_review',
    default => 'rpos_people_perm_group_' . substr($step, 6),
});
// a step's own attributes: the one it opens on shown, the others hidden (nothing in edit mode)
$rpos_step = static fn (string $step): string => $wizard ? ' data-rpos-wiz-step="' . rpos_e($step) . '"' . ($steps[$step_at] === $step ? '' : ' hidden') : '';
$rpos_last = $wizard && $step_at === count($steps) - 1;
?>
<?php if ($wizard) : ?>
<div id="employee_form_wrap" class="rpos-wiz" data-rpos-wiz data-rpos-wiz-check="<?= rpos_e(rpos_url('employees/check')) ?>" data-rpos-dialog-default="<?= $rpos_last ? 'submit' : 'next' ?>"
    data-rpos-wiz-words="<?= rpos_e((string) json_encode([
        'back' => \Radiance\Lang::line('rpos_people_wiz_back'), 'next' => \Radiance\Lang::line('rpos_people_wiz_next'), 'save' => \Radiance\Lang::line('rpos_people_wiz_save'),
        'of' => \Radiance\Lang::line('rpos_people_wiz_of', '{n}', (string) count($steps)), 'change' => \Radiance\Lang::line('rpos_people_wiz_change'),
        'none' => \Radiance\Lang::line('rpos_people_wiz_none'), 'password' => \Radiance\Lang::line('rpos_people_wiz_password_set'), 'checking' => \Radiance\Lang::line('rpos_people_wiz_checking'),
        'job' => \Radiance\Lang::line('rpos_people_wiz_job_dt'), 'branch' => \Radiance\Lang::line('rpos_people_wiz_branch_dt'),
    ], JSON_UNESCAPED_UNICODE)) ?>">
<div hidden data-rpos-dialog-buttons="<?= rpos_e((string) json_encode(array_values(array_filter([
    $step_at > 0 ? ['id' => 'back', 'label' => \Radiance\Lang::line('rpos_people_wiz_back'), 'icon' => 'chevron-left', 'css' => 'btn btn-default'] : null,
    $rpos_last ? ['id' => 'submit', 'label' => \Radiance\Lang::line('rpos_people_wiz_save'), 'icon' => 'save', 'css' => 'btn btn-primary']
        : ['id' => 'next', 'label' => \Radiance\Lang::line('rpos_people_wiz_next'), 'icon' => 'chevron-right', 'css' => 'btn btn-primary'],
])), JSON_UNESCAPED_UNICODE)) ?>"></div>
<ol class="rpos-wiz-rail" aria-label="<?= rpos_t('rpos_people_wiz_steps') ?>" data-rpos-wiz-rail data-rpos-wiz-reached="<?= (int) $step_reached ?>">
    <?php foreach ($steps as $rpos_i => $rpos_s) : ?>
    <li class="<?= $rpos_i === $step_at ? 'is-on' : ($rpos_i <= $step_reached ? 'is-done' : '') ?>"<?= $rpos_i === $step_at ? ' aria-current="step"' : '' ?>>
        <button type="button" data-rpos-wiz-go="<?= (int) $rpos_i ?>"<?= $rpos_i > $step_reached ? ' disabled' : '' ?>><span class="rpos-wiz-n" aria-hidden="true"><?= (int) $rpos_i + 1 ?></span><span class="rpos-wiz-name"><?= rpos_e($rpos_step_name($rpos_s)) ?></span></button>
    </li>
    <?php endforeach; ?>
</ol>
<h3 class="rpos-wiz-title" tabindex="-1" data-rpos-wiz-title aria-live="polite"><span><?= rpos_t('rpos_people_wiz_of', (string) ($step_at + 1), (string) count($steps)) ?></span> <?= rpos_e($rpos_step_name($steps[$step_at])) ?></h3>
<?php else : ?>
<div id="employee_form_wrap" data-rpos-dialog-default="submit">
<?php endif; ?>
<?php if (!empty($banned)) : /* IAM Ban (#368): "Banned by Radiance", read-only (modules/employees: ban_chip) */ ?>
<div class="rpos-iam-ban-row"><?= $banned ?></div>
<?php endif; ?>
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<?= $error_box ?>

<form action="<?= rpos_e($action) ?>" id="employee_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($action) ?>" hx-target="#employee_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <?php if (!$wizard) : ?>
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
    <?php endif; ?>

    <div class="<?= $wizard ? 'rpos-wiz-steps' : 'tab-content' ?>">
        <div class="<?= $wizard ? 'rpos-wiz-step' : 'tab-pane fade in active' ?>" id="employee_basic_info"<?= $rpos_step('info') ?>>
            <fieldset>
                <?= $basic_info ?>
            </fieldset>
        </div>

        <div class="<?= $wizard ? 'rpos-wiz-step' : 'tab-pane' ?>" id="employee_login_info"<?= $rpos_step('signin') ?>>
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
                <?php if (!empty($google)) : /* their Google link, masked, with Unlink (core/GoogleLinks) */ ?>
                <?php (function (array $block): void { extract($block, EXTR_SKIP); require __DIR__ . '/google.php'; })($google); ?>
                <?php endif; ?>
            </fieldset>
        </div>

        <div class="<?= $wizard ? 'rpos-wiz-perms' : 'tab-pane' ?>" id="employee_permission_info">
            <?php if (!$wizard && empty($system)) : ?>
            <p class="rpos-note rpos-system-only" role="note"><?= rpos_t('rpos_people_perm_system_only') ?></p>
            <?php endif; ?>
            <fieldset class="rpos-perms<?= isset($errors['grants']) ? ' has-error' : '' ?>" data-rpos-perms<?= !$wizard && empty($system) ? ' disabled' : '' ?>>
                <div class="rpos-perms-job"<?= $rpos_step('job') ?>>
                <p class="rpos-perms-intro"><?= rpos_t($wizard ? (empty($system) ? 'rpos_people_wiz_job_intro_role' : 'rpos_people_wiz_job_intro') : 'rpos_people_perm_intro') ?></p>
                <?php if ($not_held) : ?>
                <p class="rpos-not-held"><?= rpos_t('rpos_people_not_held_note') ?></p>
                <?php endif; ?>

                <?php $rpos_role = $layout['role']; ?>
                <section class="rpos-perms-section" aria-labelledby="rpos-perms-role-q">
                    <h3 class="rpos-perms-q" id="rpos-perms-role-q"><?= $first_name !== '' ? rpos_t('rpos_people_perm_role_q_named', $first_name) : rpos_t('rpos_people_perm_role_q') ?></h3>
                    <div class="rpos-perms-roles" role="radiogroup" aria-labelledby="rpos-perms-role-q">
                        <?php foreach (array_merge(array_keys($layout['roles']), $wizard && empty($system) ? [] : ['custom']) as $rpos_r) : ?>
                        <label class="rpos-perms-role<?= $rpos_r === $rpos_role ? ' is-on' : '' ?>">
                            <input type="radio" name="perm_role" value="<?= rpos_e($rpos_r) ?>"<?= $rpos_r === $rpos_role ? ' checked' : '' ?><?= $rpos_r !== 'custom' ? " data-rpos-role-ids='" . rpos_e((string) json_encode($layout['roles'][$rpos_r])) . "'" : '' ?>>
                            <span class="rpos-perms-face"><span class="glyphicon glyphicon-<?= rpos_e(Employee_rules::ICONS[$rpos_r]) ?>" aria-hidden="true"></span> <span><?= rpos_t('rpos_people_perm_role_' . $rpos_r) ?></span></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <?php foreach (array_merge(array_keys($layout['roles']), ['custom', 'none']) as $rpos_r) : ?>
                    <p class="rpos-perms-role-help" data-rpos-role-help="<?= rpos_e($rpos_r) ?>"<?= $rpos_r !== ($rpos_role ?? 'none') ? ' hidden' : '' ?>><?= rpos_t('rpos_people_perm_role_' . $rpos_r . ($rpos_r === 'none' && $wizard && empty($system) ? '_only' : '') . '_help') ?></p>
                    <?php endforeach; ?>
                </section>

                <?php if ($layout['branches'] !== []) : ?>
                <section class="rpos-perms-section rpos-perms-where" aria-labelledby="rpos-perms-branch-q" data-rpos-perms-where>
                    <h3 class="rpos-perms-q" id="rpos-perms-branch-q"><?= rpos_t('rpos_people_perm_branch_q') ?></h3>
                    <p class="rpos-perms-help"><?= rpos_t('rpos_people_perm_branch_help') ?></p>
                    <input type="hidden" name="branches_mode" value="<?= $layout['mixed'] ? 'parts' : 'all' ?>" data-rpos-branches-mode>
                    <div class="rpos-perms-all" data-rpos-branches-all<?= $layout['mixed'] ? ' hidden' : '' ?>>
                        <div class="rpos-perms-chips">
                            <?php foreach ($layout['branches'] as $rpos_b) : ?>
                            <label class="rpos-perms-chip">
                                <input type="checkbox" name="branches[]" value="<?= (int) $rpos_b['location_id'] ?>" data-rpos-branch="<?= (int) $rpos_b['location_id'] ?>"<?= $rpos_b['checked'] ? ' checked' : '' ?><?= !$rpos_b['can_grant'] ? ' disabled data-rpos-locked' : ($layout['mixed'] ? ' disabled' : '') ?>>
                                <span class="rpos-perms-face"><span class="glyphicon glyphicon-pushpin" aria-hidden="true"></span> <span><?= rpos_e($rpos_b['name']) ?></span></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <?php if (count($layout['branches']) > 1) : ?>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-sm rpos-perms-link" data-rpos-branches-split><span class="glyphicon glyphicon-list" aria-hidden="true"></span> <?= rpos_t('rpos_people_perm_branch_split') ?></button>
                        <?php endif; ?>
                    </div>
                    <div class="rpos-perms-parts" data-rpos-branches-parts<?= $layout['mixed'] ? '' : ' hidden' ?>>
                        <p class="rpos-perms-help"><?= rpos_t('rpos_people_perm_branch_mixed') ?></p>
                        <?php foreach ($layout['parts'] as $rpos_part) : ?>
                        <div class="rpos-perms-part" data-rpos-part="<?= rpos_e($rpos_part['module_id']) ?>"<?= $rpos_part['granted'] ? '' : ' hidden' ?>>
                            <b><?= rpos_t($rpos_part['label']) ?></b>
                            <div class="rpos-perms-chips">
                                <?php foreach ($rpos_part['subs'] as $rpos_sub) : ?>
                                <label class="rpos-perms-chip">
                                    <input type="checkbox" name="grants[]" value="<?= rpos_e($rpos_sub['permission_id']) ?>" data-rpos-part-branch="<?= (int) $rpos_sub['location_id'] ?>"<?= $rpos_sub['checked'] ? ' checked' : '' ?><?= !$rpos_sub['can_grant'] ? ' disabled data-rpos-locked' : (!$layout['mixed'] || !$rpos_part['granted'] ? ' disabled' : '') ?>>
                                    <span class="rpos-perms-face"><span class="glyphicon glyphicon-pushpin" aria-hidden="true"></span> <span><?= rpos_e($rpos_sub['label']) ?></span></span>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-sm rpos-perms-link" data-rpos-branches-same><span class="glyphicon glyphicon-duplicate" aria-hidden="true"></span> <?= rpos_t('rpos_people_perm_branch_same') ?></button>
                    </div>
                </section>
                <?php endif; ?>
                </div>

                <?php
                $rpos_switch = static function (array $row, ?string $text = null) use ($layout): string {
                    $locked = !$row['can_grant'];
                    $parent_off = !$row['needs_on'];
                    ob_start(); ?>
                    <li class="rpos-perms-switch<?= $row['needs'] !== null ? ' is-sub' : '' ?>">
                        <label>
                            <input type="checkbox" class="rpos-perms-box" name="grants[]" value="<?= rpos_e($row['permission_id']) ?>" data-rpos-perm="<?= rpos_e($row['permission_id']) ?>"<?= $row['needs'] !== null ? ' data-rpos-needs="' . rpos_e($row['needs']) . '"' : '' ?><?= $row['granted'] ? ' checked' : '' ?><?= $locked ? ' disabled data-rpos-locked' : ($parent_off ? ' disabled' : '') ?>>
                            <span class="rpos-perms-track" aria-hidden="true"></span>
                            <span class="rpos-perms-text">
                                <b><?= $text !== null ? rpos_e($text) : rpos_t($row['label']) ?></b>
                                <?php if (($row['help'] ?? null) !== null) : ?><small><?= rpos_t($row['help']) ?></small><?php endif; ?>
                            </span>
                        </label>
                    <?php return (string) ob_get_clean();
                };
                ?>
                <?php foreach ($layout['groups'] + ($layout['others'] !== [] ? ['others' => $layout['others']] : []) as $rpos_group => $rpos_rows) : ?>
                <section class="rpos-perms-section rpos-perms-group" aria-labelledby="rpos-perms-group-<?= rpos_e($rpos_group) ?>"<?= $wizard && empty($system) ? ' hidden' : $rpos_step('group-' . $rpos_group) ?>>
                    <h3 class="rpos-perms-title" id="rpos-perms-group-<?= rpos_e($rpos_group) ?>"><span class="glyphicon glyphicon-<?= rpos_e(Employee_rules::ICONS[$rpos_group]) ?>" aria-hidden="true"></span> <?= rpos_t('rpos_people_perm_group_' . $rpos_group) ?></h3>
                    <ul class="rpos-perms-switches">
                        <?php foreach ($rpos_rows as $rpos_row) : ?>
                        <?= $rpos_switch($rpos_row, $rpos_group === 'others' && ($rpos_row['text'] ?? null) !== null ? \Radiance\Lang::line($rpos_row['label']) . ': ' . $rpos_row['text'] : null) ?>
                        <?php if ($rpos_row['permission_id'] === 'reports' && $layout['reports'] !== []) : ?>
                            <?php $rpos_on = count(array_filter($layout['reports'], static fn (array $r): bool => $r['granted_now'])); ?>
                            <details class="rpos-perms-reports" data-rpos-reports>
                                <summary><span class="glyphicon glyphicon-list" aria-hidden="true"></span> <?= rpos_t('rpos_people_perm_reports_pick') ?> <span class="rpos-perms-count" data-rpos-reports-count data-rpos-of="<?= rpos_t('rpos_people_perm_reports_count', '{n}', (string) count($layout['reports'])) ?>"><?= rpos_t('rpos_people_perm_reports_count', (string) $rpos_on, (string) count($layout['reports'])) ?></span></summary>
                                <ul>
                                    <?php foreach ($layout['reports'] as $rpos_rep) : ?>
                                    <li>
                                        <label class="rpos-perms-pick">
                                            <input type="checkbox" name="grants[]" value="<?= rpos_e($rpos_rep['permission_id']) ?>" data-rpos-perm="<?= rpos_e($rpos_rep['permission_id']) ?>" data-rpos-needs="reports" data-rpos-report<?= $rpos_rep['granted_now'] ? ' checked' : '' ?><?= !$rpos_rep['can_grant'] ? ' disabled data-rpos-locked' : (!$rpos_row['granted'] ? ' disabled' : '') ?>>
                                            <span><?= rpos_e($rpos_rep['label']) ?></span>
                                        </label>
                                        <?php if (($rpos_rep['help'] ?? null) !== null) : ?><small class="rpos-grant-help"><?= rpos_e($rpos_rep['help']) ?></small><?php endif; ?>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                        <?php endif; ?>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
                <?php endforeach; ?>
            </fieldset>
        </div>
        <?php if ($wizard) : ?>
        <div class="rpos-wiz-step rpos-wiz-review" id="employee_review"<?= $rpos_step('review') ?>>
            <p class="rpos-wiz-lead"><?= rpos_t('rpos_people_wiz_review_lead') ?></p>
            <div class="rpos-wiz-sum" data-rpos-wiz-review></div>
        </div>
        <?php endif; ?>
    </div>
</form>
</div>
