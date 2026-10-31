<?php
/*
 * The Investigation page (#131, Investigation::index): Radiance support only. The range and the branch; then each person
 * against the shop (drawn at once) and every check, each drawn when it comes near on the screen (Investigation::section),
 * so a long history never holds the whole page; the sections to jump to (#147) and one person to look at (#148).
 * $range, $from_day, $to_day, $location, $locations, $person, $people, $checks, $query
 */
$rpos_section = static fn (string $check): string => rpos_url('investigation/section/' . $check) . '?' . $query;
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-investigation.css')); ?>">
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

    <?php // the sections, to jump to one: the page is long (owner, 2026-10-28: "assess mo ba kung ma gegets ko to kung mag iiscroll ako sa isang napaka habang page", #147) ?>
    <nav class="rpos-rca-nav" aria-label="<?php echo rpos_t('rpos_investigation_sections'); ?>">
        <span class="rpos-rca-nav-label"><?php echo rpos_t('rpos_investigation_sections'); ?></span>
        <a href="#rpos-rca-story"><?php echo rpos_t('rpos_investigation_story'); ?></a>
        <a href="#rpos-rca-scorecard"><?php echo rpos_t('rpos_investigation_scorecard'); ?></a>
        <?php foreach ($checks as $rpos_check) : ?>
        <a href="#rpos-rca-<?php echo rpos_e($rpos_check); ?>" data-rpos-rca-nav="<?php echo rpos_e($rpos_check); ?>"><?php echo rpos_t('rpos_investigation_' . $rpos_check); ?></a>
        <?php endforeach; ?>
    </nav>

    <section class="rpos-rca-card rpos-rca-story" id="rpos-rca-story" hx-get="<?php echo rpos_e($rpos_section('story')); ?>" hx-trigger="load" hx-swap="innerHTML">
        <h2 class="rpos-rca-card-title"><?php echo rpos_t('rpos_investigation_story'); ?></h2>
        <p class="rpos-rca-loading"><?php echo rpos_t('rpos_investigation_loading'); ?></p>
    </section>
    <section class="rpos-rca-card" id="rpos-rca-scorecard" hx-get="<?php echo rpos_e($rpos_section('scorecard')); ?>" hx-trigger="load" hx-swap="innerHTML">
        <h2 class="rpos-rca-card-title"><?php echo rpos_t('rpos_investigation_scorecard'); ?></h2>
        <p class="rpos-rca-loading"><?php echo rpos_t('rpos_investigation_loading'); ?></p>
    </section>
    <?php foreach ($checks as $rpos_check) : ?>
    <section class="rpos-rca-card" id="rpos-rca-<?php echo rpos_e($rpos_check); ?>" data-rpos-rca-check="<?php echo rpos_e($rpos_check); ?>" hx-get="<?php echo rpos_e($rpos_section($rpos_check)); ?>" hx-trigger="revealed" hx-swap="innerHTML">
        <h2 class="rpos-rca-card-title"><?php echo rpos_t('rpos_investigation_' . $rpos_check); ?></h2>
        <p class="rpos-rca-loading"><?php echo rpos_t('rpos_investigation_loading'); ?></p>
    </section>
    <?php endforeach; ?>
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
