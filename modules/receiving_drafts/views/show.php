<?php
/*
 * One receiving draft (#195, Receiving_drafts::show): its status, the DR's facts, who uploaded, changed, submitted
 * and approved or rejected it; for an approver who did not upload or change it, Approve (the stock moves, through the
 * receiving engine) and Reject (with the reason, nothing moves). Then its pages with their totals checked and every
 * line as it will be received. The whole width of the screen; the lines scroll sideways on a phone. The receivings it
 * stands behind (#205, Dr_links: the one its approval made, the one it was attached to, the past ones it was loaded
 * for) open from its head.
 * $draft, $pages, $lines, $checks, $can_approve, $refusal, $can_edit, $me, $receivings, $flash
 */
use Radiance\Lang;

$rpos_id = (int) $draft['draft_id'];
$rpos_status = (string) $draft['status'];
$rpos_when = static fn (string $t): string => $t !== '' ? date('M j, Y g:i A', (int) strtotime($t)) : '';
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-drafts.css')); ?>">
<script src="<?php echo rpos_e(rpos_asset('js/rpos-drafts.js')); ?>" defer></script>
<div class="rpos-drafts">
    <header class="rpos-drafts-head">
        <?php echo rpos_module_icon('receivings', '', 'rpos-drafts-icon'); ?>
        <div class="rpos-drafts-head-words">
            <h1 class="rpos-drafts-title"><?php echo rpos_e(Draft_store::label($draft)); ?> <?php require __DIR__ . '/status.php'; ?></h1>
            <p class="rpos-drafts-lead"><?php echo rpos_t('rpos_drafts_status_help_' . $rpos_status); ?></p>
        </div>
        <div class="rpos-drafts-head-actions">
            <a href="<?php echo rpos_e(rpos_url('receiving_drafts') . '?tab=' . $rpos_status); ?>" class="tw-btn tw-btn-default"><?php echo rpos_icon('inbox'); ?><?php echo rpos_t('rpos_drafts_title'); ?></a>
            <?php if ($rpos_status === 'draft' && $can_edit) : ?>
            <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'check')); ?>" class="tw-btn tw-btn-primary"><?php echo rpos_icon('pencil'); ?><?php echo rpos_t('rpos_drafts_continue'); ?></a>
            <?php endif; ?>
            <?php foreach (array_values(array_unique(array_merge((int) $draft['receiving_id'] > 0 ? [(int) $draft['receiving_id']] : [], $receivings ?? []))) as $rpos_rid) : ?>
            <a href="<?php echo rpos_e(rpos_url('receivings/receipt/' . $rpos_rid)); ?>" class="tw-btn tw-btn-default"><?php echo rpos_icon('file'); ?>RECV <?php echo (int) $rpos_rid; ?></a>
            <?php endforeach; ?>
        </div>
    </header>

    <?php require __DIR__ . '/flash.php'; ?>

    <section class="rpos-drafts-card">
        <dl class="rpos-drafts-facts">
            <div><dt><?php echo rpos_t('suppliers_supplier'); ?></dt><dd><?php echo trim((string) $draft['supplier_name']) !== '' ? rpos_e((string) $draft['supplier_name']) : '<span class="rpos-drafts-warn">' . rpos_t('rpos_drafts_no_supplier') . '</span>'; ?></dd></div>
            <div><dt><?php echo rpos_t('rpos_drafts_dr_no'); ?></dt><dd><?php echo trim((string) $draft['dr_no']) !== '' ? rpos_e((string) $draft['dr_no']) : '—'; ?></dd></div>
            <div><dt><?php echo rpos_t('rpos_drafts_dr_date'); ?></dt><dd><?php echo $draft['dr_date'] !== '' ? rpos_e(date('M j, Y', strtotime((string) $draft['dr_date']))) : '—'; ?></dd></div>
            <div><dt><?php echo rpos_t('rpos_drafts_branch'); ?></dt><dd><?php echo rpos_e((string) $draft['location_name']); ?></dd></div>
            <?php if (trim((string) $draft['instruction']) !== '') : ?><div><dt><?php echo rpos_t('rpos_drafts_instruction'); ?></dt><dd><?php echo rpos_e((string) $draft['instruction']); ?></dd></div><?php endif; ?>
            <div><dt><?php echo rpos_t('rpos_drafts_total'); ?></dt><dd><strong><?php echo rpos_e(Draft_rules::money((int) $checks['total'])); ?></strong> · <?php echo rpos_t('rpos_drafts_lines_n', (string) count($lines)); ?></dd></div>
            <div><dt><?php echo rpos_t('rpos_drafts_uploaded_by'); ?></dt><dd><?php echo rpos_e((string) $draft['created_by_name']); ?> <span class="rpos-drafts-soft"><?php echo rpos_e($rpos_when((string) $draft['created_at'])); ?></span></dd></div>
            <?php if ((int) $draft['updated_by'] > 0 && (int) $draft['updated_by'] !== (int) $draft['created_by']) : ?><div><dt><?php echo rpos_t('rpos_drafts_changed_by'); ?></dt><dd><?php echo rpos_e((string) $draft['updated_by_name']); ?> <span class="rpos-drafts-soft"><?php echo rpos_e($rpos_when((string) $draft['updated_at'])); ?></span></dd></div><?php endif; ?>
            <?php if ((int) $draft['submitted_by'] > 0) : ?><div><dt><?php echo rpos_t($rpos_status === 'historical' ? 'rpos_drafts_kept_by' : ($rpos_status === 'attached' ? 'rpos_drafts_attached_by' : 'rpos_drafts_submitted_by')); ?></dt><dd><?php echo rpos_e((string) $draft['submitted_by_name']); ?> <span class="rpos-drafts-soft"><?php echo rpos_e($rpos_when((string) $draft['submitted_at'])); ?></span></dd></div><?php endif; ?>
            <?php if ((int) $draft['approved_by'] > 0) : ?><div><dt><?php echo rpos_t($rpos_status === 'rejected' ? 'rpos_drafts_rejected_by' : 'rpos_drafts_approved_by'); ?></dt><dd><?php echo rpos_e((string) $draft['approved_by_name']); ?> <span class="rpos-drafts-soft"><?php echo rpos_e($rpos_when((string) $draft['approved_at'])); ?></span></dd></div><?php endif; ?>
            <?php if ($rpos_status === 'rejected' && trim((string) $draft['reason']) !== '') : ?><div class="rpos-drafts-facts-wide"><dt><?php echo rpos_t('rpos_drafts_reason'); ?></dt><dd><?php echo rpos_e((string) $draft['reason']); ?></dd></div><?php endif; ?>
        </dl>
    </section>

    <?php if ($rpos_status === 'submitted') : ?>
    <section class="rpos-drafts-card rpos-drafts-decide">
        <h2><?php echo rpos_icon('check'); ?><?php echo rpos_t('rpos_drafts_decide'); ?></h2>
        <?php if (!$can_approve) : ?>
            <p class="rpos-drafts-help"><?php echo rpos_t('rpos_drafts_waiting_for_approver'); ?></p>
        <?php elseif ($refusal !== null) : ?>
            <p class="tw-alert tw-alert-info" role="status"><?php echo rpos_t($refusal); ?></p>
        <?php elseif ($checks['problems'] !== []) : ?>
            <p class="tw-alert tw-alert-warning" role="alert"><?php echo rpos_t('rpos_drafts_refused_problems'); ?></p>
        <?php else : ?>
            <p class="rpos-drafts-help"><?php echo rpos_t('rpos_drafts_approve_help', Draft_rules::money((int) $checks['total']), (string) $draft['location_name']); ?></p>
            <div class="rpos-drafts-decide-row">
                <form method="post" action="<?php echo rpos_e(rpos_url('receiving_drafts/approve/' . $rpos_id)); ?>" data-rpos-drafts-confirm="<?php echo rpos_t('rpos_drafts_approve_confirm'); ?>">
                    <?php echo rpos_csrf_field(); ?>
                    <button type="submit" class="tw-btn tw-btn-primary" id="rpos-drafts-approve"><?php echo rpos_icon('ok'); ?><?php echo rpos_t('rpos_drafts_approve'); ?></button>
                </form>
                <form method="post" class="rpos-drafts-reject" id="rpos-drafts-reject" action="<?php echo rpos_e(rpos_url('receiving_drafts/reject/' . $rpos_id)); ?>">
                    <?php echo rpos_csrf_field(); ?>
                    <label class="rpos-drafts-field rpos-drafts-field-wide"><span><?php echo rpos_t('rpos_drafts_reason'); ?></span>
                        <input type="text" name="reason" class="tw-input" maxlength="500" placeholder="<?php echo rpos_t('rpos_drafts_reason_example'); ?>">
                    </label>
                    <button type="submit" class="tw-btn tw-btn-default"><?php echo rpos_icon('remove'); ?><?php echo rpos_t('rpos_drafts_reject'); ?></button>
                </form>
            </div>
        <?php endif; ?>
        <?php if ($refusal === 'rpos_drafts_refused_self' || !$can_approve) : ?>
        <form method="post" action="<?php echo rpos_e(rpos_url('receiving_drafts/reopen/' . $rpos_id)); ?>" class="rpos-drafts-reopen">
            <?php echo rpos_csrf_field(); ?>
            <button type="submit" class="tw-btn tw-btn-default"><?php echo rpos_icon('pencil'); ?><?php echo rpos_t('rpos_drafts_take_back'); ?></button>
        </form>
        <?php endif; ?>
    </section>
    <?php elseif ($rpos_status === 'rejected') : ?>
    <section class="rpos-drafts-card">
        <form method="post" action="<?php echo rpos_e(rpos_url('receiving_drafts/reopen/' . $rpos_id)); ?>" class="rpos-drafts-reopen">
            <?php echo rpos_csrf_field(); ?>
            <p class="rpos-drafts-help"><?php echo rpos_t('rpos_drafts_reopen_help'); ?></p>
            <button type="submit" class="tw-btn tw-btn-primary"><?php echo rpos_icon('pencil'); ?><?php echo rpos_t('rpos_drafts_reopen'); ?></button>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($pages !== []) : ?>
    <section class="rpos-drafts-card">
        <h2><?php echo rpos_icon('file'); ?><?php echo rpos_t('rpos_drafts_pages', (string) count($pages)); ?></h2>
        <ul class="rpos-drafts-pages">
            <?php foreach ($pages as $rpos_p) : $rpos_pc = $checks['pages'][(int) $rpos_p['page']] ?? null; ?>
            <li class="rpos-drafts-page">
                <?php if ((string) $rpos_p['file'] !== '') : ?>
                <a href="<?php echo rpos_e(rpos_url('receiving_drafts/page_file/' . (int) $rpos_p['page_id'])); ?>" target="_blank" rel="noopener"><img src="<?php echo rpos_e(rpos_url('receiving_drafts/page_file/' . (int) $rpos_p['page_id'])); ?>" alt="<?php echo rpos_t('rpos_drafts_page_n', (string) (int) $rpos_p['page']); ?>" loading="lazy" decoding="async"></a>
                <?php else : ?>
                <div class="rpos-drafts-page-typed"><?php echo rpos_icon('pencil'); ?><?php echo rpos_t('rpos_drafts_page_typed'); ?></div>
                <?php endif; ?>
                <div class="rpos-drafts-page-foot">
                    <strong><?php echo rpos_t('rpos_drafts_page_n', (string) (int) $rpos_p['page']); ?></strong>
                    <?php if ($rpos_pc !== null) : ?>
                    <span class="rpos-drafts-chip <?php echo $rpos_pc['sum_ok'] === null ? 'is-unknown' : ($rpos_pc['sum_ok'] ? 'is-ok' : 'is-bad'); ?>"><?php echo rpos_t($rpos_pc['sum_ok'] === null ? 'rpos_drafts_sum_unknown' : ($rpos_pc['sum_ok'] ? 'rpos_drafts_sum_ok' : 'rpos_drafts_sum_bad'), Draft_rules::money((int) $rpos_pc['sum'])); ?></span>
                    <?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <section class="rpos-drafts-card">
        <h2><?php echo rpos_icon('list-alt'); ?><?php echo rpos_t('rpos_drafts_lines_title'); ?></h2>
        <?php if ($lines === []) : ?>
            <p class="rpos-drafts-none"><?php echo rpos_t('rpos_drafts_no_lines'); ?></p>
        <?php else : ?>
        <div class="rpos-drafts-table-wrap">
            <table class="rpos-drafts-table">
                <thead><tr>
                    <th><?php echo rpos_t('rpos_drafts_col_where'); ?></th><th><?php echo rpos_t('rpos_drafts_col_dr_qty_text'); ?></th><th><?php echo rpos_t('rpos_drafts_col_dr_text'); ?></th>
                    <th><?php echo rpos_t('rpos_drafts_col_lot'); ?></th><th><?php echo rpos_t('rpos_drafts_col_expiry'); ?></th><th class="is-num"><?php echo rpos_t('rpos_drafts_col_price'); ?></th>
                    <th class="is-num"><?php echo rpos_t('rpos_drafts_col_amount'); ?></th><th><?php echo rpos_t('rpos_drafts_col_item'); ?></th>
                    <th class="is-num"><?php echo rpos_t('rpos_drafts_col_qty_here'); ?></th><th class="is-num"><?php echo rpos_t('rpos_drafts_col_qty_other'); ?></th>
                    <th class="is-num"><?php echo rpos_t('rpos_drafts_col_units'); ?></th><th class="is-num"><?php echo rpos_t('rpos_drafts_col_cost'); ?></th><th><?php echo rpos_t('rpos_drafts_col_check'); ?></th>
                </tr></thead>
                <tbody>
                <?php $rpos_section = null; foreach ($lines as $rpos_l) : $rpos_c = $rpos_l['calc']; ?>
                    <?php if ((string) $rpos_l['section'] !== '' && $rpos_l['section'] !== $rpos_section) : $rpos_section = (string) $rpos_l['section']; ?>
                    <tr class="rpos-drafts-section-row"><td colspan="13"><?php echo rpos_e($rpos_section); ?></td></tr>
                    <?php endif; ?>
                    <tr class="<?php echo array_intersect($rpos_c['flags'], Draft_rules::BLOCKING) !== [] ? 'is-bad' : (in_array('price', $rpos_c['flags'], true) ? 'is-marked' : ''); ?>">
                        <td class="rpos-drafts-soft"><?php echo rpos_t('rpos_drafts_page_line', (string) (int) $rpos_l['page'], (string) (int) $rpos_l['line']); ?></td>
                        <td><?php echo rpos_e((string) $rpos_l['dr_qty_text']); ?></td>
                        <td><?php echo rpos_e((string) $rpos_l['dr_text']); ?></td>
                        <td><?php echo rpos_e((string) $rpos_l['lot']); ?></td>
                        <td><?php echo rpos_e(Draft_rules::expiry_input((string) $rpos_l['expiry'])); ?></td>
                        <td class="is-num"><?php echo rpos_e(Draft_rules::money((int) $rpos_l['price'])); ?></td>
                        <td class="is-num"><?php echo rpos_e(Draft_rules::money((int) $rpos_l['amount'])); ?></td>
                        <td><?php echo (int) $rpos_l['item_id'] > 0 ? rpos_e((string) $rpos_l['item_name']) . ((string) $rpos_l['matched'] === 'alias' ? ' <span class="rpos-drafts-chip is-ok">' . rpos_t('rpos_drafts_matched_alias') . '</span>' : '') : '<span class="rpos-drafts-warn">' . rpos_t('rpos_drafts_flag_no_item') . '</span>'; ?></td>
                        <td class="is-num"><?php echo rpos_e(Draft_rules::qty_text((int) $rpos_c['qty_here'])); ?> <span class="rpos-drafts-soft"><?php echo rpos_e((string) $rpos_c['dr_unit']); ?></span></td>
                        <td class="is-num"><?php echo rpos_e(Draft_rules::qty_text((int) $rpos_c['qty_other'])); ?></td>
                        <td class="is-num"><?php echo rpos_e(Draft_rules::qty_text((int) $rpos_c['units_here'])); ?></td>
                        <td class="is-num"><?php echo rpos_e(Draft_rules::money((int) $rpos_c['cost'])); ?></td>
                        <td><?php if ($rpos_c['flags'] === []) : ?><span class="rpos-drafts-chip is-ok"><?php echo rpos_t('rpos_drafts_flag_none'); ?></span><?php endif; ?>
                            <?php foreach ($rpos_c['flags'] as $rpos_flag) : ?><span class="rpos-drafts-chip <?php echo in_array($rpos_flag, Draft_rules::BLOCKING, true) ? 'is-bad' : 'is-warn'; ?>"><?php echo rpos_t('rpos_drafts_flag_' . $rpos_flag); ?></span><?php endforeach; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
