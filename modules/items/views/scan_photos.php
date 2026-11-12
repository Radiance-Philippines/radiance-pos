<?php
/*
 * The item form's "Photos for the scan" (#337, step A #338; owner's dialog, 2026-11-12: "Photo section muna sa item
 * form"), under the form (views/form.php draws it with one line, outside <form>: each slot posts on its own). One slot
 * per side (Item_scan_photos::KINDS), each with its photo or an empty frame, "Take photo" (the tablet's back camera; a
 * PC picks a file) and, once there is one, "Retake" and "Remove". "Other side" holds up to OTHER_MAX, one empty slot after
 * them. A photo is shrunk in the browser before it goes (js/rpos-scan-photos.js) and written again on the server.
 * States: a new item (saved first), the demo shop (read-only: it takes no uploads), offline (the buttons wait), saving,
 * slow, a refused photo (what to fix, nothing kept), not sent (the internet). Reads $item_id, $photos, $demo, $error.
 */
$L = static fn (string $key, string ...$args): string => \Radiance\Lang::line($key, ...$args);
$rpos_by_kind = [];
foreach ($photos as $rpos_p) {
    $rpos_by_kind[$rpos_p['kind']][] = $rpos_p;
}
$rpos_slots = [];
foreach (Item_scan_photos::KINDS as $rpos_kind => $rpos_icon) {
    if ($rpos_kind === 'other') {
        foreach ($rpos_by_kind['other'] ?? [] as $rpos_p) {
            $rpos_slots[] = [$rpos_kind, $rpos_icon, $rpos_p];
        }
        if (count($rpos_by_kind['other'] ?? []) < Item_scan_photos::OTHER_MAX) {
            $rpos_slots[] = [$rpos_kind, $rpos_icon, null];
        }
        continue;
    }
    $rpos_slots[] = [$rpos_kind, $rpos_icon, $rpos_by_kind[$rpos_kind][0] ?? null];
}
$rpos_live = $item_id !== null && !$demo;
?>
<section id="rpos_scan_photos" class="rpos-scanph" aria-labelledby="rpos_scan_photos_title" data-rpos-scan-photos
    data-rpos-scan-sending="<?= rpos_t('rpos_items_scan_sending') ?>" data-rpos-scan-slow="<?= rpos_t('rpos_items_scan_slow') ?>" data-rpos-scan-failed="<?= rpos_t('rpos_items_scan_send_failed') ?>">
    <link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-scan-photos.css')) ?>">
    <div class="rpos-scanph-head">
        <h3 class="rpos-scanph-title" id="rpos_scan_photos_title"><?= rpos_icon('camera') ?><?= rpos_t('rpos_items_scan_title') ?></h3>
        <?php if ($item_id !== null) : ?>
        <span class="rpos-scanph-count" data-rpos-scan-count><?= rpos_t('rpos_items_scan_count', (string) count($photos)) ?></span>
        <?php endif; ?>
    </div>
    <p class="rpos-scanph-help"><?= rpos_t('rpos_items_scan_help') ?></p>

    <?php if ($item_id === null) : ?>
    <p class="rpos-scanph-note" data-rpos-scan-state="new"><?= rpos_icon('save') ?><?= rpos_t('rpos_items_scan_save_first') ?></p>
    <?php else : ?>
        <?php if ($demo) : ?>
    <p class="rpos-scanph-note" data-rpos-scan-state="demo"><?= rpos_icon('lock') ?><?= rpos_t('rpos_items_scan_demo') ?></p>
        <?php else : ?>
    <p class="rpos-scanph-tip"><?= rpos_icon('info-sign') ?><?= rpos_t('rpos_items_scan_tip') ?></p>
        <?php endif; ?>
    <p class="rpos-scanph-note rpos-scanph-offline" data-rpos-scan-offline hidden><?= rpos_icon('wifi-off') ?><?= rpos_t('rpos_items_scan_offline') ?></p>
    <p class="rpos-scanph-error" role="alert" data-rpos-scan-error<?= $error === '' ? ' hidden' : '' ?>><?= rpos_icon('circle-alert') ?><span data-rpos-scan-error-text><?= rpos_e($error) ?></span></p>
        <?php if ($photos === [] && !$demo) : ?>
    <p class="rpos-scanph-empty" data-rpos-scan-state="empty"><?= rpos_t('rpos_items_scan_empty') ?></p>
        <?php endif; ?>

    <ul class="rpos-scanph-slots">
        <?php foreach ($rpos_slots as [$rpos_kind, $rpos_icon, $rpos_photo]) : ?>
            <?php $rpos_label = $L('rpos_items_scan_kind_' . $rpos_kind); ?>
        <li class="rpos-scanph-slot<?= $rpos_photo !== null ? ' is-filled' : '' ?>" data-rpos-scan-slot="<?= rpos_e($rpos_kind) ?>">
            <div class="rpos-scanph-frame">
                <?php if ($rpos_photo !== null) : ?>
                <img src="<?= rpos_e(rpos_url('items/scan_photo/' . (int) $rpos_photo['photo_id'])) ?>" alt="<?= rpos_e($L('rpos_items_scan_photo_of', $rpos_label)) ?>"
                    width="<?= (int) $rpos_photo['width'] ?>" height="<?= (int) $rpos_photo['height'] ?>" loading="lazy" decoding="async" data-rpos-skeleton="box">
                <?php else : ?>
                <span class="glyphicon glyphicon-<?= rpos_e($rpos_icon) ?> rpos-scanph-placeholder" aria-hidden="true"></span>
                <?php endif; ?>
                <span class="rpos-scanph-busy" aria-hidden="true"><span class="glyphicon glyphicon-refresh-cw"></span></span>
            </div>
            <span class="rpos-scanph-label"><?= rpos_icon($rpos_icon) ?><?= rpos_e($rpos_label) ?></span>
            <span class="rpos-scanph-status" role="status" data-rpos-scan-status></span>
            <?php if ($rpos_live) : ?>
            <div class="rpos-scanph-actions">
                <form action="<?= rpos_e(rpos_url('items/scan_photo_add/' . (int) $item_id)) ?>" method="post" enctype="multipart/form-data"
                    hx-post="<?= rpos_e(rpos_url('items/scan_photo_add/' . (int) $item_id)) ?>" hx-encoding="multipart/form-data" hx-trigger="rpos-scan-photo-ready"
                    hx-target="#rpos_scan_photos" hx-swap="outerHTML" hx-sync="#rpos_scan_photos:queue all" data-rpos-scan-form>
                    <?= rpos_csrf_field() ?>
                    <input type="hidden" name="kind" value="<?= rpos_e($rpos_kind) ?>">
                    <label class="tw-btn tw-btn-sm tw-btn-default rpos-scanph-take">
                        <?= rpos_icon($rpos_photo !== null ? 'rotate-ccw' : 'camera') ?><?= rpos_t($rpos_photo !== null ? 'rpos_items_scan_retake' : 'rpos_items_scan_take') ?>
                        <input type="file" name="photo" accept="image/*" capture="environment" class="rpos-scanph-input" aria-label="<?= rpos_e($L($rpos_photo !== null ? 'rpos_items_scan_retake' : 'rpos_items_scan_take') . ': ' . $rpos_label) ?>" data-rpos-scan-input>
                    </label>
                </form>
                <?php if ($rpos_photo !== null) : ?>
                <button type="button" class="tw-btn tw-btn-sm tw-btn-default rpos-scanph-remove" aria-label="<?= rpos_e($L('rpos_items_scan_remove') . ': ' . $rpos_label) ?>"
                    hx-post="<?= rpos_e(rpos_url('items/scan_photo_remove/' . (int) $rpos_photo['photo_id'])) ?>" hx-target="#rpos_scan_photos" hx-swap="outerHTML" hx-sync="#rpos_scan_photos:queue all"><?= rpos_icon('trash') ?><?= rpos_t('rpos_items_scan_remove') ?></button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <script src="<?= rpos_e(rpos_asset('js/rpos-scan-photos.js')) ?>" defer></script>
</section>
