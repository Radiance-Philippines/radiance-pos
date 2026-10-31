<?php
/*
 * The exam (#162): 10 questions as drawn (Certification::start), each with its choices in the drawn order, in the
 * person's language; one answer each, then Submit. $role, $attempt, $paper: list of [question, order], $lang: tl | en.
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-cert.css')); ?>">
<form class="rpos-cert rpos-cert-exam" method="post" action="<?php echo rpos_e(rpos_url('certification/submit/' . (int) $attempt)); ?>">
    <input type="hidden" name="csrf_token" value="<?php echo rpos_e(rpos_csrf_token()); ?>">
    <header class="rpos-cert-head">
        <?php $rpos_badge_role = $role; $rpos_badge_small = false; require __DIR__ . '/badge.php'; ?>
        <h1><?php echo rpos_t('rpos_cert_exam_title', \Radiance\Lang::line('rpos_cert_role_' . $role)); ?></h1>
        <p><?php echo rpos_t('rpos_cert_exam_lead'); ?></p>
    </header>
    <ol class="rpos-cert-questions">
        <?php foreach ($paper as $rpos_n => [$rpos_q, $rpos_order]) : $rpos_words = $rpos_q[$lang] ?? $rpos_q['en']; ?>
        <li class="rpos-cert-question">
            <fieldset>
                <legend><?php echo rpos_e((string) $rpos_words['q']); ?></legend>
                <?php foreach ($rpos_order as $rpos_shown => $rpos_choice) : ?>
                <label class="rpos-cert-choice">
                    <input type="radio" name="answer[<?php echo rpos_e((string) $rpos_q['id']); ?>]" value="<?php echo (int) $rpos_shown; ?>" required>
                    <span><?php echo rpos_e((string) ($rpos_words['choices'][$rpos_choice] ?? '')); ?></span>
                </label>
                <?php endforeach; ?>
            </fieldset>
        </li>
        <?php endforeach; ?>
    </ol>
    <p class="rpos-cert-submit"><button type="submit" class="tw-btn tw-btn-primary"><?php echo rpos_icon('ok'); ?><?php echo rpos_t('rpos_cert_exam_submit'); ?></button></p>
</form>
