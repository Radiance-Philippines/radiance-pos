<?php
/*
 * The timesheet (#173, modules/timesheet): the range and branch, whether every punch is as it was made, each person's
 * days (in, out, hours, the fixes), a missed punch added, a wrong one set aside, and the punches refused. Settings' rows
 * and rpos-phones.css's cards. $from, $to, $location, $branches, $people, $sheet (core/TimeClock::timesheet),
 * $refusals, $broken (null or where), $clock_setup (may set the time-clock PC), $done
 * While phones can't time in (#344, core/TimeClock::PHONES_PAUSED): a short note under the head; the hours, the fixes
 * and the refused tries stay as they are.
 */
$rpos_hm = static fn (string $at): string => date(str_replace(':s', '', \Radiance\AppConfig::get('timeformat', 'h:i A')), strtotime($at));
$rpos_day = static function (string $day): string {
    $days = explode(',', \Radiance\Lang::line('rpos_home_weekdays'));
    $t = strtotime($day);

    return ($days[(int) date('w', $t)] ?? date('D', $t)) . ' ' . date(str_replace(':s', '', \Radiance\AppConfig::get('dateformat', 'm/d/Y')), $t);
};
$rpos_hours = static fn (int $m): string => intdiv($m, 60) . ':' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT);
$rpos_q = '&from=' . rawurlencode($from) . '&to=' . rawurlencode($to) . ($location !== null ? '&location=' . (int) $location : '');
\Radiance\Lang::load('rpos_home');
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-phones.css')); ?>">
<div class="rpos-phones rpos-timesheet" data-rpos-timesheet>
    <header class="rpos-phones-head">
        <?php echo rpos_module_icon('clock', ''); ?>
        <div>
            <h1><?php echo rpos_t('rpos_timesheet_title'); ?></h1>
            <p><?php echo rpos_t('rpos_timesheet_lead'); ?></p>
        </div>
    </header>
    <?php if (\Radiance\TimeClock::PHONES_PAUSED) : ?>
    <div class="rpos-clock-off-card rpos-phones-retired" role="status" data-rpos-clock-paused>
        <p><?php echo rpos_icon('pause'); ?><span><b><?php echo rpos_t('rpos_clock_paused_title'); ?>.</b> <?php echo rpos_t('rpos_clock_paused'); ?></span></p>
    </div>
    <?php endif; ?>
    <?php $rpos_done = $done !== null && in_array($done, ['voided', 'added', 'nothing'], true) ? rpos_t('rpos_timesheet_done_' . $done) : null; ?>
    <?php if ($rpos_done !== null && !isset($sheet[(int) ($done_person ?? 0)])) : ?>
    <p class="rpos-note" role="status"><?php echo $rpos_done; ?></p>
    <?php endif; ?>
    <?php if ($broken !== null) : ?>
    <p class="rpos-note is-danger" role="alert" data-rpos-timesheet-broken><?php echo rpos_t('rpos_timesheet_broken', (string) $broken['id']); ?></p>
    <?php else : ?>
    <p class="rpos-phones-chip is-proven" data-rpos-timesheet-whole><?php echo rpos_t('rpos_timesheet_whole'); ?></p>
    <?php endif; ?>

    <form method="get" action="<?php echo rpos_e(rpos_url('timesheet')); ?>" class="rpos-timesheet-filter">
        <label><?php echo rpos_t('rpos_timesheet_from'); ?> <input type="date" name="from" value="<?php echo rpos_e($from); ?>" class="tw-input"></label>
        <label><?php echo rpos_t('rpos_timesheet_to'); ?> <input type="date" name="to" value="<?php echo rpos_e($to); ?>" class="tw-input"></label>
        <?php if (count($branches) > 1) : ?>
        <label><?php echo rpos_t('rpos_clock_branch'); ?>
            <select name="location" class="tw-input">
                <option value="0"><?php echo rpos_t('rpos_timesheet_all_branches'); ?></option>
                <?php foreach ($branches as $rpos_id => $rpos_name) : ?><option value="<?php echo (int) $rpos_id; ?>"<?php echo $location === $rpos_id ? ' selected' : ''; ?>><?php echo rpos_e($rpos_name); ?></option><?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <button type="submit" class="tw-btn tw-btn-default tw-btn-sm"><span class="glyphicon glyphicon-filter" aria-hidden="true"></span> <?php echo rpos_t('rpos_timesheet_show'); ?></button>
        <a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e(rpos_url('timesheet/csv') . '?' . ltrim($rpos_q, '&')); ?>"><span class="glyphicon glyphicon-download-alt" aria-hidden="true"></span> CSV</a>
        <?php if ($clock_setup) : ?>
        <a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e(rpos_url('clock') . '?setup=1'); ?>"><span class="glyphicon glyphicon-time" aria-hidden="true"></span> <?php echo rpos_t('rpos_timesheet_clock_pc'); ?></a>
        <?php endif; ?>
    </form>

    <?php if ($sheet === []) : ?>
    <p class="rpos-note" data-rpos-timesheet-none><?php echo rpos_t('rpos_timesheet_none'); ?></p>
    <?php endif; ?>
    <ul class="rpos-phones-list">
        <?php foreach ($sheet as $rpos_person => $rpos_days) : ?>
        <li class="rpos-phones-person rpos-timesheet-person" id="rpos-timesheet-person-<?php echo (int) $rpos_person; ?>" data-rpos-timesheet-person="<?php echo (int) $rpos_person; ?>">
            <?php if ($rpos_done !== null && (int) ($done_person ?? 0) === (int) $rpos_person) : ?>
            <p class="rpos-note rpos-timesheet-done" role="status"><?php echo $rpos_done; ?></p>
            <?php endif; ?>
            <div class="rpos-phones-who"><b><?php echo rpos_e($people[$rpos_person] ?? ('#' . $rpos_person)); ?></b>
                <small><?php echo rpos_t('rpos_timesheet_total', $rpos_hours(array_sum(array_column($rpos_days, 'minutes')))); ?></small></div>
            <table class="rpos-timesheet-days">
                <?php foreach ($rpos_days as $rpos_d => $rpos_day_data) : ?>
                <tr>
                    <th scope="row"><?php echo rpos_e($rpos_day($rpos_d)); ?></th>
                    <td>
                        <?php foreach ($rpos_day_data['punches'] as $rpos_p) : ?>
                        <?php $rpos_class = 'rpos-timesheet-punch is-' . $rpos_p['kind'] . (($rpos_p['void'] ?? null) !== null ? ' is-void' : '') . (isset($rpos_p['fix']) ? ' is-fix' : ''); ?>
                        <?php $rpos_label = rpos_t('rpos_timesheet_' . $rpos_p['kind']) . ' ' . rpos_e($rpos_hm($rpos_p['at'])); ?>
                        <?php // how the punch was proven (#203): the shop's Wi-Fi marked on the chip, either one in its tooltip ?>
                        <?php $rpos_proof = isset($rpos_p['proof']) ? rpos_t('rpos_timesheet_proof') . ': ' . rpos_t($rpos_p['proof'] === 'wifi' ? 'rpos_timesheet_proof_wifi' : 'rpos_timesheet_proof_location') : ''; ?>
                        <?php if (($rpos_p['proof'] ?? '') === 'wifi') : ?>
                        <?php $rpos_label .= ' <span class="glyphicon glyphicon-wifi" data-rpos-proof="wifi" aria-hidden="true"></span><span class="tw-sr-only">' . rpos_t('rpos_timesheet_proof_wifi') . '</span>'; ?>
                        <?php endif; ?>
                        <?php if (isset($rpos_p['punch_id']) && ($rpos_p['void'] ?? null) === null) : ?>
                        <details class="<?php echo rpos_e($rpos_class); ?>" name="rpos-timesheet-punch" data-rpos-timesheet-punch title="<?php echo rpos_e(trim((string) ($rpos_p['fix'] ?? '') . ' ' . $rpos_proof)); ?>">
                            <summary><?php echo $rpos_label; ?> <span class="glyphicon glyphicon-chevron-down" aria-hidden="true"></span></summary>
                            <form method="post" action="<?php echo rpos_e(rpos_url('timesheet/void/' . (int) $rpos_p['punch_id']) . '?' . ltrim($rpos_q, '&')); ?>" class="rpos-timesheet-void">
                                <?php echo rpos_csrf_field(); ?>
                                <input name="reason" required maxlength="300" class="tw-input" placeholder="<?php echo rpos_t('rpos_timesheet_why_void'); ?>" aria-label="<?php echo rpos_t('rpos_timesheet_why_void'); ?>">
                                <button type="submit" class="tw-btn tw-btn-default tw-btn-sm"><span class="glyphicon glyphicon-remove" aria-hidden="true"></span> <?php echo rpos_t('rpos_timesheet_void'); ?></button>
                            </form>
                        </details>
                        <?php else : ?>
                        <span class="<?php echo rpos_e($rpos_class); ?>" title="<?php echo rpos_e(trim((string) ($rpos_p['void'] ?? $rpos_p['fix'] ?? '') . ' ' . $rpos_proof)); ?>"><?php echo $rpos_label; ?></span>
                        <?php endif; ?>
                        <?php endforeach; ?>
                    </td>
                    <td class="rpos-timesheet-hours"><?php echo rpos_e($rpos_hours($rpos_day_data['minutes'])); ?><?php echo $rpos_day_data['open'] ? ' · ' . rpos_t('rpos_timesheet_open') : ''; ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
        </li>
        <?php endforeach; ?>
    </ul>

    <details class="rpos-timesheet-add">
        <summary><span class="glyphicon glyphicon-plus" aria-hidden="true"></span> <?php echo rpos_t('rpos_timesheet_add'); ?></summary>
        <form method="post" action="<?php echo rpos_e(rpos_url('timesheet/add') . '?' . ltrim($rpos_q, '&')); ?>" class="rpos-timesheet-filter" data-rpos-timesheet-add>
            <?php echo rpos_csrf_field(); ?>
            <select name="person_id" class="tw-input" aria-label="<?php echo rpos_t('rpos_timesheet_person'); ?>"><?php foreach ($people as $rpos_id => $rpos_name) : ?><option value="<?php echo (int) $rpos_id; ?>"><?php echo rpos_e($rpos_name); ?></option><?php endforeach; ?></select>
            <select name="location_id" class="tw-input" aria-label="<?php echo rpos_t('rpos_clock_branch'); ?>"><?php foreach ($branches as $rpos_id => $rpos_name) : ?><option value="<?php echo (int) $rpos_id; ?>"><?php echo rpos_e($rpos_name); ?></option><?php endforeach; ?></select>
            <select name="kind" class="tw-input" aria-label="<?php echo rpos_t('rpos_timesheet_kind'); ?>"><option value="in"><?php echo rpos_t('rpos_timesheet_in'); ?></option><option value="out"><?php echo rpos_t('rpos_timesheet_out'); ?></option></select>
            <input type="date" name="date" required max="<?php echo date('Y-m-d'); ?>" class="tw-input" aria-label="<?php echo rpos_t('rpos_timesheet_day'); ?>">
            <input type="time" name="time" required class="tw-input" aria-label="<?php echo rpos_t('rpos_timesheet_time'); ?>">
            <input name="reason" required maxlength="300" class="tw-input" placeholder="<?php echo rpos_t('rpos_timesheet_why_add'); ?>" aria-label="<?php echo rpos_t('rpos_timesheet_why_add'); ?>">
            <button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><span class="glyphicon glyphicon-plus" aria-hidden="true"></span> <?php echo rpos_t('rpos_timesheet_add_save'); ?></button>
        </form>
    </details>

    <?php if ($refusals !== []) : ?>
    <section class="rpos-timesheet-refusals" data-rpos-timesheet-refusals>
        <h2><?php echo rpos_t('rpos_timesheet_refused_title'); ?></h2>
        <ul>
            <?php foreach ($refusals as $rpos_r) : ?>
            <li><b><?php echo rpos_e($people[(int) $rpos_r['person_id']] ?? '#' . (int) $rpos_r['person_id']); ?></b> · <?php echo rpos_e($rpos_day(substr((string) $rpos_r['at'], 0, 10)) . ' ' . $rpos_hm((string) $rpos_r['at'])); ?> · <?php echo rpos_t('rpos_timesheet_refused_' . (string) $rpos_r['reason'], \Radiance\TimeClock::far((int) $rpos_r['distance'])); ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
</div>
