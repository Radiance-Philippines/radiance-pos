<?php
/*
 * Sinag's setup list on Home (#158, Home_checklist), the first card of the "For you" band (#179; owner, 2026-10-31:
 * "pasikip na ng pasikip ang dashboard"): closed, it is one small card that says how many things are left; opened
 * (a tap anywhere on it, no script: <details>), it takes the band's whole width and lists each thing with its button.
 * $lines (Home_checklist::lines, never empty here).
 */
$rpos_left = count($lines);
?>
<details class="rpos-home-card rpos-home-checklist" data-rpos-home-checklist>
    <summary class="rpos-home-card-main">
        <?php echo rpos_module_icon('setup', '', 'rpos-home-card-tile'); ?>
        <span class="rpos-home-card-text">
            <strong class="rpos-home-card-title"><?php echo rpos_t('rpos_home_check_title'); ?></strong>
            <span class="rpos-home-card-sub"><b class="rpos-home-checklist-left"><?php echo $rpos_left === 1 ? rpos_t('rpos_home_check_left_one') : rpos_t('rpos_home_check_left', (string) $rpos_left); ?></b></span>
        </span>
        <span class="rpos-home-card-go rpos-home-checklist-toggle">
            <span class="rpos-home-checklist-when-closed"><?php echo rpos_icon('chevron-down'); ?><?php echo rpos_t('rpos_home_check_show'); ?></span>
            <span class="rpos-home-checklist-when-open"><?php echo rpos_icon('chevron-up'); ?><?php echo rpos_t('rpos_home_check_close'); ?></span>
        </span>
    </summary>
    <div class="rpos-home-checklist-body">
        <p class="rpos-home-checklist-head"><?php echo rpos_t('rpos_home_check_lead'); ?></p>
        <ul class="rpos-home-checklist-lines">
            <?php foreach ($lines as $rpos_line) : ?>
            <li>
                <span><?php echo rpos_t($rpos_line['line'], (string) $rpos_line['count']); ?></span>
                <a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e($rpos_line['url']); ?>"><?php echo rpos_icon($rpos_line['icon']); ?><?php echo rpos_t($rpos_line['button']); ?></a>
            </li>
            <?php endforeach; ?>
        </ul>
    </div>
</details>
