<?php
/*
 * Settings > Wika at rehiyon (#90, owner 2026-10-25: "wika at rehiyon is outdated. we only support 3 languages right
 * now."): the Philippine shop's, in sections (modules/config/views/sections, Sections::TABS): the language (only the
 * ones radiance-pos speaks), peso and rounding, date and time (Asia/Manila first, AM/PM), the payments the register
 * offers, then OSPOS's number locale, currency symbol / code, decimals and country codes under Advanced. Every field
 * says what it does. At the top: a clock that is not Philippine time or an amount not in pesos (Checks::locale).
 * Reads $c / $v (the settings), $example (the number format's example), $problems.
 */
use RposConfig\Form;
use RposConfig\Sections;

$rpos_data = ['c' => $c, 'v' => $v, 'example' => $example ?? '', 'problems' => $problems ?? []];

echo Form::open('save_locale', 'locale_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info" class="rpos-sectioned">
            <?php echo Form::head('locale'); ?>
            <?php echo Form::checks('locale', $problems ?? []); ?>

            <?php foreach (Sections::TABS['locale'] as $rpos_section) : ?>
                <?php echo Sections::render($rpos_section, $rpos_data); ?>
            <?php endforeach; ?>

            <?php echo Form::submit('submit_locale'); ?>
        </fieldset>
    </div>
</form>
