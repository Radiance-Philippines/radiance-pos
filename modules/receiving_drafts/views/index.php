<?php
/*
 * The receiving drafts (#195, Receiving_drafts::index): Upload DR first, then the drafts by what is left to do (waiting
 * for approval, still a draft, approved, rejected, historical), each with its DR, supplier, branch, total and who
 * uploaded it, and how long a submitted one has waited. The whole width of the screen; the table scrolls sideways on a
 * phone. $tab, $counts, $rows, $can_approve, $me, $flash
 */
use Radiance\Lang;

$rpos_all = array_sum($counts);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-drafts.css')); ?>">
<div class="rpos-drafts">
    <header class="rpos-drafts-head">
        <?php echo rpos_module_icon('receivings', '', 'rpos-drafts-icon'); ?>
        <div class="rpos-drafts-head-words">
            <h1 class="rpos-drafts-title"><?php echo rpos_t('rpos_drafts_title'); ?></h1>
            <p class="rpos-drafts-lead"><?php echo rpos_t('rpos_drafts_lead'); ?></p>
        </div>
        <div class="rpos-drafts-head-actions">
            <a href="<?php echo rpos_e(rpos_url('receivings')); ?>" class="tw-btn tw-btn-default"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('receivings_register'); ?></a>
            <a href="<?php echo rpos_e(rpos_url('receiving_drafts/upload')); ?>" class="tw-btn tw-btn-primary" id="rpos-drafts-upload"><?php echo rpos_icon('camera'); ?><?php echo rpos_t('rpos_drafts_upload'); ?></a>
        </div>
    </header>

    <?php require __DIR__ . '/flash.php'; ?>

    <nav class="rpos-drafts-tabs" aria-label="<?php echo rpos_t('rpos_drafts_show'); ?>">
        <?php foreach (Receiving_drafts::TABS as $rpos_tab) : ?>
        <a href="<?php echo rpos_e(rpos_url('receiving_drafts') . '?tab=' . $rpos_tab); ?>" class="rpos-drafts-tab<?php echo $rpos_tab === $tab ? ' is-on' : ''; ?>"<?php echo $rpos_tab === $tab ? ' aria-current="page"' : ''; ?>>
            <?php echo rpos_t('rpos_drafts_tab_' . $rpos_tab); ?> <span class="rpos-drafts-tab-n<?php echo $rpos_tab === 'submitted' && $counts['submitted'] > 0 ? ' is-marked' : ''; ?>"><?php echo (int) $counts[$rpos_tab]; ?></span>
        </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($tab === 'submitted' && $counts['submitted'] > 0) : ?>
        <p class="rpos-drafts-help"><?php echo rpos_t($can_approve ? 'rpos_drafts_help_approver' : 'rpos_drafts_help_waiting'); ?></p>
    <?php endif; ?>

    <section class="rpos-drafts-card">
        <?php if ($rpos_all === 0) : ?>
            <div class="rpos-drafts-empty">
                <p><?php echo rpos_t('rpos_drafts_none_yet'); ?></p>
                <a href="<?php echo rpos_e(rpos_url('receiving_drafts/upload')); ?>" class="tw-btn tw-btn-primary"><?php echo rpos_icon('camera'); ?><?php echo rpos_t('rpos_drafts_upload'); ?></a>
            </div>
        <?php elseif ($rows === []) : ?>
            <p class="rpos-drafts-none"><?php echo rpos_t('rpos_drafts_none_in_tab', Lang::line('rpos_drafts_tab_' . $tab)); ?></p>
        <?php else : ?>
        <div class="rpos-drafts-table-wrap">
            <table class="rpos-drafts-table">
                <thead><tr>
                    <th><?php echo rpos_t('rpos_drafts_dr_date'); ?></th><th><?php echo rpos_t('rpos_drafts_dr_no'); ?></th><th><?php echo rpos_t('suppliers_supplier'); ?></th>
                    <th><?php echo rpos_t('rpos_drafts_branch'); ?></th><th class="is-num"><?php echo rpos_t('rpos_drafts_lines'); ?></th><th class="is-num"><?php echo rpos_t('rpos_drafts_total'); ?></th>
                    <th><?php echo rpos_t('rpos_drafts_status'); ?></th><th><?php echo rpos_t('rpos_drafts_uploaded_by'); ?></th><th></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $rpos_d) : $rpos_id = (int) $rpos_d['draft_id']; ?>
                    <tr class="<?php echo $rpos_d['status'] === 'submitted' && Draft_rules::overdue_at($rpos_d) <= date('Y-m-d H:i:s') ? 'is-marked' : ''; ?>">
                        <td><?php echo $rpos_d['dr_date'] !== '' ? rpos_e(date('M j, Y', strtotime((string) $rpos_d['dr_date']))) : '<span class="rpos-drafts-soft">—</span>'; ?></td>
                        <td><?php echo trim((string) $rpos_d['dr_no']) !== '' ? rpos_e((string) $rpos_d['dr_no']) : '<span class="rpos-drafts-soft">' . rpos_t('rpos_drafts_no_number') . '</span>'; ?></td>
                        <td><?php echo trim((string) $rpos_d['supplier_name']) !== '' ? rpos_e((string) $rpos_d['supplier_name']) : '<span class="rpos-drafts-soft">' . rpos_t('rpos_drafts_no_supplier') . '</span>'; ?></td>
                        <td><?php echo rpos_e((string) $rpos_d['location_name']); ?></td>
                        <td class="is-num"><?php echo (int) $rpos_d['lines_n']; ?></td>
                        <td class="is-num"><?php echo rpos_e(Draft_rules::money((int) $rpos_d['total'] > 0 ? (int) $rpos_d['total'] : (int) $rpos_d['lines_sum'])); ?></td>
                        <td><?php $rpos_status = (string) $rpos_d['status']; require __DIR__ . '/status.php'; ?></td>
                        <td><?php echo rpos_e((string) $rpos_d['created_by_name']); ?><br><span class="rpos-drafts-soft"><?php echo rpos_e(date('M j, g:i A', strtotime((string) $rpos_d['created_at']))); ?></span></td>
                        <td class="rpos-drafts-row-actions">
                            <?php if ($rpos_d['status'] === 'draft') : ?>
                            <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'check')); ?>" class="tw-btn tw-btn-default tw-btn-sm"><?php echo rpos_icon('pencil'); ?><?php echo rpos_t('rpos_drafts_continue'); ?></a>
                            <?php else : ?>
                            <a href="<?php echo rpos_e(rpos_url('receiving_drafts/show/' . $rpos_id)); ?>" class="tw-btn tw-btn-<?php echo $rpos_d['status'] === 'submitted' && $can_approve ? 'primary' : 'default'; ?> tw-btn-sm"><?php echo rpos_icon('eye-open'); ?><?php echo rpos_t($rpos_d['status'] === 'submitted' && $can_approve ? 'rpos_drafts_review' : 'rpos_drafts_open'); ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
