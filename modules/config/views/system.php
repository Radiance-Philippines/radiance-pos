<?php
/*
 * Settings > Setup at settings: its own pills for Email, Mensahe (SMS) and
 * Mga integration (Mailchimp). System Info, Order and License are not part of radiance-pos yet.
 */
?>
<br>
<div class="tw-container-fluid">
    <ul class="tw-tabs" id="myTabs" role="tablist" aria-label="<?php echo rpos_t('config_system_conf'); ?>">
        <?php foreach (Config::SYSTEM_TABS as $rpos_id => [$rpos_name, $rpos_title]) : ?>
            <li class="<?php echo $rpos_id === $sub ? 'active' : ''; ?>" role="presentation">
                <a href="<?php echo rpos_e(rpos_url('config/tab/' . $rpos_id)); ?>" hx-get="<?php echo rpos_e(rpos_url('config/tab/' . $rpos_id)); ?>" hx-target="#config_page" hx-push-url="true" role="tab" aria-selected="<?php echo $rpos_id === $sub ? 'true' : 'false'; ?>" title="<?php echo rpos_t($rpos_title); ?>"><?php echo rpos_icon(Config::TAB_ICONS[$rpos_id] ?? 'cog'); ?><?php echo rpos_t($rpos_name); ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
    <div class="tab-content">
        <div class="tab-pane active" id="<?php echo rpos_e($sub); ?>_tabs" role="tabpanel">
            <?php require __DIR__ . '/' . $sub . '.php'; ?>
        </div>
    </div>
</div>
