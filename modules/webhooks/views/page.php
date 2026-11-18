<?php
/*
 * Office > Webhooks (#382, modules/webhooks): the page around the panels (the hooks, the form, a delivery...), which are
 * swapped into #rpos-webhooks-body. The whole width (owner: Office's admin pages use it). rpos-webhooks.css, rpos-webhooks.js.
 * The words for the states a panel's request can end in (offline, expired, no permission, an error) are the page's own, said by the
 * script when a request does not come back. $inner: the first panel.
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-phones.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-webhooks.css')); ?>">
<div class="rpos-phones rpos-webhooks" data-rpos-phones data-rpos-webhooks
    data-offline="<?php echo rpos_t('rpos_hooks_state_offline'); ?>" data-expired="<?php echo rpos_t('rpos_hooks_state_expired'); ?>"
    data-denied="<?php echo rpos_t('rpos_hooks_state_denied'); ?>" data-error="<?php echo rpos_t('rpos_hooks_state_error'); ?>"
    data-retry="<?php echo rpos_t('rpos_hooks_retry'); ?>" data-reload="<?php echo rpos_t('rpos_hooks_reload'); ?>">
    <header class="rpos-phones-head">
        <?php echo rpos_module_icon('webhooks', ''); ?>
        <div>
            <h1><?php echo rpos_t('rpos_hooks_title'); ?></h1>
            <p><?php echo rpos_t('rpos_hooks_lead'); ?></p>
        </div>
    </header>
    <nav class="rpos-wh-crumbs" aria-label="<?php echo rpos_t('rpos_hooks_crumbs'); ?>">
        <a href="<?php echo rpos_e(rpos_url('office')); ?>"><?php echo rpos_t('module_office'); ?></a>
        <span aria-hidden="true">›</span>
        <span><?php echo rpos_t('rpos_hooks_integrations'); ?></span>
        <span aria-hidden="true">›</span>
        <span aria-current="page"><?php echo rpos_t('rpos_hooks_title'); ?></span>
    </nav>
    <div id="rpos-webhooks-status" role="status" aria-live="polite"></div>
    <div id="rpos-webhooks-loading" class="rpos-skeleton-inline htmx-indicator" aria-hidden="true"></div>
    <div id="rpos-webhooks-body"><?php echo $inner; ?></div>
</div>
<script src="<?php echo rpos_e(rpos_asset('js/rpos-webhooks.js')); ?>" defer></script>
