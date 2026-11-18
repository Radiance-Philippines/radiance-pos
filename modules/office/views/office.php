<?php /* Office tiles: icon + name, the module's description as the tooltip; the icon is the module's squircle tile (#115, core/ModuleIcons). */ ?>
<div id="office_module_list" class="phone:tw-grid phone:tw-grid-cols-4 phone:tw-gap-x-1 phone:tw-gap-y-3.5 phone:tw-px-0 phone:tw-py-4">
    <?php foreach ($modules as $module) : ?>
        <?php $id = $module['module_id']; ?>
        <div class="tw-inline-block tw-min-w-[7em] tw-text-center phone:tw-min-w-0" title="<?php echo rpos_t('module_' . $id . '_desc'); ?>">
            <a class="tw-block" href="<?php echo rpos_url($id); ?>">
                <?php echo rpos_module_icon($id, \Radiance\Lang::line('module_' . $id)); ?>
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url($id); ?>"><?php echo rpos_t('module_' . $id); ?></a>
        </div>
    <?php endforeach; ?>
    <?php if (!empty($activity_log)) : /* the activity log (#97): the Settings grant or "super" */ ?>
        <div class="tw-inline-block tw-min-w-[7em] tw-text-center phone:tw-min-w-0" title="<?php echo rpos_t('rpos_activity_lead'); ?>">
            <a class="tw-block" href="<?php echo rpos_url('activity_log'); ?>">
                <?php echo rpos_module_icon('activity_log', \Radiance\Lang::line('rpos_activity_title')); ?>
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url('activity_log'); ?>"><?php echo rpos_t('rpos_activity_title'); ?></a>
        </div>
    <?php endif; ?>
    <?php if (!empty($training)) : /* the free training (#104): the same people */ ?>
        <div class="tw-inline-block tw-min-w-[7em] tw-text-center phone:tw-min-w-0" title="<?php echo rpos_t('rpos_training_card_text'); ?>">
            <a class="tw-block" href="<?php echo rpos_url('training'); ?>">
                <?php echo rpos_module_icon('training', \Radiance\Lang::line('rpos_training_title')); ?>
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url('training'); ?>"><?php echo rpos_t('rpos_training_title'); ?></a>
        </div>
    <?php endif; ?>
    <?php if (!empty($timesheet)) : /* the time clock (#173): who has the Employees grant */ ?>
        <div class="tw-inline-block tw-min-w-[7em] tw-text-center phone:tw-min-w-0" title="<?php echo rpos_t('rpos_timesheet_lead'); ?>">
            <a class="tw-block" href="<?php echo rpos_url('timesheet'); ?>">
                <?php echo rpos_module_icon('clock', \Radiance\Lang::line('rpos_timesheet_title')); ?>
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url('timesheet'); ?>"><?php echo rpos_t('rpos_timesheet_title'); ?></a>
        </div>
    <?php endif; ?>
    <?php if (!empty($phones)) : /* the shop's phones (#172): who has the Employees grant */ ?>
        <div class="tw-inline-block tw-min-w-[7em] tw-text-center phone:tw-min-w-0" title="<?php echo rpos_t('rpos_phones_lead'); ?>">
            <a class="tw-block" href="<?php echo rpos_url('phones'); ?>">
                <?php echo rpos_module_icon('phones', \Radiance\Lang::line('rpos_phones_title')); ?>
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url('phones'); ?>"><?php echo rpos_t('rpos_phones_title'); ?></a>
        </div>
    <?php endif; ?>
    <?php if (!empty($devices)) : /* the PCs paired with the shop (radiance-pos-apps#6): who has the Employees grant */ ?>
        <div class="tw-inline-block tw-min-w-[7em] tw-text-center phone:tw-min-w-0" title="<?php echo rpos_t('rpos_devices_lead'); ?>">
            <a class="tw-block" href="<?php echo rpos_url('devices'); ?>">
                <?php echo rpos_module_icon('devices', \Radiance\Lang::line('rpos_devices_title')); ?>
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url('devices'); ?>"><?php echo rpos_t('rpos_devices_title'); ?></a>
        </div>
    <?php endif; ?>
    <?php if (!empty($webhooks)) : /* the shop's incoming webhooks (#382): who has the Employees grant */ ?>
        <div class="tw-inline-block tw-min-w-[7em] tw-text-center phone:tw-min-w-0" title="<?php echo rpos_t('rpos_hooks_lead'); ?>">
            <a class="tw-block" href="<?php echo rpos_url('webhooks'); ?>">
                <?php echo rpos_module_icon('webhooks', \Radiance\Lang::line('rpos_hooks_title')); ?>
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url('webhooks'); ?>"><?php echo rpos_t('rpos_hooks_title'); ?></a>
        </div>
    <?php endif; ?>
</div>
