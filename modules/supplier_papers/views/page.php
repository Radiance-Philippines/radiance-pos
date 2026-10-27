<?php
/*
 * The suppliers' papers (#140, Supplier_papers::index): the months' papers with how each was matched to the receivings,
 * then the receivings no paper shows (only in the months the papers cover). Add a paper opens the form in the dialog.
 * $months, $show, $from, $to, $rows (Supplier_papers::rows), $m (Paper_store::matching), $flash
 */
use Radiance\Lang;

$rpos_missing = array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === 'missing'));
$rpos_shown = $show === 'all' ? $rows : array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === $show));
$rpos_no_paper_value = array_sum(array_map(static fn (int $id): int => (int) $m['receivings'][$id]['total'], $m['unmatched']));
$rpos_url = static fn (array $q): string => rpos_url('supplier_papers') . '?' . http_build_query($q + ['months' => $months, 'show' => $show]);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-papers.css')); ?>">
<div class="rpos-papers">
    <header class="rpos-papers-head">
        <div>
            <h1 class="rpos-papers-title"><?php echo rpos_t('rpos_papers_title'); ?></h1>
            <p class="rpos-papers-lead"><?php echo rpos_t('rpos_papers_lead'); ?></p>
        </div>
        <?php echo Table_list::dialog_link(rpos_url('supplier_papers/add'), Lang::line('rpos_papers_add'), '<span class="glyphicon glyphicon-plus">&nbsp;</span>' . rpos_t('rpos_papers_add'), ['submit' => Lang::line('rpos_papers_save')], 'button', 'modal-dlg tw-btn tw-btn-info rpos-papers-add'); ?>
    </header>

    <?php if ($flash !== null) : ?>
        <div class="tw-alert tw-alert-<?php echo rpos_e($flash[0]); ?>" role="status"><?php echo rpos_e($flash[1]); ?></div>
    <?php endif; ?>

    <form class="rpos-papers-filters" method="get" action="<?php echo rpos_e(rpos_url('supplier_papers')); ?>">
        <label><span><?php echo rpos_t('rpos_papers_months'); ?></span>
            <select name="months" class="tw-input tw-input-sm" onchange="this.form.submit()">
                <?php foreach (Supplier_papers::MONTHS as $rpos_n) : ?>
                <option value="<?php echo $rpos_n; ?>"<?php echo $rpos_n === $months ? ' selected' : ''; ?>><?php echo rpos_e(Lang::line($rpos_n === 1 ? 'rpos_papers_months_this' : 'rpos_papers_months_n', (string) $rpos_n)); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <input type="hidden" name="show" value="<?php echo rpos_e($show); ?>">
        <nav class="rpos-papers-tabs" aria-label="<?php echo rpos_t('rpos_papers_show'); ?>">
            <?php foreach (Supplier_papers::SHOW as $rpos_s) : ?>
            <a href="<?php echo rpos_e($rpos_url(['show' => $rpos_s])); ?>" class="rpos-papers-tab<?php echo $rpos_s === $show ? ' is-on' : ''; ?>"<?php echo $rpos_s === $show ? ' aria-current="page"' : ''; ?>><?php echo rpos_t('rpos_papers_show_' . $rpos_s); ?></a>
            <?php endforeach; ?>
        </nav>
    </form>

    <ul class="rpos-papers-stats">
        <li><strong><?php echo count($rows); ?></strong><span><?php echo rpos_t('rpos_papers_stat_papers'); ?></span></li>
        <li class="<?php echo $rpos_missing !== [] ? 'is-marked' : ''; ?>"><strong><?php echo count($rpos_missing); ?></strong><span><?php echo rpos_t('rpos_papers_stat_missing'); ?></span></li>
        <li class="<?php echo $m['unmatched'] !== [] ? 'is-marked' : ''; ?>"><strong><?php echo count($m['unmatched']); ?></strong><span><?php echo rpos_e(Lang::line('rpos_papers_stat_no_paper', Supplier_papers::money($rpos_no_paper_value))); ?></span></li>
    </ul>

    <section class="rpos-papers-card">
        <h2><?php echo rpos_t('rpos_papers_list'); ?></h2>
        <?php if ($rpos_shown === []) : ?>
            <p class="rpos-papers-none"><?php echo rpos_t($rows === [] ? 'rpos_papers_none_yet' : 'rpos_papers_none_shown'); ?></p>
        <?php else : ?>
        <div class="rpos-papers-table-wrap">
            <table class="rpos-papers-table">
                <thead><tr>
                    <th><?php echo rpos_t('rpos_papers_date'); ?></th><th><?php echo rpos_t('rpos_papers_kind'); ?></th><th><?php echo rpos_t('suppliers_supplier'); ?></th>
                    <th><?php echo rpos_t('rpos_papers_reference'); ?></th><th class="is-num"><?php echo rpos_t('rpos_papers_total'); ?></th><th><?php echo rpos_t('rpos_papers_status'); ?></th><th><?php echo rpos_t('rpos_papers_added_by'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rpos_shown as $rpos_r) : $rpos_p = $rpos_r['paper']; ?>
                    <tr class="<?php echo $rpos_r['status'] === 'missing' ? 'is-marked' : ''; ?>">
                        <td><a href="<?php echo rpos_e(rpos_url('supplier_papers/show/' . (int) $rpos_p['paper_id'])); ?>"><?php echo rpos_e(date('M j, Y', strtotime((string) $rpos_p['paper_date']))); ?><?php echo $rpos_p['period_to'] !== '' ? ' – ' . rpos_e(date('M j, Y', strtotime((string) $rpos_p['period_to']))) : ''; ?></a></td>
                        <td><?php echo rpos_t('rpos_papers_kind_' . $rpos_p['kind']); ?></td>
                        <td><?php echo $rpos_p['supplier_name'] !== null && trim((string) $rpos_p['supplier_name']) !== '' ? rpos_e((string) $rpos_p['supplier_name']) : '<span class="rpos-papers-soft">' . rpos_t('rpos_papers_no_supplier') . '</span>'; ?></td>
                        <td><?php echo rpos_e((string) $rpos_p['reference']); ?></td>
                        <td class="is-num"><?php echo (int) $rpos_p['total'] > 0 ? rpos_e(Supplier_papers::money((int) $rpos_p['total'])) : '—'; ?></td>
                        <td><?php require __DIR__ . '/status.php'; ?></td>
                        <td><?php echo rpos_e((string) $rpos_p['added_by_name']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="rpos-papers-card">
        <h2><?php echo rpos_t('rpos_papers_no_paper_title'); ?></h2>
        <p class="rpos-papers-help"><?php echo rpos_t('rpos_papers_no_paper_help'); ?></p>
        <?php if ($m['unmatched'] === []) : ?>
            <p class="rpos-papers-none"><?php echo rpos_t($m['months'] === [] ? 'rpos_papers_no_paper_none_months' : 'rpos_papers_no_paper_none'); ?></p>
        <?php else : ?>
        <div class="rpos-papers-table-wrap">
            <table class="rpos-papers-table">
                <thead><tr>
                    <th><?php echo rpos_t('rpos_papers_received'); ?></th><th><?php echo rpos_t('rpos_papers_receiving'); ?></th><th><?php echo rpos_t('rpos_papers_who'); ?></th>
                    <th><?php echo rpos_t('suppliers_supplier'); ?></th><th><?php echo rpos_t('rpos_papers_reference'); ?></th><th class="is-num"><?php echo rpos_t('rpos_papers_lines'); ?></th><th class="is-num"><?php echo rpos_t('rpos_papers_total'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach (array_reverse($m['unmatched']) as $rpos_id) : $rpos_rc = $m['receivings'][$rpos_id]; ?>
                    <tr>
                        <td><?php echo rpos_e(date('M j, Y g:i A', strtotime((string) $rpos_rc['receiving_time']))); ?></td>
                        <td><a href="<?php echo rpos_e(rpos_url('receivings/receipt/' . $rpos_id)); ?>">RECV <?php echo $rpos_id; ?></a></td>
                        <td><?php echo rpos_e((string) $rpos_rc['who']); ?></td>
                        <td><?php echo trim((string) $rpos_rc['supplier_name']) !== '' ? rpos_e((string) $rpos_rc['supplier_name']) : '<span class="rpos-papers-soft">' . rpos_t('rpos_papers_no_supplier') . '</span>'; ?></td>
                        <td><?php echo trim((string) $rpos_rc['reference']) !== '' ? rpos_e((string) $rpos_rc['reference']) : '<span class="rpos-papers-soft">—</span>'; ?></td>
                        <td class="is-num"><?php echo (int) $rpos_rc['lines']; ?></td>
                        <td class="is-num"><?php echo rpos_e(Supplier_papers::money((int) $rpos_rc['total'])); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php echo $dialog_html; ?>
