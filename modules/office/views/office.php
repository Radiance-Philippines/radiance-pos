<?php /* Office tiles (RadOSPOS views/home/office.php): icon + name, the module's description as the tooltip. */ ?>
<div id="office_module_list" class="phone:tw-grid phone:tw-grid-cols-4 phone:tw-gap-x-1 phone:tw-gap-y-3.5 phone:tw-px-0 phone:tw-py-4">
    <?php foreach ($modules as $module) : ?>
        <?php $id = $module['module_id']; ?>
        <div class="tw-inline-block tw-min-w-[7em] tw-text-center phone:tw-min-w-0" title="<?php echo rpos_t('module_' . $id . '_desc'); ?>">
            <a class="tw-block" href="<?php echo rpos_url($id); ?>">
                <img class="phone:tw-h-auto phone:tw-max-w-full" src="<?php echo rpos_module_icon($id); ?>" alt="<?php echo rpos_t('module_' . $id); ?>" width="64" height="64" decoding="async" data-rpos-skeleton />
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url($id); ?>"><?php echo rpos_t('module_' . $id); ?></a>
        </div>
    <?php endforeach; ?>
    <?php if (!empty($activity_log)) : /* the activity log (#97): the Settings grant or "super" */ ?>
        <div class="tw-inline-block tw-min-w-[7em] tw-text-center phone:tw-min-w-0" title="<?php echo rpos_t('rpos_activity_lead'); ?>">
            <a class="tw-block" href="<?php echo rpos_url('activity_log'); ?>">
                <img class="phone:tw-h-auto phone:tw-max-w-full" src="<?php echo rpos_module_icon('activity_log'); ?>" alt="<?php echo rpos_t('rpos_activity_title'); ?>" width="64" height="64" decoding="async" data-rpos-skeleton />
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url('activity_log'); ?>"><?php echo rpos_t('rpos_activity_title'); ?></a>
        </div>
    <?php endif; ?>
</div>
