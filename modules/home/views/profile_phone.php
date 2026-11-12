<?php
/*
 * Profile's My phone (#194; owner, 2026-11-01: "dapat sa sarili nilang account sila mag lilink phone", "tas yung owner /
 * admin mag aapprove"): the person's own phone (proven or scan only), one waiting for an owner's or admin's approval,
 * or none; Link my phone shows a one-time QR here (scanned by Radiance Kasama on their phone), and Unlink my phone
 * ends theirs at once. Posted to home/phone_link and home/phone_unlink, which answer this block drawn again. The QR is
 * drawn by ts/rpos-qr.ts, loaded here when the page has not got it (the Profile opens on every page).
 * @var array<string, mixed>|null $phone the approved phone
 * @var array<string, mixed>|null $waiting the phone waiting for approval
 * @var string|null $qr the link the QR holds, just made
 * @var bool $alone no one else can approve it: linked, it works at once
 * @var int $minutes how long the QR works
 * @var bool $clock the shop's time clock is on (#210): off, the line without a phone leaves the time clock out
 * @var bool $retired Radiance Kasama retired (#344, core/Phones::RETIRED): no Link my phone, its note instead; the
 *                    phone linked before stays shown, with Unlink my phone
 */
$retired = !empty($retired);
$rpos_when = static function (?string $at): string {
    $d = is_string($at) ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at) : false;

    return $d === false ? '' : $d->format(str_replace(':s', '', \Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i A')));
};
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-phones.css')) ?>">
<div class="radiance-profile-language rpos-profile-phone" id="rpos-profile-phone" data-rpos-my-phone>
    <p class="radiance-profile-caption"><?= rpos_t('rpos_phones_mine') ?></p>
    <div class="rpos-profile-phone-state">
        <?php if ($waiting !== null) : ?>
            <span class="rpos-phones-chip is-waiting" data-rpos-my-phone-waiting><?= rpos_icon('hourglass') ?><?= rpos_t('rpos_phones_waiting') ?></span>
            <small><?= rpos_e(trim((string) $waiting['model'] . ' · ' . \Radiance\Lang::line('rpos_phones_asked_on', $rpos_when($waiting['linked_at'])), ' ·')) ?> · <?= rpos_t('rpos_phones_mine_waiting') ?></small>
        <?php endif; ?>
        <?php if ($phone !== null) : ?>
            <span class="rpos-phones-chip <?= $phone['attested'] !== '' ? 'is-proven' : 'is-scan-only' ?>" data-rpos-my-phone-linked><?= rpos_t($phone['attested'] !== '' ? 'rpos_phones_proven' : 'rpos_phones_scan_only') ?></span>
            <small><?= rpos_e(trim((string) $phone['model'] . ' · ' . \Radiance\Lang::line('rpos_phones_linked_on', $rpos_when($phone['linked_at'])), ' ·')) ?></small>
        <?php elseif ($waiting === null && !$retired) : ?>
            <span><?= rpos_t(($clock ?? false) ? 'rpos_phones_mine_none' : 'rpos_phones_mine_none_no_clock') ?></span>
        <?php endif; ?>
    </div>
    <?php if ($retired) : ?>
    <p class="radiance-profile-hint" role="status" data-rpos-my-phone-retired><?= rpos_t('rpos_phones_mine_retired') ?></p>
    <?php endif; ?>
    <div class="rpos-profile-phone-actions">
        <?php if (!$retired) : ?>
        <button type="button" class="tw-btn tw-btn-primary tw-btn-sm" hx-post="<?= rpos_e(rpos_url('home/phone_link')) ?>" hx-target="#rpos-profile-phone" hx-swap="outerHTML" data-rpos-my-phone-link>
            <span class="glyphicon glyphicon-qr-code" aria-hidden="true"></span> <?= rpos_t($phone === null && $waiting === null ? 'rpos_phones_mine_link' : 'rpos_phones_mine_link_new') ?>
        </button>
        <?php endif; ?>
        <?php if ($phone !== null || $waiting !== null) : ?>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?= rpos_e(rpos_url('home/phone_unlink')) ?>" hx-target="#rpos-profile-phone" hx-swap="outerHTML" hx-confirm="<?= rpos_t('rpos_phones_mine_unlink_confirm') ?>" data-rpos-my-phone-unlink>
            <span class="glyphicon glyphicon-unlink" aria-hidden="true"></span> <?= rpos_t('rpos_phones_mine_unlink') ?>
        </button>
        <?php endif; ?>
    </div>
    <?php if ($qr !== null) : ?>
    <div class="rpos-phones-qr" data-rpos-phones-qr>
        <div class="rpos-phones-qr-box" data-rpos-qr="<?= rpos_e($qr) ?>" role="img" aria-label="<?= rpos_t('rpos_phones_qr_label') ?>"></div>
        <div>
            <p><b><?= rpos_t('rpos_phones_qr_title') ?></b></p>
            <p><?= rpos_t('rpos_phones_qr_help', (string) $minutes) ?></p>
            <p><?= rpos_t($alone ? 'rpos_phones_qr_alone' : 'rpos_phones_qr_approval') ?></p>
            <p class="rpos-phones-qr-note"><?= rpos_t('rpos_phones_qr_once') ?></p>
        </div>
    </div>
    <script>
    (function () {
        var box = document.querySelector('#rpos-profile-phone [data-rpos-qr]');
        if (!box) { return; }
        function draw() { if (window.rposQr) { window.rposQr(box); } }
        function add(src, next) { var s = document.createElement('script'); s.src = src; s.onload = next; document.head.appendChild(s); }
        if (window.qrcode && window.rposQr) { draw(); return; }
        add(<?= json_encode(rpos_asset('js/lib/qrcode.js')) ?>, function () { if (window.rposQr) { draw(); } else { add(<?= json_encode(rpos_asset('js/rpos-qr.js')) ?>, draw); } });
    }());
    </script>
    <?php elseif (!$retired) : ?>
    <p class="radiance-profile-hint"><?= rpos_t('rpos_phones_mine_how') ?></p>
    <?php endif; ?>
</div>
