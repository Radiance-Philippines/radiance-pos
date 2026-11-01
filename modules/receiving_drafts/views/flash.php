<?php /* the message the last action left ($flash: [type, words]), for every page of the drafts */ ?>
<?php if (!empty($flash)) : ?>
    <div class="tw-alert tw-alert-<?php echo rpos_e((string) $flash[0]); ?> rpos-drafts-flash" role="<?php echo $flash[0] === 'danger' ? 'alert' : 'status'; ?>"><?php echo rpos_e((string) $flash[1]); ?></div>
<?php endif; ?>
