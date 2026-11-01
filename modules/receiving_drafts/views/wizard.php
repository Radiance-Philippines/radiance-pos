<?php
/*
 * Upload DR in steps (#196; owner rule: never one long page, one step at a time with Back / Next and a rail of the
 * steps): 1 the photos (and the branch and supplier), 2 the lines read off them, 3 the check against the goods,
 * 4 submit for approval. A step not reached yet (no draft) is shown but not a link. The whole width of the screen;
 * the rail sits above the step on a phone. Attach its DR (#205, $attach: the receiving made by hand it is for) is the
 * same steps, the lines optional, the last one saving it on the receiving (no stock moves).
 * $draft (null before step 1 is saved), $step, $pages, $lines, $checks, $suppliers, $locations, $suggestions,
 * $can_historical, $demo, $ocr_base, $attach, $flash
 */
$rpos_id = $draft !== null ? (int) $draft['draft_id'] : 0;
$rpos_n = array_search($step, Receiving_drafts::STEPS, true);
$rpos_recv = $attach !== null ? 'RECV ' . (int) $attach['receiving_id'] : '';
$rpos_step_word = static fn (string $s): string => $attach !== null && $s === 'submit' ? 'rpos_drafts_step_attach' : 'rpos_drafts_step_' . $s;
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-drafts.css')); ?>">
<script src="<?php echo rpos_e(rpos_asset('js/rpos-drafts.js')); ?>" defer></script>
<div class="rpos-drafts" data-rpos-drafts>
    <header class="rpos-drafts-head">
        <?php echo rpos_module_icon('receivings', '', 'rpos-drafts-icon'); ?>
        <div class="rpos-drafts-head-words">
            <?php if ($attach !== null) : ?>
            <h1 class="rpos-drafts-title"><?php echo rpos_t('rpos_drafts_attach_title', $rpos_recv); ?><?php if ($draft !== null) : ?> <small class="rpos-drafts-soft"><?php echo rpos_e(Draft_store::label($draft)); ?></small><?php endif; ?></h1>
            <p class="rpos-drafts-lead"><?php echo rpos_t('rpos_drafts_attach_lead'); ?></p>
            <?php else : ?>
            <h1 class="rpos-drafts-title"><?php echo rpos_t('rpos_drafts_upload'); ?><?php if ($draft !== null) : ?> <small class="rpos-drafts-soft"><?php echo rpos_e(Draft_store::label($draft)); ?></small><?php endif; ?></h1>
            <p class="rpos-drafts-lead"><?php echo rpos_t('rpos_drafts_upload_lead'); ?></p>
            <?php endif; ?>
        </div>
        <div class="rpos-drafts-head-actions">
            <?php if ($attach !== null) : ?>
            <a href="<?php echo rpos_e(rpos_url('receivings/receipt/' . (int) $attach['receiving_id'])); ?>" class="tw-btn tw-btn-default"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_drafts_attach_back', $rpos_recv); ?></a>
            <?php else : ?>
            <a href="<?php echo rpos_e(rpos_url('receiving_drafts')); ?>" class="tw-btn tw-btn-default"><?php echo rpos_icon('inbox'); ?><?php echo rpos_t('rpos_drafts_title'); ?></a>
            <?php endif; ?>
        </div>
    </header>

    <?php require __DIR__ . '/flash.php'; ?>

    <div class="rpos-drafts-steps">
        <nav class="rpos-drafts-rail" aria-label="<?php echo rpos_t('rpos_drafts_steps'); ?>">
            <p class="rpos-drafts-rail-head"><?php echo rpos_t('rpos_drafts_step_of', (string) ($rpos_n + 1), (string) count(Receiving_drafts::STEPS)); ?></p>
            <ol>
                <?php foreach (Receiving_drafts::STEPS as $rpos_i => $rpos_s) : ?>
                <li class="<?php echo $rpos_s === $step ? 'is-on' : ($rpos_i < $rpos_n ? 'is-done' : ''); ?>">
                    <?php if ($rpos_id > 0 && $rpos_s !== $step) : ?>
                    <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, $rpos_s)); ?>"><span class="rpos-drafts-rail-n" aria-hidden="true"><?php echo $rpos_i + 1; ?></span><span><?php echo rpos_t($rpos_step_word($rpos_s)); ?></span></a>
                    <?php else : ?>
                    <span class="rpos-drafts-rail-item"<?php echo $rpos_s === $step ? ' aria-current="step"' : ''; ?>><span class="rpos-drafts-rail-n" aria-hidden="true"><?php echo $rpos_i + 1; ?></span><span><?php echo rpos_t($rpos_step_word($rpos_s)); ?></span></span>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ol>
        </nav>
        <div class="rpos-drafts-stage">
            <?php require __DIR__ . '/step_' . $step . '.php'; ?>
        </div>
    </div>
</div>
