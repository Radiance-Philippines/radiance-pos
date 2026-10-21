<?php /* OSPOS's no_access page (views/no_access.php), in the Radiance layout, for an employee without the "config" grant */ ?>
<div class="tw-col-12">
    <p class="rpos-no-access" role="alert"><?php echo rpos_t('error_no_permission_module') . ' ' . rpos_t('module_config'); ?></p>
</div>
