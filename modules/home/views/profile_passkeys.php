<?php
/*
 * Profile's Passkeys (owner, 2026-11-09: "Passkey sign-in"; core/Passkeys): the person's passkeys in this shop (name,
 * added, last used, Remove) and Add a passkey, which asks the browser for one (public/js/rpos-passkey.js: home/
 * passkey_options with the password typed again, navigator.credentials.create, home/passkey_add) and draws this block
 * again; on a desktop browser it asks for a phone or a security key, never the PC's own Windows Hello (a shared PC). Shown only where the
 * browser can make one (the script, loaded by the layout, unhides it). Remove posts home/passkey_remove (HTMX), answering this block.
 * @var list<array{passkey_id: int, name: string, created_at: string, last_used_at: ?string}> $passkeys
 */
$rpos_when = static function (?string $at): string {
    $d = is_string($at) ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at) : false;

    return $d === false ? '' : $d->format(\Radiance\AppConfig::get('dateformat', 'm/d/Y'));
};
?>
<div class="radiance-profile-language rpos-profile-passkeys" id="rpos-profile-passkeys" data-rpos-passkeys hidden
     data-rpos-passkey-options="<?= rpos_e(rpos_url('home/passkey_options')) ?>" data-rpos-passkey-add="<?= rpos_e(rpos_url('home/passkey_add')) ?>"
     data-rpos-passkey-failed="<?= rpos_t('rpos_passkey_add_failed') ?>">
    <p class="radiance-profile-caption"><?= rpos_t('rpos_passkey_title') ?></p>
    <p class="radiance-profile-hint"><?= rpos_t('rpos_passkey_lead') ?></p>
    <?php if ($passkeys === []) : ?>
    <p class="rpos-passkeys-none"><?= rpos_t('rpos_passkey_none') ?></p>
    <?php else : ?>
    <ul class="rpos-passkeys-list">
        <?php foreach ($passkeys as $rpos_key) : ?>
        <li data-rpos-passkey="<?= (int) $rpos_key['passkey_id'] ?>">
            <span class="rpos-passkeys-name"><?= rpos_icon('fingerprint') ?><b><?= rpos_e($rpos_key['name']) ?></b></span>
            <small><?= rpos_t('rpos_passkey_added_on', $rpos_when($rpos_key['created_at'])) ?> · <?= $rpos_key['last_used_at'] !== null ? rpos_t('rpos_passkey_used_on', $rpos_when($rpos_key['last_used_at'])) : rpos_t('rpos_passkey_never_used') ?></small>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?= rpos_e(rpos_url('home/passkey_remove')) ?>" hx-vals="<?= rpos_e((string) json_encode(['passkey_id' => (string) $rpos_key['passkey_id']])) ?>"
                    hx-target="#rpos-profile-passkeys" hx-swap="outerHTML" hx-confirm="<?= rpos_t('rpos_passkey_remove_confirm') ?>"><?= rpos_t('rpos_passkey_remove') ?></button>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <div class="rpos-passkeys-add">
        <label class="rpos-passkeys-label" for="rpos-passkey-password"><?= rpos_t('rpos_passkey_password_label') ?></label>
        <input class="tw-input tw-input-sm" id="rpos-passkey-password" type="password" autocomplete="current-password" data-rpos-passkey-password>
        <label class="rpos-passkeys-label" for="rpos-passkey-name"><?= rpos_t('rpos_passkey_name_label') ?></label>
        <input class="tw-input tw-input-sm" id="rpos-passkey-name" type="text" maxlength="<?= \Radiance\Passkeys::NAME_MAX ?>" placeholder="<?= rpos_t('rpos_passkey_name_placeholder') ?>" autocomplete="off" data-rpos-passkey-name>
        <button type="button" class="tw-btn tw-btn-primary tw-btn-sm" data-rpos-passkey-new><?= rpos_icon('fingerprint') ?><?= rpos_t('rpos_passkey_add') ?></button>
    </div>
</div>
