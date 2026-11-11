<?php
/*
 * The shop's setup (#91) and setup check (#95), one step at a time: the progress (every step's name on a wide screen,
 * "Step n of m" with a bar on a phone), the step's own problems first (Checks; the setup check's first page lists all
 * of them, each with the step that fixes it), the step's Settings sections, then Back / Set it later / Next. A plain
 * form post per step (multipart for the logo), so it works with scripts off; 44 px targets on phones.
 * Sinag sits by each step (#108; owner, 2026-10-25: "mascot should help the setup guide"): a short tip in its bubble
 * (what the step is for, what to have at hand), its face worried while the step has problems, "oops" when a save was
 * refused, happy when it passes; the one inline SVG of modules/templates/views/sinag.php.
 * A step that saves a tab Radiance support alone saves (BIR, VAT, the branch: core/SettingsTabs, #320) is shown
 * read-only to the rest, under Settings' note, and its Next goes on without saving ($read_only).
 * Reads: $mode ('wizard' | 'check'), $step, $steps, $c, $vat, $problems, $all_problems, $badge, $fixed, $coverage, $errors, $locations,
 * $finished, $read_only.
 */
use RposConfig\Form;
use RposConfig\Sections;

$v = static fn (string $key, string $default = ''): string => array_key_exists($key, $c) ? (string) $c[$key] : $default;
$rpos_def = Setup_state::STEPS[$step];
$rpos_at = (int) array_search($step, $steps, true);
$rpos_count = count($steps);
$rpos_prev = Setup_state::next($mode, $step, -1);
$rpos_next = Setup_state::next($mode, $step);
$rpos_fields = Sections::fields($rpos_def[2]);
$rpos_data = ['c' => $c, 'v' => $v, 'vat' => $vat, 'problems' => $problems, 'lists' => [], 'example' => $example ?? ''];
// which step fixes a setting (the overview's links)
$rpos_step_of = static function (string $field) use ($steps): ?string {
    foreach ($steps as $id) {
        if (in_array($field, Sections::fields(Setup_state::STEPS[$id][2]), true)) {
            return $id;
        }
    }

    return null;
};
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-config.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-setup.css')); ?>">
<script src="<?php echo rpos_asset('js/rpos-float.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-config.js'); ?>" defer></script>
<div id="config_page" class="rpos-config rpos-setup" data-rpos-base="<?php echo rpos_e(rpos_url()); ?>" data-rpos-failed="<?php echo rpos_t('config_saved_unsuccessfully'); ?>">
    <header class="rpos-setup-head">
        <div>
            <p class="rpos-setup-kicker"><?php echo rpos_t($mode === 'wizard' ? 'rpos_setup_kicker_wizard' : 'rpos_setup_kicker_check'); ?></p>
            <h1 class="rpos-setup-title"><?php echo rpos_e($mode === 'wizard' ? \Radiance\Lang::line('rpos_setup_title_wizard', $v('company')) : \Radiance\Lang::line('rpos_setup_title_check')); ?></h1>
        </div>
        <div class="rpos-setup-leave">
            <form method="post" action="<?php echo rpos_e(rpos_url('setup/not_now')); ?>"><?php echo rpos_csrf_field(); ?>
                <button type="submit" class="tw-btn tw-btn-default tw-btn-sm" title="<?php echo rpos_t('rpos_setup_not_now_title'); ?>"><?php echo rpos_icon($mode === 'wizard' ? 'time' : 'remove'); ?><?php echo rpos_t($mode === 'wizard' ? 'rpos_setup_not_now' : 'rpos_setup_close'); ?></button>
            </form>
            <?php if ($mode === 'wizard') : ?>
                <form method="post" action="<?php echo rpos_e(rpos_url('setup/skip')); ?>" onsubmit="return window.confirm(this.getAttribute('data-confirm'));" data-confirm="<?php echo rpos_t('rpos_setup_skip_confirm'); ?>"><?php echo rpos_csrf_field(); ?>
                    <button type="submit" class="tw-btn tw-btn-link tw-btn-sm"><?php echo rpos_icon('skip-forward'); ?><?php echo rpos_t('rpos_setup_skip'); ?></button>
                </form>
            <?php endif; ?>
        </div>
    </header>

    <nav class="rpos-setup-progress" aria-label="<?php echo rpos_t('rpos_setup_progress'); ?>">
        <p class="rpos-setup-count"><?php echo rpos_t('rpos_setup_step_of', (string) ($rpos_at + 1), (string) $rpos_count); ?></p>
        <div class="rpos-setup-bar" role="progressbar" aria-valuemin="1" aria-valuemax="<?php echo $rpos_count; ?>" aria-valuenow="<?php echo $rpos_at + 1; ?>" aria-label="<?php echo rpos_t('rpos_setup_progress'); ?>"><span style="width: <?php echo round(($rpos_at + 1) / $rpos_count * 100, 1); ?>%"></span></div>
        <ol class="rpos-setup-steps">
            <?php foreach ($steps as $rpos_i => $rpos_id) : ?>
                <li class="<?php echo $rpos_i < $rpos_at ? 'is-before' : ($rpos_i === $rpos_at ? 'is-current' : 'is-after'); ?>">
                    <a href="<?php echo rpos_e(rpos_url('setup/step/' . $rpos_id)); ?>"<?php echo $rpos_i === $rpos_at ? ' aria-current="step"' : ''; ?>><span class="rpos-setup-dot"><?php echo $rpos_i + 1; ?></span><span class="rpos-setup-name"><?php echo rpos_t(Setup_state::STEPS[$rpos_id][0]); ?></span></a>
                </li>
            <?php endforeach; ?>
        </ol>
    </nav>

    <section class="rpos-setup-card" aria-labelledby="rpos_setup_step_title">
        <h2 class="rpos-setup-step-title" id="rpos_setup_step_title"><?php echo rpos_t($rpos_def[0]); ?></h2>
        <p class="rpos-setup-step-intro"><?php echo rpos_t($rpos_def[1]); ?></p>

        <?php $rpos_face = Setup_state::face($problems, $errors); ?>
        <aside class="rpos-guide rpos-guide-<?php echo $rpos_face; ?>" aria-label="<?php echo rpos_t('rpos_setup_guide_label'); ?>" data-rpos-guide="<?php echo rpos_e($step); ?>">
            <div class="rpos-guide-sinag" aria-hidden="true"><?php $rpos_sinag = ['face' => $rpos_face, 'size' => 84]; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></div>
            <div class="rpos-guide-bubble">
                <p class="rpos-guide-tip"><?php echo rpos_t($rpos_def[5]); ?></p>
                <?php if ($errors !== []) : ?>
                    <p class="rpos-guide-status"><?php echo rpos_t('rpos_setup_guide_errors'); ?></p>
                <?php elseif ($problems !== []) : ?>
                    <p class="rpos-guide-status"><?php echo rpos_t($step === 'overview' ? 'rpos_setup_guide_problems_all' : 'rpos_setup_guide_problems', (string) count($problems)); ?></p>
                <?php elseif ($step !== 'overview') : ?>
                    <p class="rpos-guide-status"><?php echo rpos_t('rpos_setup_guide_ok'); ?></p>
                <?php endif; ?>
            </div>
        </aside>

        <?php if (!empty($finished)) : ?>
            <p class="rpos-note rpos-note-ok" role="status"><?php echo rpos_t('rpos_setup_check_recorded', $v(Setup_state::CHECKED)); ?></p>
        <?php endif; ?>

        <?php if ($step === 'overview') : ?>
            <?php // the "BIR Compliant" badge (#100): earned, or how many of its checks are left ?>
            <p class="rpos-setup-badge"><?php echo Form::bir_badge($badge['ok'], $badge['count']); ?> <span><?php echo rpos_t($badge['ok'] ? 'rpos_setup_badge_ok_text' : 'rpos_setup_badge_fix_text'); ?></span></p>
            <?php $training ??= null; require dirname(__DIR__, 2) . '/training/views/offer.php'; /* the free training (#104) */ ?>
            <?php if ($all_problems === []) : ?>
                <p class="rpos-note rpos-note-ok"><?php echo rpos_t('rpos_setup_overview_none'); ?></p>
            <?php else : ?>
                <div class="rpos-checks" role="status">
                    <p class="rpos-checks-title"><?php echo rpos_t('rpos_setup_checks_title', (string) count($all_problems)); ?></p>
                    <ul>
                        <?php foreach ($all_problems as $rpos_p) : ?>
                            <?php
                            $rpos_field = $rpos_p['fields'][0] ?? '';
                            $rpos_fix = $rpos_field !== '' ? $rpos_step_of($rpos_field) : null;
                            $rpos_tab = $rpos_fix === null && $rpos_field !== '' ? Sections::tab_of($rpos_field) : null;
                            ?>
                            <li class="rpos-check rpos-check-<?php echo $rpos_p['level'] === 'refuse' ? 'refuse' : 'warn'; ?>" data-rpos-check="<?php echo rpos_e($rpos_p['id']); ?>">
                                <span class="glyphicon glyphicon-<?php echo $rpos_p['level'] === 'refuse' ? 'exclamation-sign' : 'warning-sign'; ?>" aria-hidden="true"></span>
                                <span><?php echo rpos_e($rpos_p['message']); ?></span>
                                <?php if (isset($rpos_p['href'])) : ?>
                                    <a class="rpos-check-go" href="<?php echo rpos_e(rpos_url((string) $rpos_p['href'])); ?>"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_setup_check_open_tab', \Radiance\Lang::line('module_' . $rpos_field)); ?></a>
                                <?php elseif ($rpos_fix !== null) : ?>
                                    <a class="rpos-check-go" href="<?php echo rpos_e(rpos_url('setup/step/' . $rpos_fix) . '#' . $rpos_field); ?>"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_setup_fix_in', \Radiance\Lang::line(Setup_state::STEPS[$rpos_fix][0])); ?></a>
                                <?php elseif ($rpos_field === 'item_categories') : ?>
                                    <a class="rpos-check-go" href="<?php echo rpos_e(rpos_url('items/categories')); ?>"><?php echo rpos_icon('folder'); ?><?php echo rpos_t('rpos_setup_coverage_open'); ?></a>
                                <?php elseif (in_array($rpos_field, ['taxes', 'customers'], true)) : ?>
                                    <a class="rpos-check-go" href="<?php echo rpos_e(rpos_url($rpos_field)); ?>"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_setup_check_open_tab', \Radiance\Lang::line('module_' . $rpos_field)); ?></a>
                                <?php elseif ($rpos_tab !== null) : ?>
                                    <a class="rpos-check-go" href="<?php echo rpos_e(rpos_url('config/tab/' . $rpos_tab) . '#' . $rpos_field); ?>"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_setup_check_open_tab', \Radiance\Lang::line(Sections::TAB_NAMES[$rpos_tab])); ?></a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <?php if ($fixed !== []) : ?>
                <div class="rpos-setup-list">
                    <h3 class="rpos-section-head"><?php echo rpos_t('rpos_setup_fixed_title'); ?></h3>
                    <p class="rpos-section-intro"><?php echo rpos_t('rpos_setup_fixed_intro'); ?></p>
                    <ul class="rpos-setup-people">
                        <?php foreach ($fixed as $rpos_person) : ?>
                            <li><span><?php echo rpos_e($rpos_person['name']); ?></span> <span class="rpos-muted"><?php echo rpos_e($rpos_person['code'] . ' · ₱' . $rpos_person['discount']); ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <?php if (($coverage['categories'] ?? []) !== []) : ?>
                <?php // the categories to review (#99): listed, never changed; the fix is in Items > Categories ?>
                <div class="rpos-setup-list" id="rpos-setup-coverage">
                    <h3 class="rpos-section-head"><?php echo rpos_t('rpos_setup_coverage_title'); ?></h3>
                    <p class="rpos-section-intro"><?php echo rpos_t('rpos_setup_coverage_intro'); ?></p>
                    <ul class="rpos-setup-people">
                        <?php foreach ($coverage['categories'] as $rpos_category) : ?>
                            <li><span><?php echo rpos_e($rpos_category['category']); ?></span> <span class="rpos-muted"><?php echo rpos_e(\Radiance\Lang::line('rpos_setup_coverage_line', number_format($rpos_category['items']), implode(', ', $rpos_category['codes']))); ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                    <p><a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e(rpos_url('items/categories')); ?>"><?php echo rpos_icon('folder'); ?><?php echo rpos_t('rpos_setup_coverage_open'); ?></a></p>
                </div>
            <?php endif; ?>
            <div class="rpos-setup-nav">
                <span></span>
                <a class="tw-btn tw-btn-primary rpos-setup-next" href="<?php echo rpos_e(rpos_url('setup/step/' . $rpos_next)); ?>"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_setup_start_check'); ?></a>
            </div>
        <?php else : ?>
            <?php echo Form::checks('setup', $problems, false, $rpos_fields, false); ?>
            <?php echo Form::errors('setup', $errors); ?>
            <?php $rpos_read_only = !empty($read_only); ?>
            <?php if ($rpos_read_only) : ?>
                <p class="rpos-note rpos-note-info rpos-system-only" role="note"><?php echo rpos_t('common_system_only_note'); ?></p>
            <?php endif; ?>
            <form method="post" action="<?php echo rpos_e(rpos_url('setup/save/' . $step)); ?>" id="setup_<?php echo rpos_e($step); ?>_form" accept-charset="utf-8" data-rpos-config-form<?php echo $step === 'business' ? ' enctype="multipart/form-data"' : ''; ?> novalidate>
                <?php echo rpos_csrf_field(); ?>
                <fieldset class="rpos-sectioned"<?php echo $rpos_read_only ? ' disabled' : ''; ?>>
                    <?php if ($step === 'location') : ?>
                        <?php foreach ($locations as $rpos_id => $rpos_name) : ?>
                            <?php echo Form::text_row('config_stock_location', 'stock_location[' . (int) $rpos_id . ']', (string) $rpos_name, 'tw-col-6', true, ['id' => 'stock_location_' . (int) $rpos_id, 'class' => 'stock_location valid_chars tw-input tw-input-sm'], help: 'rpos_setup_help_stock_location'); ?>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <?php foreach ($rpos_def[2] as $rpos_section) : ?>
                            <?php echo Sections::render($rpos_section, $rpos_data); ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </fieldset>
                <div class="rpos-setup-nav">
                    <?php if ($rpos_prev !== null) : ?>
                        <a class="tw-btn tw-btn-default rpos-setup-back" href="<?php echo rpos_e(rpos_url('setup/step/' . $rpos_prev)); ?>"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_setup_back'); ?></a>
                    <?php else : ?>
                        <span></span>
                    <?php endif; ?>
                    <div class="rpos-setup-forward">
                        <?php if ($rpos_read_only) : /* nothing of it is theirs to save: Next goes on (setup/later) */ ?>
                            <button type="submit" class="tw-btn tw-btn-primary rpos-setup-next" formaction="<?php echo rpos_e(rpos_url('setup/later/' . $step)); ?>" formnovalidate><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_setup_next'); ?></button>
                        <?php else : ?>
                        <?php if (($mode === 'wizard' && $rpos_def[4]) || $mode === 'check') : ?>
                            <button type="submit" class="tw-btn tw-btn-default" formaction="<?php echo rpos_e(rpos_url('setup/later/' . $step)); ?>" formnovalidate><?php echo rpos_icon($mode === 'wizard' ? 'time' : 'skip-forward'); ?><?php echo rpos_t($mode === 'wizard' ? 'rpos_setup_later' : 'rpos_setup_skip_step'); ?></button>
                        <?php endif; ?>
                        <button type="submit" class="tw-btn tw-btn-primary rpos-setup-next"><?php echo rpos_icon($rpos_next === null ? 'ok' : 'arrow-right'); ?><?php echo rpos_t($rpos_next === null ? 'rpos_setup_finish' : 'rpos_setup_next'); ?></button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($mode === 'wizard' && $rpos_def[4] && !$rpos_read_only) : ?>
                    <p class="rpos-help rpos-setup-later-note"><?php echo rpos_t('rpos_setup_later_note'); ?></p>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </section>
</div>
