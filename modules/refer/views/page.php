<?php
/*
 * Refer & earn (#171, modules/refer): Sinag and what it is, then the person's link (Copy, Share, its QR to show a
 * phone), the Referrer badge with the next level, where the ₱500 goes (GCash name and number), their referrals as
 * Radiance has them with the pesos earned and sent, and how it works. rpos-refer.css; rpos-refer.js copies and shares,
 * rpos-qr.js draws the QR.
 * $person (core/Referrals, or null while support views someone without a link), $link, $referrals, $counted, $level,
 * $next (Referrals::next_level), $totals (earned, sent, waiting), $demo, $viewing, $post / $errors (the GCash form
 * sent back), $done (saved | null)
 */
use Radiance\Referrals;

$rpos_peso = static fn (int $n): string => '₱' . number_format($n);
$rpos_has = $post !== [];
$rpos_value = static fn (string $k): string => $rpos_has ? (is_string($post[$k] ?? null) ? $post[$k] : '') : (string) ($person[$k] ?? '');
$rpos_error = static fn (string $k): string => isset($errors[$k]) ? '<p class="rpos-refer-error" id="' . rpos_e($k) . '_error" role="alert">' . rpos_t($errors[$k]) . '</p>' : '';
$rpos_gcash_number = $rpos_has ? $rpos_value('gcash_number') : Referrals::mobile_text((string) ($person['gcash_number'] ?? ''));
$rpos_date = static function (?string $at): string {
    $d = is_string($at) ? DateTimeImmutable::createFromFormat('!Y-m-d', substr($at, 0, 10)) : false;

    return $d !== false ? $d->format(str_replace(':s', '', \Radiance\AppConfig::get('dateformat', 'm/d/Y'))) : '';
};
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-refer.css')); ?>">
<script src="<?php echo rpos_asset('js/lib/qrcode.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-qr.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-refer.js'); ?>" defer></script>
<div class="rpos-refer" data-rpos-refer>
    <header class="rpos-refer-head">
        <div class="rpos-refer-sun" aria-hidden="true"><?php $rpos_sinag = ['id' => 'rpos-refer-sinag', 'face' => 'success', 'size' => 72]; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></div>
        <div>
            <h1 class="rpos-refer-title"><?php echo rpos_t('rpos_refer_title'); ?></h1>
            <p class="rpos-refer-lead"><?php echo rpos_t('rpos_refer_lead', $rpos_peso(Referrals::AMOUNT)); ?></p>
        </div>
    </header>

    <?php if ($done === 'saved') : ?>
    <p class="rpos-refer-done" role="status"><?php echo rpos_t('rpos_refer_gcash_saved'); ?></p>
    <?php endif; ?>
    <?php if (isset($errors['_'])) : ?>
    <p class="rpos-refer-done is-error" role="alert"><?php echo rpos_t($errors['_']); ?></p>
    <?php endif; ?>
    <?php if ($demo) : ?>
    <p class="rpos-note" data-rpos-refer-demo><?php echo rpos_t('rpos_refer_demo'); ?></p>
    <?php endif; ?>

    <div class="rpos-refer-grid">
        <section class="rpos-refer-card rpos-refer-link" aria-labelledby="rpos-refer-link-title">
            <h2 id="rpos-refer-link-title"><?php echo rpos_t('rpos_refer_your_link'); ?></h2>
            <?php if ($link === null) : ?>
            <p class="rpos-refer-muted"><?php echo rpos_t('rpos_refer_no_link_yet'); ?></p>
            <?php else : ?>
            <p class="rpos-refer-muted"><?php echo rpos_t('rpos_refer_link_help'); ?></p>
            <div class="rpos-refer-url">
                <label class="tw-sr-only" for="rpos-refer-url"><?php echo rpos_t('rpos_refer_your_link'); ?></label>
                <input type="text" id="rpos-refer-url" class="tw-input" value="<?php echo rpos_e($link); ?>" readonly data-rpos-refer-url>
            </div>
            <p class="rpos-refer-code"><?php echo rpos_t('rpos_refer_code'); ?> <b data-rpos-refer-code><?php echo rpos_e((string) $person['code']); ?></b></p>
            <div class="rpos-refer-actions">
                <button type="button" class="tw-btn tw-btn-primary" data-rpos-refer-copy data-rpos-refer-copied="<?php echo rpos_t('rpos_refer_copied'); ?>"><span class="glyphicon glyphicon-duplicate" aria-hidden="true"></span> <?php echo rpos_t('rpos_refer_copy'); ?></button>
                <button type="button" class="tw-btn tw-btn-default" data-rpos-refer-share data-rpos-refer-share-text="<?php echo rpos_t('rpos_refer_share_text', $rpos_peso(Referrals::AMOUNT)); ?>" hidden><span class="glyphicon glyphicon-share-alt" aria-hidden="true"></span> <?php echo rpos_t('rpos_refer_share'); ?></button>
                <a class="tw-btn tw-btn-default" href="https://www.facebook.com/sharer/sharer.php?u=<?php echo rawurlencode($link); ?>" target="_blank" rel="noopener"><span class="glyphicon glyphicon-new-window" aria-hidden="true"></span> <?php echo rpos_t('rpos_refer_facebook'); ?></a>
            </div>
            <figure class="rpos-refer-qr">
                <div class="rpos-refer-qr-box" data-rpos-qr="<?php echo rpos_e($link); ?>" role="img" aria-label="<?php echo rpos_t('rpos_refer_qr_label'); ?>"></div>
                <figcaption><?php echo rpos_t('rpos_refer_qr_help'); ?></figcaption>
            </figure>
            <?php endif; ?>
        </section>

        <section class="rpos-refer-card rpos-refer-level" aria-labelledby="rpos-refer-level-title">
            <h2 id="rpos-refer-level-title"><?php echo rpos_t('rpos_refer_badge_title'); ?></h2>
            <div class="rpos-refer-levels">
                <?php foreach (Referrals::LEVELS as $rpos_level => $rpos_need) : ?>
                <div class="rpos-refer-level-step<?php echo $counted >= $rpos_need ? ' is-earned' : ''; ?>">
                    <?php $rpos_badge_level = $rpos_level; $rpos_badge_small = false; $rpos_badge_dim = $counted < $rpos_need; require __DIR__ . '/badge.php'; ?>
                    <span class="rpos-refer-level-need"><?php echo rpos_t($rpos_need === 1 ? 'rpos_refer_level_need_one' : 'rpos_refer_level_need', (string) $rpos_need); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <p class="rpos-refer-next">
                <?php if ($next === null) : ?>
                    <?php echo rpos_t('rpos_refer_level_top'); ?>
                <?php elseif ($level === null) : ?>
                    <?php echo rpos_t('rpos_refer_level_first'); ?>
                <?php else : ?>
                    <?php echo rpos_t($next['to_go'] === 1 ? 'rpos_refer_level_to_go_one' : 'rpos_refer_level_to_go', (string) $next['to_go'], \Radiance\Lang::line('rpos_refer_level_' . $next['level'])); ?>
                <?php endif; ?>
            </p>
            <?php if ($next !== null) : ?>
            <div class="rpos-refer-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo (int) $next['need']; ?>" aria-valuenow="<?php echo (int) $counted; ?>" aria-label="<?php echo rpos_t('rpos_refer_level_' . $next['level']); ?>"><span style="width: <?php echo (int) round(100 * $counted / max(1, $next['need'])); ?>%"></span></div>
            <?php endif; ?>
        </section>

        <section class="rpos-refer-card rpos-refer-gcash" aria-labelledby="rpos-refer-gcash-title">
            <h2 id="rpos-refer-gcash-title"><?php echo rpos_t('rpos_refer_gcash_title', $rpos_peso(Referrals::AMOUNT)); ?></h2>
            <p class="rpos-refer-muted"><?php echo rpos_t('rpos_refer_gcash_help'); ?></p>
            <form method="post" action="<?php echo rpos_e(rpos_url('refer/gcash')); ?>" class="rpos-refer-form" novalidate data-rpos-refer-gcash>
                <?php echo rpos_csrf_field(); ?>
                <div class="rpos-refer-field<?php echo isset($errors['gcash_name']) ? ' has-error' : ''; ?>">
                    <label class="required" for="gcash_name"><?php echo rpos_t('rpos_refer_gcash_name'); ?></label>
                    <input type="text" id="gcash_name" name="gcash_name" class="tw-input" maxlength="80" autocomplete="name" value="<?php echo rpos_e($rpos_value('gcash_name')); ?>"<?php echo $demo || $viewing ? ' disabled' : ''; ?> aria-describedby="gcash_name_help<?php echo isset($errors['gcash_name']) ? ' gcash_name_error' : ''; ?>">
                    <p class="rpos-refer-help" id="gcash_name_help"><?php echo rpos_t('rpos_refer_gcash_name_help'); ?></p>
                    <?php echo $rpos_error('gcash_name'); ?>
                </div>
                <div class="rpos-refer-field<?php echo isset($errors['gcash_number']) ? ' has-error' : ''; ?>">
                    <label class="required" for="gcash_number"><?php echo rpos_t('rpos_refer_gcash_number'); ?></label>
                    <input type="tel" id="gcash_number" name="gcash_number" class="tw-input" maxlength="20" inputmode="tel" autocomplete="tel" placeholder="0917 123 4567" value="<?php echo rpos_e($rpos_gcash_number); ?>"<?php echo $demo || $viewing ? ' disabled' : ''; ?> aria-describedby="gcash_number_help<?php echo isset($errors['gcash_number']) ? ' gcash_number_error' : ''; ?>">
                    <p class="rpos-refer-help" id="gcash_number_help"><?php echo rpos_t('rpos_refer_gcash_number_help'); ?></p>
                    <?php echo $rpos_error('gcash_number'); ?>
                </div>
                <?php if (!$demo && !$viewing) : ?>
                <button type="submit" class="tw-btn tw-btn-primary"><span class="glyphicon glyphicon-save" aria-hidden="true"></span> <?php echo rpos_t('rpos_refer_gcash_save'); ?></button>
                <?php endif; ?>
            </form>
        </section>

        <section class="rpos-refer-card rpos-refer-mine" aria-labelledby="rpos-refer-mine-title">
            <h2 id="rpos-refer-mine-title"><?php echo rpos_t('rpos_refer_mine_title'); ?></h2>
            <dl class="rpos-refer-totals">
                <div><dt><?php echo rpos_t('rpos_refer_earned'); ?></dt><dd data-rpos-refer-earned><?php echo rpos_e($rpos_peso($totals['earned'])); ?></dd></div>
                <div><dt><?php echo rpos_t('rpos_refer_sent'); ?></dt><dd><?php echo rpos_e($rpos_peso($totals['sent'])); ?></dd></div>
                <div><dt><?php echo rpos_t('rpos_refer_waiting'); ?></dt><dd><?php echo rpos_e($rpos_peso($totals['waiting'])); ?></dd></div>
            </dl>
            <?php if ($referrals === []) : ?>
            <p class="rpos-refer-muted" data-rpos-refer-none><?php echo rpos_t('rpos_refer_mine_none'); ?></p>
            <?php else : ?>
            <ul class="rpos-refer-list">
                <?php foreach ($referrals as $rpos_r) : ?>
                <?php $rpos_s = (string) $rpos_r['status']; ?>
                <li data-rpos-refer-row="<?php echo rpos_e($rpos_s); ?>">
                    <span class="rpos-refer-shop">
                        <b><?php echo rpos_e((string) ($rpos_r['business'] ?? '')); ?></b>
                        <small><?php echo rpos_e(trim((string) ($rpos_r['city'] ?? '') . ' · ' . $rpos_date($rpos_r['at'] ?? null), ' ·')); ?></small>
                    </span>
                    <span class="rpos-refer-status is-<?php echo rpos_e($rpos_s); ?>"><?php echo rpos_t('rpos_refer_status_' . $rpos_s); ?></span>
                    <?php if ($rpos_s === 'paid') : ?>
                    <small class="rpos-refer-paid"><?php echo rpos_t('rpos_refer_paid_on', $rpos_date($rpos_r['paid_at'] ?? null), (string) ($rpos_r['reference'] ?? '')); ?></small>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>
    </div>

    <section class="rpos-refer-how" aria-labelledby="rpos-refer-how-title">
        <h2 id="rpos-refer-how-title"><?php echo rpos_t('rpos_refer_how_title'); ?></h2>
        <ol>
            <li><?php echo rpos_t('rpos_refer_how_1'); ?></li>
            <li><?php echo rpos_t('rpos_refer_how_2'); ?></li>
            <li><?php echo rpos_t('rpos_refer_how_3', $rpos_peso(Referrals::AMOUNT)); ?></li>
        </ol>
        <p class="rpos-refer-terms"><?php echo rpos_t('rpos_refer_terms'); ?></p>
    </section>
</div>
