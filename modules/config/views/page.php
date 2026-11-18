<?php
/*
 * The tab pills and the open tab (manage.php's tw-tabs). A pill loads its tab with HTMX into #config_page and puts
 * config/tab/<tab> in the address bar, so a reload or a bookmark opens the same tab. The tab is live for whoever may save
 * it ($can_edit: core/SettingsTabs, #320: the shop's tabs for anyone with Settings, Tax, Stock and Setup for Radiance
 * support), else read-only under the note.
 */
$v = static fn (string $key, string $default = ''): string => array_key_exists($key, $c) ? (string) $c[$key] : $default;
?>
<ul class="tw-tabs" data-tabs="tabs" role="tablist" aria-label="<?php echo rpos_t('module_config'); ?>">
    <?php foreach (Config::tabs() as $rpos_id => [$rpos_name, $rpos_title]) : /* never a tab of a feature the admin has off (#326) */ ?>
        <li class="<?php echo $rpos_id === $tab ? 'active' : ''; ?>" role="presentation">
            <a href="<?php echo rpos_e(rpos_url('config/tab/' . $rpos_id)); ?>" hx-get="<?php echo rpos_e(rpos_url('config/tab/' . $rpos_id)); ?>" hx-target="#config_page" hx-push-url="true" role="tab" aria-selected="<?php echo $rpos_id === $tab ? 'true' : 'false'; ?>" title="<?php echo rpos_t($rpos_title); ?>"><?php echo rpos_icon(Config::TAB_ICONS[$rpos_id] ?? 'cog'); ?><?php echo rpos_t($rpos_name); ?></a>
        </li>
    <?php endforeach; ?>
</ul>

<div class="tab-content">
    <div class="tab-pane active" id="<?php echo rpos_e($tab); ?>_tab" role="tabpanel">
        <?php if (empty($can_edit)) : /* a tab Radiance support alone saves (core/SettingsTabs::SUPPORT): the rest see it */ ?>
        <p class="rpos-note rpos-note-info rpos-system-only" role="note"><?php echo rpos_t('common_system_only_note'); ?></p>
        <?php $machines_outside = isset($machines); /* Tax: "Use on this device" is the owner's too, outside the read-only fields */ ?>
        <fieldset class="rpos-system-only-fields" disabled>
            <?php require __DIR__ . '/' . $tab . '.php'; ?>
        </fieldset>
        <?php if ($machines_outside) {
            $oob = false;
            require __DIR__ . '/machines.php';
        } ?>
        <?php if ($tab === 'ewallets') { /* an e-wallet's fees are the owner's too (owner, 2026-11-09: "Owner may set it") */
            $oob = false;
            require __DIR__ . '/wallet_fees_list.php';
        } ?>
        <?php else : ?>
        <?php require __DIR__ . '/' . $tab . '.php'; ?>
        <?php endif; ?>
    </div>
</div>
