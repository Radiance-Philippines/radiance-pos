<?php
/*
 * The exam's result (#162): the score; passed, the badge and its certificate; not yet, when the next try opens and the
 * tutorials of the questions missed. $role, $score, $asked, $passed, $again, $next_try, $person_id.
 */
$rpos_role_name = \Radiance\Lang::line('rpos_cert_role_' . $role);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-cert.css')); ?>">
<div class="rpos-cert rpos-cert-result<?php echo $passed ? ' is-passed' : ''; ?>">
    <?php $rpos_badge_role = $role; $rpos_badge_small = false; require __DIR__ . '/badge.php'; ?>
    <h1><?php echo rpos_t('rpos_cert_score', (string) $score, (string) $asked); ?></h1>
    <?php if ($passed) : ?>
        <p class="rpos-cert-result-words"><?php echo rpos_t('rpos_cert_passed', $rpos_role_name); ?></p>
        <p><a class="tw-btn tw-btn-primary" href="<?php echo rpos_e(rpos_url('certification/certificate/' . (int) $person_id . '/' . $role)); ?>" target="_blank" rel="noopener"><?php echo rpos_icon('print'); ?><?php echo rpos_t('rpos_cert_print'); ?></a></p>
    <?php else : ?>
        <p class="rpos-cert-result-words"><?php echo rpos_t('rpos_cert_failed', date('g:i A', strtotime($next_try) ?: time())); ?></p>
        <?php if ($again !== []) : ?>
        <p><?php echo rpos_t('rpos_cert_again'); ?></p>
        <ul class="rpos-cert-list">
            <?php foreach ($again as $rpos_id) : if (!isset(\Radiance\Tutorials::ALL[$rpos_id])) { continue; } ?>
            <li><span class="rpos-cert-check" aria-hidden="true">▶</span><?php echo Table_list::dialog_link(rpos_url('tutorials/show/' . $rpos_id), \Radiance\Lang::line(\Radiance\Tutorials::key($rpos_id) . '_title'), rpos_t(\Radiance\Tutorials::key($rpos_id) . '_title'), [], 'a', 'modal-dlg'); ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    <?php endif; ?>
    <p><a href="<?php echo rpos_e(rpos_url('certification')); ?>">← <?php echo rpos_t('rpos_cert_back'); ?></a></p>
</div>
