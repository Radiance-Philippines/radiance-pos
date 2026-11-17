<?php
/*
 * Office > Webhooks (#382) for someone without the Employees permission ($why = grant), or on a shop file not yet migrated (migrate):
 * the Office pages' own refusal (a note box in the page's padding, a leading icon) and the way back to Home.
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-webhooks.css')); ?>">
<div class="rpos-wh-refused" data-rpos-wh-refused>
    <p class="rpos-note" role="alert"><?php echo rpos_icon(($why ?? 'grant') === 'migrate' ? 'warning-sign' : 'lock'); ?><?php echo rpos_t(($why ?? 'grant') === 'migrate' ? 'rpos_hooks_not_ready' : 'rpos_hooks_refused'); ?></p>
    <a class="tw-btn tw-btn-default" href="<?php echo rpos_e(rpos_url('home')); ?>"><?php echo rpos_icon('home'); ?><?php echo rpos_t('rpos_hooks_back_home'); ?></a>
</div>
