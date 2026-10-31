<?php
/*
 * The Investigation page (#131, Investigation::index): Radiance support only. The range, the person and the branch
 * (#148); then the sections as steps (#185): the story, each person against the shop and every check, one at a time
 * with Back / Next and a rail of every step to jump to (#147), each drawn when it is shown (Investigation::section),
 * so a long history never holds the whole page. The whole width of the screen.
 * $range, $from_day, $to_day, $location, $locations, $person, $people, $checks, $query
 */
$rpos_section = static fn (string $check): string => rpos_url('investigation/section/' . $check) . '?' . $query;
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-investigation.css')); ?>">
<script src="<?php echo rpos_e(rpos_asset('js/rpos-investigation.js')); ?>" defer></script>
<div class="rpos-rca" data-rpos-rca>
    <header class="rpos-rca-head">
        <?php echo rpos_module_icon('investigation', '', 'rpos-rca-icon'); ?>
        <div>
            <h1 class="rpos-rca-title"><?php echo rpos_t('rpos_investigation_title'); ?></h1>
            <p class="rpos-rca-lead"><?php echo rpos_t('rpos_investigation_lead'); ?></p>
        </div>
    </header>

    <form class="rpos-rca-filters" method="get" action="<?php echo rpos_e(rpos_url('investigation')); ?>" data-rpos-rca-filters>
        <label><span><?php echo rpos_t('rpos_investigation_range'); ?></span>
            <select name="range" class="tw-input tw-input-sm" data-rpos-rca-range>
                <?php foreach (Investigation::RANGES as $rpos_r) : ?>
                <option value="<?php echo $rpos_r; ?>"<?php echo $rpos_r === $range ? ' selected' : ''; ?>><?php echo rpos_t('rpos_investigation_range_' . $rpos_r); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label data-rpos-rca-dates<?php echo $range === 'custom' ? '' : ' hidden'; ?>><span><?php echo rpos_t('rpos_investigation_from'); ?></span><input type="date" name="from" class="tw-input tw-input-sm" value="<?php echo rpos_e($range === 'custom' ? $from_day : ''); ?>"></label>
        <label data-rpos-rca-dates<?php echo $range === 'custom' ? '' : ' hidden'; ?>><span><?php echo rpos_t('rpos_investigation_to'); ?></span><input type="date" name="to" class="tw-input tw-input-sm" value="<?php echo rpos_e($range === 'custom' ? $to_day : ''); ?>"></label>
        <label><span><?php echo rpos_t('rpos_investigation_person'); ?></span>
            <select name="person" class="tw-input tw-input-sm">
                <option value="0"><?php echo rpos_t('rpos_investigation_person_all'); ?></option>
                <?php foreach ($people as $rpos_id => $rpos_name) : ?>
                <option value="<?php echo (int) $rpos_id; ?>"<?php echo $rpos_id === $person ? ' selected' : ''; ?>><?php echo rpos_e($rpos_name); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if (count($locations) > 1) : ?>
        <label><span><?php echo rpos_t('rpos_investigation_location'); ?></span>
            <select name="location" class="tw-input tw-input-sm">
                <option value="0"><?php echo rpos_t('rpos_investigation_location_all'); ?></option>
                <?php foreach ($locations as $rpos_id => $rpos_name) : ?>
                <option value="<?php echo (int) $rpos_id; ?>"<?php echo $rpos_id === $location ? ' selected' : ''; ?>><?php echo rpos_e($rpos_name); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><?php echo rpos_icon('filter'); ?><?php echo rpos_t('rpos_investigation_apply'); ?></button>
    </form>

    <?php
    // one section at a time, Back / Next (#185; owner, 2026-10-31: "again long form sabe ko dapat na next next ito"; before
    // that #147: "assess mo ba kung ma gegets ko to kung mag iiscroll ako sa isang napaka habang page"): the sections are
    // the steps; the rail beside them (above them on a narrower screen) shows where one is and jumps to any of them; the
    // step is the address's #rpos-rca-<section>, so a refresh or a link keeps it. Each section is asked for when it is
    // shown, the next one with it (public/js/rpos-investigation.js); without that script they all stand one under another.
    $rpos_steps = array_merge(['story', 'scorecard'], $checks);
    $rpos_of = \Radiance\Lang::line('rpos_investigation_step_of', '%1', '%2');
    $rpos_first = rpos_t('rpos_investigation_step_of', '1', (string) count($rpos_steps));
    ?>
    <div class="rpos-rca-steps" data-rpos-rca-steps data-rpos-rca-of="<?php echo rpos_e($rpos_of); ?>">
    <nav class="rpos-rca-nav" aria-label="<?php echo rpos_t('rpos_investigation_sections'); ?>" data-rpos-rca-rail>
        <p class="rpos-rca-nav-head"><span class="rpos-rca-nav-label"><?php echo rpos_t('rpos_investigation_sections'); ?></span> <span class="rpos-rca-nav-count" data-rpos-rca-count><?php echo $rpos_first; ?></span></p>
        <ol class="rpos-rca-nav-list">
            <?php foreach ($rpos_steps as $rpos_n => $rpos_step) : ?>
            <li><a href="#rpos-rca-<?php echo rpos_e($rpos_step); ?>" data-rpos-rca-nav="<?php echo rpos_e($rpos_step); ?>"><span class="rpos-rca-nav-n" aria-hidden="true"><?php echo $rpos_n + 1; ?></span><span class="rpos-rca-nav-name"><?php echo rpos_t('rpos_investigation_' . $rpos_step); ?></span></a></li>
            <?php endforeach; ?>
        </ol>
    </nav>

    <div class="rpos-rca-stage">
    <div class="rpos-rca-pager rpos-rca-pager-top" data-rpos-rca-pager hidden>
        <span class="rpos-rca-pager-count" data-rpos-rca-count><?php echo $rpos_first; ?></span>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" data-rpos-rca-go="-1"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_investigation_back'); ?></button>
        <button type="button" class="tw-btn tw-btn-primary tw-btn-sm" data-rpos-rca-go="1"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_investigation_next'); ?></button>
    </div>
    <section class="rpos-rca-card rpos-rca-story" id="rpos-rca-story" hx-get="<?php echo rpos_e($rpos_section('story')); ?>" hx-trigger="load" hx-swap="innerHTML" data-rpos-rca-step tabindex="-1">
        <h2 class="rpos-rca-card-title"><?php echo rpos_t('rpos_investigation_story'); ?></h2>
        <p class="rpos-rca-loading"><?php echo rpos_t('rpos_investigation_loading'); ?></p>
    </section>
    <section class="rpos-rca-card" id="rpos-rca-scorecard" hx-get="<?php echo rpos_e($rpos_section('scorecard')); ?>" hx-trigger="load" hx-swap="innerHTML" data-rpos-rca-step tabindex="-1">
        <h2 class="rpos-rca-card-title"><?php echo rpos_t('rpos_investigation_scorecard'); ?></h2>
        <p class="rpos-rca-loading"><?php echo rpos_t('rpos_investigation_loading'); ?></p>
    </section>
    <?php foreach ($checks as $rpos_check) : ?>
    <section class="rpos-rca-card" id="rpos-rca-<?php echo rpos_e($rpos_check); ?>" data-rpos-rca-check="<?php echo rpos_e($rpos_check); ?>" hx-get="<?php echo rpos_e($rpos_section($rpos_check)); ?>" hx-trigger="rpos-rca-show once" hx-swap="innerHTML" data-rpos-rca-step tabindex="-1">
        <h2 class="rpos-rca-card-title"><?php echo rpos_t('rpos_investigation_' . $rpos_check); ?></h2>
        <p class="rpos-rca-loading"><?php echo rpos_t('rpos_investigation_loading'); ?></p>
    </section>
    <?php endforeach; ?>
    <div class="rpos-rca-pager rpos-rca-pager-bottom" data-rpos-rca-pager hidden>
        <button type="button" class="tw-btn tw-btn-default" data-rpos-rca-go="-1"><?php echo rpos_icon('arrow-left'); ?><span class="rpos-rca-pager-words"><?php echo rpos_t('rpos_investigation_back'); ?><small data-rpos-rca-name="-1"></small></span></button>
        <span class="rpos-rca-pager-count" data-rpos-rca-count><?php echo $rpos_first; ?></span>
        <button type="button" class="tw-btn tw-btn-primary" data-rpos-rca-go="1"><?php echo rpos_icon('arrow-right'); ?><span class="rpos-rca-pager-words"><?php echo rpos_t('rpos_investigation_next'); ?><small data-rpos-rca-name="1"></small></span></button>
    </div>
    </div>
    </div>
</div>
<script>
// the From and To days only for a range of one's own
(function () {
    var range = document.querySelector('[data-rpos-rca-range]');
    if (!range) { return; }
    range.addEventListener('change', function () {
        document.querySelectorAll('[data-rpos-rca-dates]').forEach(function (label) { label.hidden = range.value !== 'custom'; });
    });
}());
</script>
