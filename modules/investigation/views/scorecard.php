<?php
/*
 * Each person against the shop (#131, Investigation_checks::scorecard): their rates beside the shop's median; a marked
 * cell stands out (twice the median, or half for cash), and the people with the most marks come first; each person's
 * NTE (#132) with the page's range (never super's). $result, $query, $super
 */
\Radiance\Lang::load('rpos_nte');
$rpos_cols = [
    ['sales', 'sales', 'int'], ['amount', 'amount', 'money'], ['voids', 'voids_rate', 'rate'], ['returns', 'returns_rate', 'rate'], ['discounts', 'discounted_rate', 'rate'],
    ['scpwd', 'scpwd_rate', 'rate'], ['cash', 'cash_rate', 'rate'], ['below', 'below', 'int'], ['temp', 'temp_rate', 'rate'], ['stock', 'stock_value', 'money'],
    ['split', 'split_days', 'int'], ['late', 'late_rate', 'rate'], ['short', 'short', 'int'],
];
$rpos_mark_of = ['voids_rate' => 'voids_rate', 'returns_rate' => 'returns_rate', 'discounted_rate' => 'discounted_rate', 'scpwd_rate' => 'scpwd_rate', 'cash_rate' => 'cash_rate',
    'below' => 'below', 'temp_rate' => 'temp_rate', 'split_days' => 'split_days', 'late_rate' => 'late_rate', 'short' => 'short'];
$rpos_show = static function (mixed $value, string $as): string {
    if ($value === null) {
        return '–';
    }

    return match ($as) {
        'money' => rpos_e(\Radiance\Money::format((int) $value)),
        'rate' => rpos_e(rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.')),
        default => rpos_e((string) (int) $value),
    };
};
?>
<div class="rpos-rca-card-head">
    <h2 class="rpos-rca-card-title"><?php echo rpos_t('rpos_investigation_scorecard'); ?></h2>
</div>
<p class="rpos-rca-why"><?php echo rpos_t('rpos_investigation_scorecard_help'); ?></p>
<?php if ($result['rows'] === []) : ?>
    <p class="rpos-rca-none"><?php echo rpos_t('rpos_investigation_none'); ?></p>
<?php else : ?>
<div class="rpos-rca-table-wrap">
    <table class="rpos-rca-table rpos-rca-scorecard">
        <thead><tr>
            <th scope="col"><?php echo rpos_t('rpos_investigation_col_person'); ?></th>
            <?php foreach ($rpos_cols as $rpos_c) : ?><th scope="col" class="is-num"><?php echo rpos_t('rpos_investigation_col_' . $rpos_c[0]); ?></th><?php endforeach; ?>
            <th scope="col"><span class="tw-sr-only"><?php echo rpos_t('rpos_nte_make'); ?></span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($result['rows'] as $rpos_row) : ?>
            <tr data-rpos-rca-person="<?php echo (int) $rpos_row['person_id']; ?>"<?php echo isset($focus) && $focus === (int) $rpos_row['person_id'] ? ' class="is-focus"' : ''; ?>>
                <th scope="row"><?php echo rpos_e($rpos_row['who']); ?><?php if (!empty($rpos_row['idle'])) : ?> <small class="rpos-rca-idle"><?php echo rpos_t('rpos_investigation_idle'); ?></small><?php endif; ?></th>
                <?php foreach ($rpos_cols as $rpos_c) : $rpos_marked = isset($rpos_mark_of[$rpos_c[1]]) && in_array($rpos_mark_of[$rpos_c[1]], $rpos_row['marks'], true); ?>
                <td class="is-num<?php echo $rpos_marked ? ' is-marked' : ''; ?>" data-label="<?php echo rpos_t('rpos_investigation_col_' . $rpos_c[0]); ?>"><?php echo $rpos_show($rpos_row[$rpos_c[1]], $rpos_c[2]); ?></td>
                <?php endforeach; ?>
                <td><?php if ((int) $rpos_row['person_id'] !== $super) : ?><a class="rpos-rca-nte" href="<?php echo rpos_e(rpos_url('nte/person/' . (int) $rpos_row['person_id']) . '?' . $query); ?>" title="<?php echo rpos_t('rpos_nte_make'); ?>"><?php echo rpos_t('rpos_nte_short'); ?></a><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <th scope="row"><?php echo rpos_t('rpos_investigation_median'); ?></th>
            <?php foreach ($rpos_cols as $rpos_c) : ?><td class="is-num"><?php echo isset($result['medians'][$rpos_c[1]]) ? $rpos_show($result['medians'][$rpos_c[1]], 'rate') : ''; ?></td><?php endforeach; ?>
            <td></td>
        </tr></tfoot>
    </table>
</div>
<?php endif; ?>
