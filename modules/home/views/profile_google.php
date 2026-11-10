<?php
/*
 * Profile's Google (core/Google, core/GoogleLinks; owner, 2026-11-09, his answers: everyone links their own, the
 * password asked again first, own devices only). Not linked: the password and Link Google (home/google_link, then
 * Google, then back to Home with a toast). Linked: the account, when it was linked and last used, Unlink
 * (home/google_unlink). "This is my own device" marks this browser (home/own_device): "Sign in with Google" shows on the
 * sign-in page only there. The privacy line the plan asks for (§7). Each answer draws this block again (HTMX).
 * @var array{email: string, via: string, linked_at: string, last_used_at: ?string}|null $link
 * @var bool $own
 * @var string $error
 */
$rpos_when = static function (?string $at): string {
    $d = is_string($at) ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at) : false;

    return $d === false ? '' : $d->format(\Radiance\AppConfig::get('dateformat', 'm/d/Y'));
};
$rpos_block = ['hx-target' => '#rpos-profile-google', 'hx-swap' => 'outerHTML'];
?>
<div class="radiance-profile-language rpos-profile-google" id="rpos-profile-google" data-rpos-google>
    <p class="radiance-profile-caption"><?= rpos_t('rpos_google_title') ?></p>
    <p class="radiance-profile-hint"><?= rpos_t('rpos_google_lead') ?></p>
    <?php if ($error !== '') : ?>
    <p class="rpos-google-error tw-text-sm tw-text-rose-700" role="alert" data-rpos-google-error><?= rpos_e($error) ?></p>
    <?php endif; ?>
    <?php if ($link === null) : ?>
    <p class="rpos-google-none" data-rpos-google-none><?= rpos_t('rpos_google_none') ?></p>
    <form class="rpos-passkeys-add" method="post" action="<?= rpos_e(rpos_url('home/google_link')) ?>" hx-post="<?= rpos_e(rpos_url('home/google_link')) ?>"
          hx-target="<?= $rpos_block['hx-target'] ?>" hx-swap="<?= $rpos_block['hx-swap'] ?>" autocomplete="off" data-rpos-google-link>
        <?= rpos_csrf_field() ?>
        <label class="rpos-passkeys-label" for="rpos-google-password"><?= rpos_t('rpos_google_password_label') ?></label>
        <input class="tw-input tw-input-sm" id="rpos-google-password" name="password" type="password" autocomplete="current-password">
        <button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><?= rpos_icon('link') ?><?= rpos_t('rpos_google_link') ?></button>
    </form>
    <?php else : ?>
    <ul class="rpos-passkeys-list">
        <li data-rpos-google-linked>
            <span class="rpos-passkeys-name"><?= rpos_icon('circle-check') ?><b><?= rpos_t('rpos_google_linked_as', $link['email']) ?></b></span>
            <small><?= rpos_t('rpos_google_linked_on', $rpos_when($link['linked_at'])) ?> · <?= $link['last_used_at'] !== null ? rpos_t('rpos_google_used_on', $rpos_when($link['last_used_at'])) : rpos_t('rpos_google_never_used') ?></small>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?= rpos_e(rpos_url('home/google_unlink')) ?>" hx-target="<?= $rpos_block['hx-target'] ?>" hx-swap="<?= $rpos_block['hx-swap'] ?>"
                    hx-confirm="<?= rpos_t('rpos_google_unlink_confirm') ?>" data-rpos-google-unlink><?= rpos_t('rpos_google_unlink') ?></button>
        </li>
    </ul>
    <?php endif; ?>
    <label class="rpos-google-own tw-mt-2 tw-flex tw-items-start tw-gap-2" for="rpos-google-own">
        <input type="checkbox" id="rpos-google-own" name="on" value="1"<?= $own ? ' checked' : '' ?> hx-post="<?= rpos_e(rpos_url('home/own_device')) ?>" hx-trigger="change"
               hx-target="<?= $rpos_block['hx-target'] ?>" hx-swap="<?= $rpos_block['hx-swap'] ?>" data-rpos-google-own>
        <span><b><?= rpos_t('rpos_google_own_device') ?></b><br><small><?= rpos_t('rpos_google_own_device_help') ?></small></span>
    </label>
    <p class="radiance-profile-hint" data-rpos-google-privacy><?= rpos_t('rpos_google_privacy') ?></p>
</div>
