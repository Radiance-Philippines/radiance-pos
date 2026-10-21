<?php
/*
 * The tab pills and the open tab (manage.php's tw-tabs). A pill loads its tab with HTMX into #config_page and puts
 * config/tab/<tab> in the address bar, so a reload or a bookmark opens the same tab.
 */
$v = static fn (string $key, string $default = ''): string => array_key_exists($key, $c) ? (string) $c[$key] : $default;
?>
<ul class="tw-tabs" data-tabs="tabs" role="tablist" aria-label="<?php echo rpos_t('module_config'); ?>">
    <?php foreach (Config::TABS as $rpos_id => [$rpos_name, $rpos_title]) : ?>
        <li class="<?php echo $rpos_id === $tab ? 'active' : ''; ?>" role="presentation">
            <a href="<?php echo rpos_e(rpos_url('config/tab/' . $rpos_id)); ?>" hx-get="<?php echo rpos_e(rpos_url('config/tab/' . $rpos_id)); ?>" hx-target="#config_page" hx-push-url="true" role="tab" aria-selected="<?php echo $rpos_id === $tab ? 'true' : 'false'; ?>" title="<?php echo rpos_t($rpos_title); ?>"><?php echo rpos_t($rpos_name); ?></a>
        </li>
    <?php endforeach; ?>
</ul>

<div class="tab-content">
    <div class="tab-pane active" id="<?php echo rpos_e($tab); ?>_tab" role="tabpanel">
        <?php require __DIR__ . '/' . $tab . '.php'; ?>
    </div>
</div>
