<?php
/*
 * One check of the Investigation page (#131, Investigation::section): its title, how many and what they add up to, why
 * it is looked at, and the records behind it (the largest or newest first), each with its marks. $check, $result,
 * $columns, $cell, $marks, $summary; Sinag's word over it, the records folded under it (#147): $explain
 */
$rpos_rows = $result['rows'] ?? [];
$rpos_with_marks = in_array($check, ['voids', 'returns', 'scpwd_ids', 'stock_adjustments', 'selling_gaps', 'dr_lines'], true);
$rpos_why = $check === 'off_hours'
    ? rpos_t('rpos_investigation_off_hours_why', implode(', ', array_map(static fn (int $h): string => sprintf('%02d:00', $h), $result['hours'] ?? [])))
    : rpos_t('rpos_investigation_' . $check . '_why');
?>
<div class="rpos-rca-card-head">
    <h2 class="rpos-rca-card-title"><?php echo rpos_t('rpos_investigation_' . $check); ?></h2>
    <span class="rpos-rca-count<?php echo $rpos_rows !== [] ? ' has-findings' : ''; ?>"><?php echo rpos_e($summary); ?></span>
</div>
<?php if ($explain === null || $explain['found'] === 0) : ?>
    <p class="rpos-rca-none"><?php echo rpos_t('rpos_investigation_none'); ?></p>
    <?php if ($check === 'dr_lines' && (int) ($result['lines'] ?? 0) === 0) : // no DR to check yet (#198): where they come from ?>
    <p class="rpos-rca-why"><?php echo rpos_t('rpos_investigation_dr_lines_empty'); ?></p>
    <p><a href="<?php echo rpos_e(rpos_url('receiving_drafts/upload')); ?>" class="tw-btn tw-btn-primary tw-btn-sm"><span class="glyphicon glyphicon-camera">&nbsp;</span><?php \Radiance\Lang::load('rpos_drafts'); echo rpos_t('rpos_drafts_upload'); ?></a></p>
    <?php endif; ?>
<?php else : ?>
<?php // Sinag's word over the check (#147): what was found, how it happens, a bug or not, how to fix it ?>
<div class="rpos-rca-sinag">
    <div class="rpos-rca-sinag-face" aria-hidden="true"><?php $rpos_sinag = ['id' => 'rpos-rca-sinag-' . $check, 'face' => 'warning', 'size' => 44]; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></div>
    <dl class="rpos-rca-sinag-says">
        <?php foreach (['what', 'how', 'bug', 'fix'] as $rpos_part) : ?>
        <div class="is-<?php echo $rpos_part; ?>"><dt><?php echo rpos_t('rpos_investigation_explain_' . $rpos_part); ?></dt><dd><?php echo rpos_e($explain[$rpos_part]); ?></dd></div>
        <?php endforeach; ?>
    </dl>
</div>
<details class="rpos-rca-records"<?php echo count($rpos_rows) <= 3 ? ' open' : ''; ?>>
    <summary><?php echo rpos_e(\Radiance\Lang::line('rpos_investigation_show_records', (string) count($rpos_rows))); ?></summary>
    <p class="rpos-rca-why"><?php echo $rpos_why; ?></p>
    <?php if ($rpos_rows !== []) : ?>
<div class="rpos-rca-table-wrap">
    <table class="rpos-rca-table">
        <thead><tr>
            <?php foreach ($columns as $rpos_column) : ?><th scope="col"><?php echo rpos_t('rpos_investigation_col_' . $rpos_column[0]); ?></th><?php endforeach; ?>
            <?php if ($rpos_with_marks) : ?><th scope="col"><?php echo rpos_t('rpos_investigation_col_marks'); ?></th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($rpos_rows as $rpos_row) : $rpos_m = $marks($check, $rpos_row); ?>
            <tr<?php echo $rpos_m !== [] ? ' class="is-marked"' : ''; ?>>
                <?php foreach ($columns as $rpos_column) : ?><td data-label="<?php echo rpos_t('rpos_investigation_col_' . $rpos_column[0]); ?>"<?php echo in_array($rpos_column[2], ['money', 'qty', 'int'], true) ? ' class="is-num"' : ''; ?>><?php echo $cell($rpos_row, $rpos_column); ?></td><?php endforeach; ?>
                <?php if ($rpos_with_marks) : ?>
                <td class="rpos-rca-marks"><?php foreach ($rpos_m as $rpos_mark) : ?><span class="rpos-rca-mark"><?php echo rpos_t('rpos_investigation_mark_' . $rpos_mark); ?></span><?php endforeach; ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
    <?php endif; ?>
</details>
<?php endif; ?>
