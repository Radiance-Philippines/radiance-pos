<?php
/*
 * One supplier's paper (#140, Supplier_papers::show): its words, how it was matched, its file (a picture or a PDF shown
 * here, a spreadsheet to download), a statement's lines each with its match, and Remove. $paper, $lines, $m, $flash
 */
use Radiance\Lang;

$p = $paper;
$rpos_rows = array_values(array_filter(Supplier_papers::rows($m), static fn (array $r): bool => (int) $r['paper']['paper_id'] === (int) $p['paper_id']));
$rpos_r = $rpos_rows[0] ?? ['paper' => $p, 'status' => 'missing', 'how' => 'none', 'receivings' => [], 'lines_n' => count($lines), 'lines_matched' => 0];
$rpos_file = rpos_url('supplier_papers/file/' . (int) $p['paper_id']);
$rpos_mime = (string) $p['file_type'];
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-papers.css')); ?>">
<div class="rpos-papers rpos-paper">
    <div class="rpos-paper-toolbar">
        <a href="<?php echo rpos_e(rpos_url('supplier_papers')); ?>" class="tw-btn tw-btn-sm tw-btn-default"><span class="glyphicon glyphicon-chevron-left"></span> <?php echo rpos_t('rpos_papers_title'); ?></a>
        <button type="button" class="tw-btn tw-btn-sm tw-btn-danger" hx-post="<?php echo rpos_e(rpos_url('supplier_papers/remove/' . (int) $p['paper_id'])); ?>" hx-swap="none" hx-disabled-elt="this"
                hx-confirm="<?php echo rpos_t('rpos_papers_remove_confirm'); ?>"><span class="glyphicon glyphicon-trash">&nbsp;</span><?php echo rpos_t('rpos_papers_remove'); ?></button>
    </div>

    <?php if ($flash !== null) : ?>
        <div class="tw-alert tw-alert-<?php echo rpos_e($flash[0]); ?>" role="status"><?php echo rpos_e($flash[1]); ?></div>
    <?php endif; ?>

    <header class="rpos-papers-head">
        <div>
            <h1 class="rpos-papers-title"><?php echo rpos_t('rpos_papers_kind_' . $p['kind']); ?><?php echo trim((string) $p['reference']) !== '' ? ' ' . rpos_e((string) $p['reference']) : ''; ?></h1>
            <p class="rpos-papers-lead">
                <?php echo trim((string) $p['supplier_name']) !== '' ? rpos_e((string) $p['supplier_name']) : rpos_t('rpos_papers_no_supplier'); ?> ·
                <?php echo rpos_e(date('M j, Y', strtotime((string) $p['paper_date']))); ?><?php echo $p['period_to'] !== '' ? ' – ' . rpos_e(date('M j, Y', strtotime((string) $p['period_to']))) : ''; ?>
                <?php echo (int) $p['total'] > 0 ? ' · ' . rpos_e(Supplier_papers::money((int) $p['total'])) : ''; ?>
            </p>
            <p class="rpos-papers-soft"><?php echo rpos_e(Lang::line('rpos_papers_added', (string) $p['added_by_name'], date('M j, Y g:i A', strtotime((string) $p['added_at'])))); ?></p>
        </div>
        <div class="rpos-paper-status"><?php require __DIR__ . '/status.php'; ?></div>
    </header>

    <?php if ($rpos_r['status'] === 'missing' && $p['kind'] === 'dr') : ?>
        <div class="tw-alert tw-alert-warning" role="status"><?php echo rpos_t('rpos_papers_missing_help'); ?></div>
    <?php endif; ?>
    <?php if (trim((string) $p['note']) !== '') : ?>
        <p class="rpos-paper-note"><?php echo nl2br(rpos_e((string) $p['note'])); ?></p>
    <?php endif; ?>

    <section class="rpos-papers-card rpos-paper-file">
        <h2><?php echo rpos_t('rpos_papers_file'); ?> <small class="rpos-papers-soft"><?php echo rpos_e((string) $p['file_name']); ?></small></h2>
        <?php if (str_starts_with($rpos_mime, 'image/')) : ?>
            <a href="<?php echo rpos_e($rpos_file); ?>" target="_blank" rel="noopener"><img src="<?php echo rpos_e($rpos_file); ?>" alt="<?php echo rpos_t('rpos_papers_file'); ?>" class="rpos-paper-image" loading="lazy" decoding="async"></a>
        <?php elseif ($rpos_mime === 'application/pdf') : ?>
            <iframe src="<?php echo rpos_e($rpos_file); ?>" class="rpos-paper-pdf" title="<?php echo rpos_e((string) $p['file_name']); ?>"></iframe>
        <?php else : ?>
            <a class="tw-btn tw-btn-default" href="<?php echo rpos_e($rpos_file); ?>"><span class="glyphicon glyphicon-download-alt">&nbsp;</span><?php echo rpos_t('rpos_papers_download'); ?></a>
        <?php endif; ?>
    </section>

    <?php if ($p['kind'] === 'statement') : ?>
    <section class="rpos-papers-card">
        <h2><?php echo rpos_t('rpos_papers_lines'); ?></h2>
        <?php if ($lines === []) : ?>
            <p class="rpos-papers-none"><?php echo rpos_t('rpos_papers_lines_none'); ?></p>
        <?php else : ?>
        <div class="rpos-papers-table-wrap">
            <table class="rpos-papers-table">
                <thead><tr><th><?php echo rpos_t('rpos_papers_date'); ?></th><th><?php echo rpos_t('rpos_papers_reference'); ?></th><th class="is-num"><?php echo rpos_t('rpos_papers_total'); ?></th><th><?php echo rpos_t('rpos_papers_status'); ?></th></tr></thead>
                <tbody>
                <?php foreach ($lines as $rpos_l) : $rpos_hit = $m['items']['line:' . (int) $rpos_l['line_id']] ?? ['how' => 'none', 'receivings' => []]; ?>
                    <tr class="<?php echo $rpos_hit['how'] === 'none' ? 'is-marked' : ''; ?>">
                        <td><?php echo rpos_e(date('M j, Y', strtotime((string) $rpos_l['line_date']))); ?></td>
                        <td><?php echo rpos_e((string) $rpos_l['reference']); ?></td>
                        <td class="is-num"><?php echo rpos_e(Supplier_papers::money((int) $rpos_l['amount'])); ?></td>
                        <td>
                            <span class="rpos-papers-chip is-<?php echo $rpos_hit['how'] === 'none' ? 'missing' : 'received'; ?>"><?php echo rpos_t('rpos_papers_status_' . ($rpos_hit['how'] === 'none' ? 'missing' : 'how_' . $rpos_hit['how'])); ?></span>
                            <?php foreach ($rpos_hit['receivings'] as $rpos_rid) : ?><a class="rpos-papers-recv" href="<?php echo rpos_e(rpos_url('receivings/receipt/' . (int) $rpos_rid)); ?>">RECV <?php echo (int) $rpos_rid; ?></a><?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<?php echo $dialog_html; ?>
