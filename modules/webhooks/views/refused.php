<?php /* Office > Webhooks (#382) for someone without the Employees permission ($why = grant), or on a shop file not yet migrated (migrate) */ ?>
<div class="tw-mx-auto tw-max-w-xl tw-p-6">
    <p class="rpos-note" role="alert"><?php echo rpos_t(($why ?? 'grant') === 'migrate' ? 'rpos_hooks_not_ready' : 'rpos_hooks_refused'); ?></p>
</div>
