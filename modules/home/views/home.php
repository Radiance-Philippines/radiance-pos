<?php /* Module tiles (RadOSPOS views/home/home.php): icon + name, the module's description as the tooltip. */ ?>
<div id="home_module_list" class="phone:tw-grid phone:tw-grid-cols-4 phone:tw-gap-x-1 phone:tw-gap-y-3.5 phone:tw-px-0 phone:tw-py-4">
    <?php foreach ($modules as $module) : ?>
        <?php $id = $module['module_id']; ?>
        <div class="home-module tw-m-1 tw-inline-block tw-min-w-[7em] tw-p-3 tw-text-center phone:tw-m-0 phone:tw-min-w-0 phone:tw-p-1.5" title="<?php echo rpos_t('module_' . $id . '_desc'); ?>">
            <a class="tw-block" href="<?php echo rpos_url($id); ?>">
                <img class="phone:tw-h-auto phone:tw-max-w-full" src="<?php echo rpos_module_icon($id); ?>" alt="<?php echo rpos_t('module_' . $id); ?>" width="64" height="64" decoding="async" data-rpos-skeleton />
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url($id); ?>"><?php echo rpos_t('module_' . $id); ?></a>
        </div>
    <?php endforeach; ?>
</div>
