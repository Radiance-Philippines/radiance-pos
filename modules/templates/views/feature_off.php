<?php
/*
 * A page of a feature the admin has off for the shop (#326; owner, 2026-11-12: "sa admin sana na aallow lang ang mga
 * feature per shop"; modules/guard, core/Features): in the shop's layout, its menu without the feature, never a blank
 * page. What's off, that nothing of it was deleted and who brings it back, and the way Home. The clock's off page's
 * look (rpos-phones.css), nothing new drawn. $rpos_feature: the feature's id.
 */
// the feature's own tile where it has one (core/ModuleIcons), else the shop's other tile
$rpos_feature_icon = ['time_clock' => 'clock', 'ewallets' => 'cashups', 'giftcards' => 'giftcards', 'item_kits' => 'item_kits', 'invoices' => 'sales',
    'chat' => 'messages', 'notices' => 'notices', 'expenses' => 'expenses', 'supplier_orders' => 'receivings', 'refer' => 'refer'][$rpos_feature] ?? '';
\Radiance\Lang::load('rpos_features');
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-phones.css')); ?>">
<div class="rpos-phones rpos-clock-off" data-rpos-feature-off="<?php echo rpos_e($rpos_feature); ?>">
    <header class="rpos-phones-head">
        <?php echo rpos_module_icon($rpos_feature_icon, ''); ?>
        <div>
            <h1><?php echo rpos_e(\Radiance\Features::name($rpos_feature)); ?></h1>
            <p><?php echo rpos_t('rpos_features_off_lead'); ?></p>
        </div>
    </header>
    <div class="rpos-clock-off-card" role="status">
        <p class="rpos-clock-off-what"><?php echo rpos_icon('eye-off'); ?><span><?php echo rpos_t('rpos_features_off_kept'); ?></span></p>
        <p class="rpos-clock-off-how"><?php echo rpos_icon('lock'); ?><span><?php echo rpos_t('rpos_features_off_ask'); ?></span></p>
        <p class="rpos-clock-off-actions">
            <a class="tw-btn tw-btn-primary tw-btn-sm" href="<?php echo rpos_e(rpos_url('home')); ?>"><?php echo rpos_icon('home'); ?><?php echo rpos_t('rpos_features_off_home'); ?></a>
        </p>
    </div>
</div>
