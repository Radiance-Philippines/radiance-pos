<?php
/*
 * Step 4, submit: the DR's number, date and instruction (read off the photo, to check), what it comes to, and what is
 * still to fix before it can go to an approver (each with a link to its line). Submit sends it for approval: someone
 * who did not upload or change it approves it, and only then does the stock move. The owner or an admin can instead
 * keep a past DR as historical (no stock, no approval) for the Investigation's checks. Attaching a DR to a receiving
 * made by hand (#205, $attach): its number and date (and lines typed adding up) are all it needs, and Attach saves it
 * on that receiving, moving no stock.
 */
use Radiance\Lang;

$rpos_problems = $attach !== null ? Draft_rules::attach_problems($checks['problems']) : $checks['problems'];
$rpos_warn = array_values(array_filter($lines, static fn (array $l): bool => in_array('price', $l['calc']['flags'], true)));
?>
<section class="rpos-drafts-card">
    <h2><?php echo rpos_icon($attach !== null ? 'paperclip' : 'send'); ?><?php echo rpos_t($attach !== null ? 'rpos_drafts_step_attach' : 'rpos_drafts_step_submit'); ?></h2>
    <p class="rpos-drafts-help"><?php echo rpos_t($attach !== null ? 'rpos_drafts_attach_help' : 'rpos_drafts_submit_help', $attach !== null ? 'RECV ' . (int) $attach['receiving_id'] : ''); ?></p>
    <form method="post" class="rpos-drafts-form" action="<?php echo rpos_e(rpos_url('receiving_drafts/header/' . $rpos_id)); ?>">
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="step" value="submit">
        <button type="submit" name="go" value="" class="rpos-drafts-default" tabindex="-1" aria-hidden="true"><?php echo rpos_icon('save'); ?><?php echo rpos_t('rpos_drafts_save'); ?></button>
        <div class="rpos-drafts-fields">
            <label class="rpos-drafts-field"><span><?php echo rpos_t('rpos_drafts_dr_no'); ?></span>
                <input type="text" name="dr_no" class="tw-input" maxlength="<?php echo Draft_rules::MAX_DR_NO; ?>" value="<?php echo rpos_e((string) $draft['dr_no']); ?>" autocapitalize="characters">
            </label>
            <label class="rpos-drafts-field"><span><?php echo rpos_t('rpos_drafts_dr_date'); ?></span>
                <input type="date" name="dr_date" class="tw-input" value="<?php echo rpos_e((string) $draft['dr_date']); ?>" max="<?php echo date('Y-m-d', strtotime('+7 days')); ?>">
            </label>
            <label class="rpos-drafts-field rpos-drafts-field-wide"><span><?php echo rpos_t('rpos_drafts_instruction'); ?></span>
                <input type="text" name="instruction" class="tw-input" maxlength="<?php echo Draft_rules::MAX_TEXT; ?>" value="<?php echo rpos_e((string) $draft['instruction']); ?>">
            </label>
        </div>
        <dl class="rpos-drafts-facts">
            <div><dt><?php echo rpos_t('suppliers_supplier'); ?></dt><dd><?php echo trim((string) $draft['supplier_name']) !== '' ? rpos_e((string) $draft['supplier_name']) : '<span class="rpos-drafts-warn">' . rpos_t('rpos_drafts_no_supplier') . '</span>'; ?> <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'photos')); ?>"><?php echo rpos_t('rpos_drafts_change'); ?></a></dd></div>
            <div><dt><?php echo rpos_t('rpos_drafts_branch'); ?></dt><dd><?php echo rpos_e((string) $draft['location_name']); ?></dd></div>
            <div><dt><?php echo rpos_t('rpos_drafts_lines'); ?></dt><dd><?php echo count($lines); ?></dd></div>
            <div><dt><?php echo rpos_t('rpos_drafts_total'); ?></dt><dd><strong><?php echo rpos_e(Draft_rules::money((int) $checks['total'])); ?></strong></dd></div>
        </dl>

        <?php if ($rpos_problems !== []) : ?>
        <div class="rpos-drafts-problems" role="alert">
            <h3><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_t('rpos_drafts_not_yet', (string) count($rpos_problems)); ?></h3>
            <ul>
                <?php foreach ($rpos_problems as $rpos_p) : ?>
                <li><?php echo rpos_e(Lang::line($rpos_p['key'], ...$rpos_p['args'])); ?>
                    <?php if (!empty($rpos_p['line_id'])) : ?> <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'check') . '#rpos-line-' . (int) $rpos_p['line_id']); ?>"><?php echo rpos_t('rpos_drafts_fix_it'); ?></a>
                    <?php elseif (!empty($rpos_p['page'])) : ?> <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'check') . '#rpos-page-' . (int) $rpos_p['page']); ?>"><?php echo rpos_t('rpos_drafts_fix_it'); ?></a>
                    <?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php else : ?>
        <p class="rpos-drafts-ready" role="status"><?php echo rpos_icon('ok'); ?><?php echo rpos_t($attach !== null ? 'rpos_drafts_attach_ready' : 'rpos_drafts_ready'); ?></p>
        <?php endif; ?>
        <?php if ($rpos_warn !== []) : ?>
        <p class="rpos-drafts-warn-list"><?php echo rpos_icon('info-sign'); ?><?php echo rpos_t('rpos_drafts_price_warn_n', (string) count($rpos_warn)); ?></p>
        <?php endif; ?>
        <?php if ($attach !== null) : ?>
        <p class="rpos-drafts-help"><?php echo rpos_icon('info-sign'); ?><?php echo rpos_t('rpos_drafts_attach_no_stock'); ?></p>
        <div class="rpos-drafts-pager">
            <button type="submit" name="go" value="back" class="tw-btn tw-btn-default"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_drafts_back'); ?></button>
            <button type="submit" name="go" value="" class="tw-btn tw-btn-default"><?php echo rpos_icon('save'); ?><?php echo rpos_t('rpos_drafts_save'); ?></button>
            <button type="submit" name="go" value="attach" class="tw-btn tw-btn-primary" id="rpos-drafts-attach" data-rpos-drafts-busy="<?php echo rpos_t('rpos_drafts_attaching'); ?>"><?php echo rpos_icon('paperclip'); ?><?php echo rpos_t('rpos_drafts_attach_to_recv', 'RECV ' . (int) $attach['receiving_id']); ?></button>
        </div>
        <?php else : ?>
        <p class="rpos-drafts-help"><?php echo rpos_icon('info-sign'); ?><?php echo rpos_t('rpos_drafts_who_approves'); ?></p>

        <div class="rpos-drafts-pager">
            <button type="submit" name="go" value="back" class="tw-btn tw-btn-default"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_drafts_back'); ?></button>
            <button type="submit" name="go" value="" class="tw-btn tw-btn-default"><?php echo rpos_icon('save'); ?><?php echo rpos_t('rpos_drafts_save'); ?></button>
            <?php if ($can_historical) : ?>
            <button type="submit" name="go" value="historical" class="tw-btn tw-btn-default" data-rpos-drafts-confirm="<?php echo rpos_t('rpos_drafts_historical_confirm'); ?>"><?php echo rpos_icon('book'); ?><?php echo rpos_t('rpos_drafts_historical'); ?></button>
            <?php endif; ?>
            <button type="submit" name="go" value="submit" class="tw-btn tw-btn-primary"<?php echo $rpos_problems !== [] ? ' aria-describedby="rpos-drafts-submit-why"' : ''; ?>><?php echo rpos_icon('send'); ?><?php echo rpos_t('rpos_drafts_submit'); ?></button>
        </div>
        <?php if ($rpos_problems !== []) : ?><p class="rpos-drafts-soft" id="rpos-drafts-submit-why"><?php echo rpos_t('rpos_drafts_submit_after_fix'); ?></p><?php endif; ?>
        <?php endif; ?>
    </form>
</section>
