<?php
/*
 * The story (#135, Investigation_checks::story): the shop's records told in order, in plain words, in the screen's
 * language: the overview, month by month what stands out, the people, and what to check next. Things to review, not
 * proof; values at the item's cost today. $result
 */
$rpos_tl = \Radiance\Lang::code() === 'tl-PH';
$rpos_months = $rpos_tl
    ? ['Enero', 'Pebrero', 'Marso', 'Abril', 'Mayo', 'Hunyo', 'Hulyo', 'Agosto', 'Setyembre', 'Oktubre', 'Nobyembre', 'Disyembre']
    : ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
$rpos_month = static fn (string $ym): string => preg_match('/^(\d{4})-(\d{2})/', $ym, $m) === 1 ? $rpos_months[(int) $m[2] - 1] . ' ' . $m[1] : $ym;
$rpos_day = static fn (string $d): string => ($t = strtotime($d)) !== false ? $rpos_months[(int) date('n', $t) - 1] . ' ' . date('j, Y', $t) : $d;
$rpos_peso = static fn (int $c): string => \Radiance\Money::format($c);
$rpos_list = static fn (array $words): string => implode(', ', array_map(static fn ($w): string => (string) $w, $words));
$rpos_rate = static fn (float $v): string => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
$rpos_say = static function (array $e) use ($rpos_month, $rpos_day, $rpos_peso, $rpos_list, $rpos_rate): string {
    $t = static fn (string $key, string ...$args): string => \Radiance\Lang::line('rpos_investigation_story_' . $key, ...$args);

    return match ($e['kind']) {
        'receiving_start' => $t('receiving_start', $e['who']),
        'receiving_single' => $t('receiving_single', $e['who'], (string) $e['n'], (string) $e['single'], (string) $e['day_n'], $rpos_day($e['day'])),
        'cut_spike' => $t('cut_spike', (string) $e['n'], $rpos_peso($e['value']), $rpos_peso($e['usual']), $e['who'], $rpos_list($e['items']))
            . ($e['reasons'] !== [] ? ' ' . $t('cut_reasons', $rpos_list(array_map(static fn (string $r): string => '"' . $r . '"', $e['reasons']))) : ' ' . $t('cut_no_reasons')),
        'received_then_cut' => $t('received_then_cut', $e['who'], $rpos_peso($e['value']), (string) $e['cut_items'], (string) $e['items']),
        'receiving_no_supplier' => $t('receiving_no_supplier', (string) $e['no_supplier'], (string) $e['n'], $e['who']),
        'shop_no_supplier' => $t('shop_no_supplier', (string) $e['no_supplier'], (string) $e['n']),
        'next_suppliers' => $t('next_suppliers'),
        'rate' => $t('rate_' . $e['mark'], $e['who'], $rpos_rate($e['rate']), $rpos_rate($e['usual'])),
        'cash_low' => $t('cash_low', $e['who'], $rpos_rate($e['rate']), $rpos_rate($e['usual'])),
        'below' => $t('below', $e['who'], (string) $e['n']),
        'short' => $t('short', $e['who'], (string) $e['n']),
        'returns_unsold' => $t('returns_unsold', $e['who'], (string) $e['n']),
        'short_run' => $t('short_run', $e['who'], (string) $e['short'], (string) $e['shifts'], (string) $e['run']),
        'gaps' => $t('gaps', $e['who'], (string) $e['n'], $rpos_peso((int) $e['value']), (string) $e['months'], $rpos_rate((float) $e['per_month'])),
        'late_stockin' => $t('late_stockin', $e['who'], (string) $e['late'], (string) $e['lines'], $rpos_rate((float) $e['share']), $rpos_rate((float) $e['median']), (string) $e['p75'], (string) $e['longest'], \Radiance\Money::format_quantity((int) $e['units']), $rpos_peso((int) $e['value'])),
        'scpwd_names' => $t('scpwd_names', (string) $e['n']),
        'suspended' => $t('suspended', (string) $e['n'], $rpos_peso((int) $e['value'])),
        'next_receipts' => $t('next_receipts', $e['who']),
        'next_recount' => $t('next_recount', $rpos_list($e['items'])),
        'next_reasons' => $t('next_reasons', (string) $e['n'], (string) $e['total']),
        'next_talk' => $t('next_talk'),
        default => '',
    };
};
$rpos_o = $result['overview'];
?>
<div class="rpos-rca-card-head">
    <h2 class="rpos-rca-card-title"><?php echo rpos_t('rpos_investigation_story'); ?></h2>
</div>
<p class="rpos-rca-why"><?php echo rpos_t('rpos_investigation_story_help'); ?></p>
<div class="rpos-rca-tale" data-rpos-rca-story>
    <?php if ((int) $rpos_o['sales'] > 0) : ?>
    <p class="rpos-rca-tale-lead"><?php echo rpos_e(\Radiance\Lang::line('rpos_investigation_story_overview', \Radiance\AppConfig::get('company'), number_format((int) $rpos_o['sales']), $rpos_day((string) $rpos_o['first_at']), $rpos_day((string) $rpos_o['last_at']), (string) $rpos_o['people'])); ?></p>
    <?php endif; ?>
    <?php if ($result['months'] === [] && $result['people'] === []) : ?>
    <p class="rpos-rca-none"><?php echo rpos_t('rpos_investigation_story_none'); ?></p>
    <?php endif; ?>
    <?php if ($result['months'] !== []) : ?>
    <ol class="rpos-rca-timeline">
        <?php foreach ($result['months'] as $rpos_m => $rpos_events) : ?>
        <li>
            <h3><?php echo rpos_e($rpos_month((string) $rpos_m)); ?></h3>
            <?php foreach ($rpos_events as $rpos_e) : ?><p class="is-<?php echo rpos_e($rpos_e['kind']); ?>"><?php echo rpos_e($rpos_say($rpos_e)); ?></p><?php endforeach; ?>
        </li>
        <?php endforeach; ?>
    </ol>
    <?php endif; ?>
    <?php if ($result['people'] !== []) : ?>
    <h3 class="rpos-rca-tale-head"><?php echo rpos_t('rpos_investigation_story_people'); ?></h3>
    <?php foreach ($result['people'] as $rpos_e) : ?><p class="is-<?php echo rpos_e($rpos_e['kind']); ?>"><?php echo rpos_e($rpos_say($rpos_e)); ?></p><?php endforeach; ?>
    <?php endif; ?>
    <?php if ($result['next'] !== []) : ?>
    <h3 class="rpos-rca-tale-head"><?php echo rpos_t('rpos_investigation_story_next'); ?></h3>
    <ul class="rpos-rca-next">
        <?php foreach ($result['next'] as $rpos_e) : ?><li><?php echo rpos_e($rpos_say($rpos_e)); ?></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <p class="rpos-rca-caution"><?php echo rpos_t('rpos_investigation_story_caution'); ?></p>
</div>
