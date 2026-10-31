<?php
/*
 * Certified Radiance (#162): the person's roles, each with its tutorials (watched to the end or not, each opening in
 * the slide-over), how far along, and the exam (or when it opens again, or the badge earned and its certificate).
 * $roles: role => Certification::status, $watched: id => when, $person_id, $viewing, $flash.
 */
\Radiance\Lang::load('rpos_tutorials');
$rpos_date = static fn (string $at): string => date(\Radiance\AppConfig::get('dateformat', 'm/d/Y'), strtotime($at) ?: time());
$rpos_time = static fn (string $at): string => date('g:i A', strtotime($at) ?: time());
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-cert.css')); ?>">
<div class="rpos-cert">
    <header class="rpos-cert-head">
        <h1><?php echo rpos_t('rpos_cert_title'); ?></h1>
        <p><?php echo rpos_t('rpos_cert_lead'); ?></p>
    </header>
    <?php if (!empty($flash)) : ?><p class="tw-alert tw-alert-info" role="status"><?php echo rpos_e($flash); ?></p><?php endif; ?>
    <?php if ($viewing) : ?><p class="tw-alert tw-alert-warning" role="status"><?php echo rpos_t('rpos_cert_viewing'); ?></p><?php endif; ?>
    <?php if ($roles === []) : ?><p class="rpos-cert-none"><?php echo rpos_t('rpos_cert_none'); ?></p><?php endif; ?>
    <div class="rpos-cert-roles">
    <?php foreach ($roles as $rpos_role => $s) : ?>
        <section class="rpos-cert-role<?php echo $s['certified'] !== null ? ' is-certified' : ''; ?>" aria-labelledby="rpos-cert-<?php echo rpos_e($rpos_role); ?>">
            <header class="rpos-cert-role-head">
                <?php $rpos_badge_role = $rpos_role; $rpos_badge_small = false; require __DIR__ . '/badge.php'; ?>
                <h2 id="rpos-cert-<?php echo rpos_e($rpos_role); ?>" class="tw-sr-only"><?php echo rpos_t('rpos_cert_badge', \Radiance\Lang::line('rpos_cert_role_' . $rpos_role)); ?></h2>
            </header>
            <div class="rpos-cert-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo (int) $s['total']; ?>" aria-valuenow="<?php echo (int) $s['done']; ?>">
                <span style="width: <?php echo $s['total'] > 0 ? round(100 * $s['done'] / $s['total']) : 0; ?>%"></span>
            </div>
            <p class="rpos-cert-count"><?php echo rpos_t('rpos_cert_progress', (string) $s['done'], (string) $s['total']); ?></p>
            <ul class="rpos-cert-list">
                <?php foreach ($s['required'] as $rpos_id) : $rpos_done = isset($watched[$rpos_id]); ?>
                <li class="<?php echo $rpos_done ? 'is-done' : ''; ?>">
                    <span class="rpos-cert-check" aria-hidden="true"><?php echo $rpos_done ? '✓' : '▶'; ?></span>
                    <?php echo Table_list::dialog_link(rpos_url('tutorials/show/' . $rpos_id), \Radiance\Lang::line(\Radiance\Tutorials::key($rpos_id) . '_title'), rpos_t(\Radiance\Tutorials::key($rpos_id) . '_title'), [], 'a', 'modal-dlg'); ?>
                    <span class="rpos-cert-state"><?php echo rpos_t($rpos_done ? 'rpos_cert_watched' : 'rpos_cert_to_watch'); ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
            <div class="rpos-cert-foot">
                <?php if ($s['certified'] !== null) : ?>
                    <span class="rpos-cert-earned"><?php echo rpos_t('rpos_cert_earned', $rpos_date($s['certified']['earned_at'])); ?></span>
                    <a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e(rpos_url('certification/certificate/' . (int) $person_id . '/' . $rpos_role)); ?>" target="_blank" rel="noopener"><?php echo rpos_icon('print'); ?><?php echo rpos_t('rpos_cert_print'); ?></a>
                <?php elseif ($s['open_attempt'] !== null) : ?>
                    <a class="tw-btn tw-btn-primary tw-btn-sm" href="<?php echo rpos_e(rpos_url('certification/exam/' . $rpos_role)); ?>"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_cert_continue'); ?></a>
                <?php elseif ($s['next_try'] !== null) : ?>
                    <span class="rpos-cert-wait"><?php echo rpos_t('rpos_cert_try_at', $rpos_time($s['next_try'])); ?></span>
                <?php elseif ($s['can_take'] && !$viewing) : ?>
                    <a class="tw-btn tw-btn-primary tw-btn-sm" href="<?php echo rpos_e(rpos_url('certification/exam/' . $rpos_role)); ?>"><?php echo rpos_icon('play'); ?><?php echo rpos_t('rpos_cert_take'); ?></a>
                <?php else : ?>
                    <span class="rpos-cert-wait"><?php echo rpos_t('rpos_cert_watch_all', (string) $s['total']); ?></span>
                <?php endif; ?>
            </div>
        </section>
    <?php endforeach; ?>
    </div>
</div>
