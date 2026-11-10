<?php
/*
 * The Profile dialog: the person's own language, one tap (English /
 * Taglish; a tap reloads the page in that language), their Sales register view (List / Tiles / the shop's default,
 * #188, views/profile_register.php), their own phone (My phone, #194, views/profile_phone.php), then their password:
 * the username (read only), the current
 * password, the new one twice. The rows are drawn floated already (the label inside its
 * field, after the icon), because this dialog opens on every page, also where the page has no rpos-float.js.
 * Posted with HTMX into the dialog; a problem comes back as this form again with its message, a success closes the
 * dialog with a toast. Passwords are never sent back to the page.
 * $languages value => name, $current the language in use, $username, $errors field => [key, args].
 */
$rpos_row = static fn (string $field): string => 'form-group tw-form-group form-group-sm tw-form-group-sm rf' . (isset($errors[$field]) ? ' has-error' : '');
$rpos_action = rpos_url('home/save_password');
$rpos_field = static function (string $field, string $label, string $icon, string $type, string $value, bool $required, string $extra = '') use ($rpos_row): string {
    return '<div class="' . $rpos_row($field) . '">'
        . '<div class="tw-col-8"><div class="input-group tw-input-group rf-group">'
        . '<span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-' . $icon . '"></span></span>'
        . '<input type="' . $type . '" name="' . $field . '" value="' . rpos_e($value) . '" id="' . $field . '" class="tw-input tw-input-sm" placeholder=" "' . $extra . '>'
        . '<label for="' . $field . '" class="' . ($required ? 'required ' : '') . 'tw-form-label tw-col-3 rf-label" style="--rf-left: 32px;">' . rpos_t($label) . '</label>'
        . '</div></div></div>';
};
?>
<div id="profile_form_wrap" data-rpos-dialog-default="submit" data-rpos-home="profile">
<?php if (!empty($certified) || !empty($cert_roles)) : /* Certified Radiance (#162): the badges, or the way to them */ ?>
<?php \Radiance\Lang::load('rpos_cert'); ?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-cert.css')) ?>">
<div class="rpos-profile-cert">
    <?php foreach (array_keys($certified ?? []) as $rpos_badge_role) : $rpos_badge_small = false; ?>
        <?php require dirname(__DIR__, 2) . '/certification/views/badge.php'; ?>
    <?php endforeach; ?>
    <?php if (count($certified ?? []) < count($cert_roles ?? [])) : ?>
        <?= \Radiance\AcademyPass::on() ? \Radiance\AcademyPass::link('certified', rpos_t('rpos_cert_get') . ' →', 'rpos-profile-cert-get') : '<a class="rpos-profile-cert-get" href="' . rpos_e(rpos_url('certification')) . '">' . rpos_t('rpos_cert_get') . ' →</a>' ?>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php if (!empty($refer)) : /* Refer & earn (#171): the Referrer badge, and the way to the page */ ?>
<?php \Radiance\Lang::load('rpos_refer'); ?>
<div class="rpos-profile-refer">
    <?php if (!empty($referrer)) : $rpos_badge_level = $referrer; $rpos_badge_small = false; require dirname(__DIR__, 2) . '/refer/views/badge.php'; endif; ?>
    <a class="rpos-profile-refer-go" href="<?= rpos_e(rpos_url('refer')) ?>"><?= rpos_t('rpos_refer_profile_link', '₱' . number_format(\Radiance\Referrals::AMOUNT)) ?> →</a>
</div>
<?php endif; ?>
<?php if (count($languages) > 1) : ?>
<div class="radiance-profile-language">
    <p class="radiance-profile-caption" id="profile_language_label"><?= rpos_t('radiance_language') ?></p>
    <ul class="tw-tabs radiance-profile-languages" role="group" aria-labelledby="profile_language_label">
        <?php foreach ($languages as $rpos_value => $rpos_label) : ?>
            <?php $rpos_active = strtok($rpos_value, ':') === $current; ?>
            <li<?= $rpos_active ? ' class="active"' : '' ?>><a href="#" role="button" data-language="<?= rpos_e($rpos_value) ?>" aria-pressed="<?= $rpos_active ? 'true' : 'false' ?>"<?php if (!$rpos_active) : ?> hx-post="<?= rpos_e(rpos_url('home/language')) ?>" hx-vals="<?= rpos_e(json_encode(['language' => $rpos_value])) ?>" hx-swap="none"<?php endif; ?>><?= rpos_e($rpos_label) ?></a></li>
        <?php endforeach; ?>
    </ul>
    <p class="radiance-profile-hint"><?= rpos_t('radiance_language_hint') ?></p>
</div>
<?php endif; ?>
<?php if (!empty($register_view)) : /* the Sales register's view, for whoever may sell (#188) */ ?>
<?php extract($register_view, EXTR_SKIP); require __DIR__ . '/profile_register.php'; ?>
<?php endif; ?>
<?php if (!empty($my_phone)) : /* My phone: the person links their own phone (#194) */ ?>
<?php (function (array $my_phone): void { extract($my_phone, EXTR_SKIP); require __DIR__ . '/profile_phone.php'; })($my_phone); ?>
<?php endif; ?>
<?php if (!empty($passkeys)) : /* Passkeys: sign in with the device's fingerprint, face or screen lock (owner, 2026-11-09) */ ?>
<?php (function (array $block): void { extract($block, EXTR_SKIP); require __DIR__ . '/profile_passkeys.php'; })($passkeys); ?>
<?php endif; ?>
<?php if (!empty($google)) : /* Google: link it, unlink it, this browser as the person's own device (core/Google) */ ?>
<?php (function (array $block): void { extract($block, EXTR_SKIP); require __DIR__ . '/profile_google.php'; })($google); ?>
<?php endif; ?>
<?php if (count($languages) > 1 || !empty($register_view) || !empty($my_phone) || !empty($passkeys) || !empty($google)) : ?>
<p class="radiance-profile-caption"><?= rpos_t('employees_change_password') ?></p>
<?php endif; ?>

<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : '' ?>>
    <?php foreach ($errors as $rpos_for => [$rpos_key, $rpos_args]) : ?>
    <?php $rpos_args = array_map(static fn (string $a): string => \Radiance\Lang::line($a), $rpos_args); ?>
    <li><label class="has-error"<?= $rpos_for !== '_' ? ' for="' . rpos_e((string) $rpos_for) . '"' : '' ?>><?= rpos_t($rpos_key, ...$rpos_args) ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?= rpos_e($rpos_action) ?>" id="employee_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#profile_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <div class="tab-content">
        <div class="tab-pane fade in active" id="employee_login_info">
            <fieldset>
                <?= $rpos_field('username', 'employees_username', 'user', 'text', $username, true, ' readonly autocomplete="username" autocapitalize="none"') ?>
                <?php if (!empty($support)) : /* Radiance support (#124): no password to change, it signs in from the admin */ ?>
                <p class="rpos-locked-note" data-rpos-support-login><?= rpos_t('rpos_support_no_password') ?></p>
                <?php elseif (!empty($access_key)) : /* an access key's sign-in (#213, core/AccessKey): no password either, only the key */ ?>
                <p class="rpos-locked-note" data-rpos-access-key-login><?= rpos_t('rpos_access_key_no_password') ?></p>
                <?php else : ?>
                <?= $rpos_field('current_password', 'employees_current_password', 'lock', 'password', '', false, ' autocomplete="current-password"') ?>
                <?= $rpos_field('password', 'employees_password', 'lock', 'password', '', false, ' autocomplete="new-password"') ?>
                <?= $rpos_field('repeat_password', 'employees_repeat_password', 'lock', 'password', '', false, ' autocomplete="new-password"') ?>
                <?php endif; ?>
            </fieldset>
        </div>
    </div>
</form>
</div>
