<?php
/*
 * A receiving's DR (#205; owner, 2026-11-01: "dapat per receiving sya"), under its receipt and never on the paper:
 * every DR linked to the receiving (Dr_links::for_receiving: approved from Upload DR, attached afterwards, or a past
 * DR loaded), each with its number, date, supplier and total, its pages as small photos that open full size, its
 * lines folded away, and its draft to open. None yet: Attach its DR for whoever may (Dr_links::may_attach), else who
 * can. A DR that cannot be read says so with the fix (reload). The whole width; the facts and the pages wrap on a phone.
 * $dr_panel: receiving_id, links, can_attach, attach_url, flash, error
 */

$rpos_p = $dr_panel;
$rpos_when = static fn (string $t): string => $t !== '' ? date('M j, Y', (int) strtotime($t)) : '';
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-drafts.css')); ?>">
<section class="rpos-drpanel print_hide" id="rpos-dr-panel" aria-labelledby="rpos-dr-panel-title">
    <div class="rpos-drafts-card">
        <header class="rpos-drpanel-head">
            <h2 id="rpos-dr-panel-title"><?php echo rpos_icon('file'); ?><?php echo rpos_t('rpos_drafts_panel_title'); ?><?php if ($rpos_p['links'] !== []) : ?> <span class="rpos-drafts-tab-n"><?php echo count($rpos_p['links']); ?></span><?php endif; ?></h2>
            <?php if ($rpos_p['links'] !== [] && $rpos_p['can_attach']) : ?>
            <a href="<?php echo rpos_e($rpos_p['attach_url']); ?>" class="tw-btn tw-btn-default tw-btn-sm"><?php echo rpos_icon('paperclip'); ?><?php echo rpos_t('rpos_drafts_panel_attach_more'); ?></a>
            <?php endif; ?>
        </header>

        <?php if ($rpos_p['flash'] !== null) : ?>
        <div class="tw-alert tw-alert-<?php echo rpos_e((string) $rpos_p['flash'][0]); ?> rpos-drafts-flash" role="status"><?php echo rpos_icon('ok'); ?><?php echo rpos_e((string) $rpos_p['flash'][1]); ?></div>
        <?php endif; ?>

        <?php if ($rpos_p['error']) : ?>
        <div class="tw-alert tw-alert-danger" role="alert">
            <p><?php echo rpos_t('rpos_drafts_panel_error'); ?></p>
            <a href="<?php echo rpos_e(rpos_url('receivings/receipt/' . (int) $rpos_p['receiving_id']) . '#rpos-dr-panel'); ?>" class="tw-btn tw-btn-default tw-btn-sm"><?php echo rpos_icon('refresh'); ?><?php echo rpos_t('rpos_drafts_panel_reload'); ?></a>
        </div>
        <?php elseif ($rpos_p['links'] === []) : ?>
        <div class="rpos-drafts-empty" id="rpos-dr-panel-empty">
            <p><?php echo rpos_t('rpos_drafts_panel_none'); ?></p>
            <?php if ($rpos_p['can_attach']) : ?>
            <a href="<?php echo rpos_e($rpos_p['attach_url']); ?>" class="tw-btn tw-btn-primary" id="rpos-dr-panel-attach"><?php echo rpos_icon('paperclip'); ?><?php echo rpos_t('rpos_drafts_panel_attach'); ?></a>
            <small class="rpos-drafts-soft"><?php echo rpos_t('rpos_drafts_panel_attach_help'); ?></small>
            <?php else : ?>
            <p class="rpos-drafts-help"><?php echo rpos_icon('lock'); ?><?php echo rpos_t('rpos_drafts_panel_who', (string) Draft_rules::ATTACH_OWN_HOURS); ?></p>
            <?php endif; ?>
        </div>
        <?php else : ?>
        <?php foreach ($rpos_p['links'] as $rpos_d) : $rpos_did = (int) $rpos_d['draft_id']; ?>
        <article class="rpos-drpanel-dr" id="rpos-dr-<?php echo $rpos_did; ?>">
            <dl class="rpos-drafts-facts">
                <div><dt><?php echo rpos_t('rpos_drafts_dr_no'); ?></dt><dd><strong><?php echo trim((string) $rpos_d['dr_no']) !== '' ? rpos_e((string) $rpos_d['dr_no']) : '—'; ?></strong></dd></div>
                <div><dt><?php echo rpos_t('rpos_drafts_dr_date'); ?></dt><dd><?php echo (string) $rpos_d['dr_date'] !== '' ? rpos_e($rpos_when((string) $rpos_d['dr_date'])) : '—'; ?></dd></div>
                <div><dt><?php echo rpos_t('suppliers_supplier'); ?></dt><dd><?php echo trim((string) $rpos_d['supplier_name']) !== '' ? rpos_e((string) $rpos_d['supplier_name']) : '<span class="rpos-drafts-soft">' . rpos_t('rpos_drafts_no_supplier') . '</span>'; ?></dd></div>
                <div><dt><?php echo rpos_t('rpos_drafts_total'); ?></dt><dd><?php echo (int) $rpos_d['total'] > 0 ? rpos_e(Draft_rules::money((int) $rpos_d['total'])) : '—'; ?></dd></div>
                <div><dt><?php echo rpos_t('rpos_drafts_status'); ?></dt><dd><span class="rpos-drafts-chip is-<?php echo rpos_e((string) $rpos_d['how']); ?>"><?php echo rpos_t('rpos_drafts_panel_how_' . (in_array((string) $rpos_d['how'], Dr_links::HOW, true) ? (string) $rpos_d['how'] : 'attached')); ?></span>
                    <?php if (trim((string) $rpos_d['linked_by_name']) !== '') : ?><span class="rpos-drafts-soft"><?php echo rpos_t('rpos_drafts_panel_linked', (string) $rpos_d['linked_by_name'], $rpos_when((string) $rpos_d['linked_at'])); ?></span><?php endif; ?></dd></div>
                <?php if ($rpos_d['others'] !== []) : ?>
                <div><dt><?php echo rpos_t('rpos_drafts_panel_others_title'); ?></dt><dd><?php echo implode(' ', array_map(static fn (int $id): string => '<a href="' . rpos_e(rpos_url('receivings/receipt/' . $id)) . '">RECV ' . $id . '</a>', $rpos_d['others'])); ?></dd></div>
                <?php endif; ?>
            </dl>

            <?php if ($rpos_d['pages'] === []) : ?>
            <p class="rpos-drafts-none"><?php echo rpos_t('rpos_drafts_panel_no_pages'); ?></p>
            <?php else : ?>
            <ul class="rpos-drpanel-pages">
                <?php foreach ($rpos_d['pages'] as $rpos_pg) : $rpos_pn = (string) (int) $rpos_pg['page']; ?>
                <li>
                    <?php if ((string) $rpos_pg['file'] !== '') : $rpos_src = rpos_url('receiving_drafts/page_file/' . (int) $rpos_pg['page_id']); ?>
                    <a href="<?php echo rpos_e($rpos_src); ?>" target="_blank" rel="noopener" title="<?php echo rpos_t('rpos_drafts_panel_photo_open', $rpos_pn); ?>">
                        <img src="<?php echo rpos_e($rpos_src . '?thumb=1'); ?>" alt="<?php echo rpos_t('rpos_drafts_page_n', $rpos_pn); ?>" width="160" height="120" loading="lazy" decoding="async">
                    </a>
                    <?php else : ?>
                    <div class="rpos-drafts-page-typed"><?php echo rpos_icon('pencil'); ?><?php echo rpos_t('rpos_drafts_page_typed'); ?></div>
                    <?php endif; ?>
                    <span><?php echo rpos_t('rpos_drafts_page_n', $rpos_pn); ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>

            <?php if ($rpos_d['lines'] === []) : ?>
            <p class="rpos-drafts-none"><?php echo rpos_t('rpos_drafts_panel_no_lines'); ?></p>
            <?php else : ?>
            <details class="rpos-drpanel-lines">
                <summary><?php echo rpos_icon('list-alt'); ?><?php echo rpos_t('rpos_drafts_panel_lines', (string) count($rpos_d['lines'])); ?></summary>
                <div class="rpos-drafts-table-wrap">
                    <table class="rpos-drafts-table">
                        <thead><tr>
                            <th><?php echo rpos_t('rpos_drafts_col_where'); ?></th><th><?php echo rpos_t('rpos_drafts_col_dr_qty_text'); ?></th><th><?php echo rpos_t('rpos_drafts_col_dr_text'); ?></th>
                            <th><?php echo rpos_t('rpos_drafts_col_lot'); ?></th><th><?php echo rpos_t('rpos_drafts_col_expiry'); ?></th><th class="is-num"><?php echo rpos_t('rpos_drafts_col_price'); ?></th>
                            <th class="is-num"><?php echo rpos_t('rpos_drafts_col_amount'); ?></th><th><?php echo rpos_t('rpos_drafts_col_item'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rpos_d['lines'] as $rpos_l) : ?>
                            <tr>
                                <td class="rpos-drafts-soft"><?php echo rpos_t('rpos_drafts_page_line', (string) (int) $rpos_l['page'], (string) (int) $rpos_l['line']); ?></td>
                                <td><?php echo rpos_e((string) $rpos_l['dr_qty_text']); ?></td>
                                <td><?php echo rpos_e((string) $rpos_l['dr_text']); ?></td>
                                <td><?php echo rpos_e((string) $rpos_l['lot']); ?></td>
                                <td><?php echo rpos_e(Draft_rules::expiry_input((string) $rpos_l['expiry'])); ?></td>
                                <td class="is-num"><?php echo rpos_e(Draft_rules::money((int) $rpos_l['price'])); ?></td>
                                <td class="is-num"><?php echo rpos_e(Draft_rules::money((int) $rpos_l['amount'])); ?></td>
                                <td><?php echo (int) $rpos_l['item_id'] > 0 ? rpos_e((string) $rpos_l['item_name']) : '<span class="rpos-drafts-soft">—</span>'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
            <?php endif; ?>

            <p class="rpos-drpanel-open">
                <a href="<?php echo rpos_e(rpos_url('receiving_drafts/show/' . $rpos_did)); ?>" class="tw-btn tw-btn-default tw-btn-sm"><?php echo rpos_icon('eye-open'); ?><?php echo rpos_t('rpos_drafts_panel_open'); ?></a>
            </p>
        </article>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>
