<?php
/*
 * Settings > Buwis (#89, owner 2026-10-25: "from generic pos. iupdate at gaweng specific pos. para sa pilipinas. para
 * sa BIR."): the shop's BIR registration in BIR's terms, in sections (modules/config/views/sections, Sections::TABS):
 * the business with BIR, VAT and SC/PWD, the POS machine and its permit, the POS provider, books and returns, then
 * The generic tax engine under Advanced (unchanged in behaviour). Every field says what it is and where to find it.
 * At the top: what is wrong with the setup and what to change (Checks; owner: "make sure that clients will never have
 * a penalty on BIR"), redrawn by every save.
 * Reads $c / $v (the settings), $vat (Store::vat_facts), $problems (Checks::tax), $tax_codes / $tax_categories /
 * $tax_jurisdictions.
 */
use RposConfig\Form;
use RposConfig\Sections;

$rpos_data = ['c' => $c, 'v' => $v, 'vat' => $vat ?? null, 'problems' => $problems ?? [],
    'lists' => ['tax_codes' => $tax_codes ?? [], 'tax_categories' => $tax_categories ?? [], 'jurisdictions' => $tax_jurisdictions ?? []]]
    // the shop's BIR machines (#86), drawn inside the machine section (views/machines.php)
    + (isset($machines) ? ['machines' => $machines, 'device_machine' => $device_machine ?? null, 'can_sign' => $can_sign ?? false, 'machines_ready' => $machines_ready ?? false,
        'system' => $system ?? true, 'machines_outside' => $machines_outside ?? false] : []);

echo Form::open('save_tax', 'tax_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info" class="rpos-sectioned">
            <?php echo Form::head('tax'); ?>
            <?php echo Form::checks('tax', $problems ?? [], false, null, true, !empty($badge)); ?>

            <?php foreach (Sections::TABS['tax'] as $rpos_section) : ?>
                <?php echo Sections::render($rpos_section, $rpos_data); ?>
            <?php endforeach; ?>

            <?php echo Form::submit('submit_tax'); ?>
        </fieldset>
    </div>
</form>
