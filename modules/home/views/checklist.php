<?php
/*
 * The owner's setup checklist on Home (#158, Home_checklist): Sinag's short list of what the shop still has to set up,
 * each with its button. $lines (Home_checklist::lines, never empty here).
 */
?>
<aside class="rpos-home-checklist" aria-label="<?php echo rpos_t('rpos_home_check_title'); ?>">
    <p class="rpos-home-checklist-head"><strong><?php echo rpos_t('rpos_home_check_title'); ?></strong> <?php echo rpos_t('rpos_home_check_lead'); ?></p>
    <ul class="rpos-home-checklist-lines">
        <?php foreach ($lines as $rpos_line) : ?>
        <li>
            <span><?php echo rpos_t($rpos_line['line'], (string) $rpos_line['count']); ?></span>
            <a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e($rpos_line['url']); ?>"><?php echo rpos_t($rpos_line['button']); ?></a>
        </li>
        <?php endforeach; ?>
    </ul>
</aside>
