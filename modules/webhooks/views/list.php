<?php
/*
 * Office > Webhooks (#382): the shop's hooks, a page at a time, and New webhook. A hook is a card: its name, what it does, how
 * it is signed, on or off, its deliveries (failed ones named), and Deliveries, Edit, New secret, Turn off / on, Delete. The
 * address and the secret are never shown here, only once when a hook is made or its secret is changed (secret.php).
 * $hooks, $total, $pager, $key_ok.
 */
use Radiance\Hooks\Hooks as RposHooks;

$rpos_target = 'hx-target="#rpos-webhooks-body" hx-swap="innerHTML" hx-indicator="#rpos-webhooks-loading"';
?>
<div class="rpos-wh-bar">
    <button type="button" class="tw-btn tw-btn-primary" hx-get="<?php echo rpos_e(rpos_url('webhooks/add')); ?>" <?php echo $rpos_target; ?> data-rpos-wh-new>
        <?php echo rpos_icon('plus'); ?><?php echo rpos_t('rpos_hooks_new'); ?>
    </button>
</div>
<?php if (empty($key_ok)) : ?>
<p class="rpos-note" role="alert" data-rpos-wh-nokey><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_t('rpos_hooks_key_missing'); ?></p>
<?php endif; ?>
<p class="rpos-wh-privacy" data-rpos-wh-repeat><?php echo rpos_icon('shield-check'); ?><?php echo rpos_t('rpos_hooks_repeat_note'); ?></p>
<?php if ($total === 0) : ?>
<section class="rpos-wh-empty" data-rpos-wh-none>
    <h2><?php echo rpos_t('rpos_hooks_none_title'); ?></h2>
    <p><?php echo rpos_t('rpos_hooks_none'); ?></p>
    <ul>
        <li><?php echo rpos_t('rpos_hooks_src_orders'); ?></li>
        <li><?php echo rpos_t('rpos_hooks_src_payments'); ?></li>
        <li><?php echo rpos_t('rpos_hooks_src_delivery'); ?></li>
        <li><?php echo rpos_t('rpos_hooks_src_any'); ?></li>
    </ul>
</section>
<?php else : ?>
<ul class="rpos-phones-list rpos-wh-list">
    <?php foreach ($hooks as $rpos_h) : ?>
    <?php $rpos_on = (int) $rpos_h['enabled'] === 1; $rpos_id = (string) $rpos_h['hook_id']; ?>
    <li class="rpos-phones-person rpos-wh-hook<?php echo $rpos_on ? '' : ' is-off'; ?>" data-rpos-hook="<?php echo rpos_e($rpos_id); ?>">
        <div class="rpos-phones-who">
            <b><?php echo rpos_e((string) $rpos_h['name']); ?></b>
            <small><?php echo rpos_t('rpos_hooks_ends', substr($rpos_id, -6)); ?></small>
        </div>
        <div class="rpos-phones-state">
            <span class="rpos-wh-chip <?php echo $rpos_on ? 'is-done' : 'is-off'; ?>"><?php echo rpos_icon($rpos_on ? 'ok' : 'pause'); ?><?php echo rpos_t($rpos_on ? 'rpos_hooks_on' : 'rpos_hooks_off'); ?></span>
            <span class="rpos-wh-chip"><?php echo rpos_t('rpos_hooks_action_' . $rpos_h['action']); ?></span>
            <span class="rpos-wh-chip"><?php echo rpos_t('rpos_hooks_auth_' . $rpos_h['auth_mode']); ?></span>
            <?php if ((int) $rpos_h['failed'] > 0) : ?>
            <span class="rpos-wh-chip is-failed"><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_t('rpos_hooks_failed_count', (string) (int) $rpos_h['failed']); ?></span>
            <?php endif; ?>
            <small>
                <?php echo rpos_t('rpos_hooks_deliveries_count', (string) (int) $rpos_h['deliveries']); ?>
                · <?php echo $rpos_h['last_delivery_at'] !== null ? rpos_t('rpos_hooks_last', RposHooks::when($rpos_h['last_delivery_at'])) : rpos_t('rpos_hooks_never'); ?>
            </small>
        </div>
        <div class="rpos-phones-actions">
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-get="<?php echo rpos_e(rpos_url('webhooks/deliveries/' . $rpos_id)); ?>" <?php echo $rpos_target; ?>>
                <?php echo rpos_icon('history'); ?><?php echo rpos_t('rpos_hooks_deliveries_btn'); ?>
            </button>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-get="<?php echo rpos_e(rpos_url('webhooks/edit/' . $rpos_id)); ?>" <?php echo $rpos_target; ?>>
                <?php echo rpos_icon('pencil'); ?><?php echo rpos_t('rpos_hooks_edit'); ?>
            </button>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('webhooks/rotate/' . $rpos_id)); ?>" <?php echo $rpos_target; ?> hx-confirm="<?php echo rpos_e(\Radiance\Lang::line('rpos_hooks_rotate_confirm', (string) $rpos_h['name'])); ?>">
                <?php echo rpos_icon('key-round'); ?><?php echo rpos_t('rpos_hooks_rotate'); ?>
            </button>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('webhooks/toggle/' . $rpos_id)); ?>" <?php echo $rpos_target; ?>>
                <?php echo rpos_icon($rpos_on ? 'pause' : 'play'); ?><?php echo rpos_t($rpos_on ? 'rpos_hooks_turn_off' : 'rpos_hooks_turn_on'); ?>
            </button>
            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('webhooks/remove/' . $rpos_id)); ?>" <?php echo $rpos_target; ?> hx-confirm="<?php echo rpos_e(\Radiance\Lang::line('rpos_hooks_remove_confirm', (string) $rpos_h['name'])); ?>">
                <?php echo rpos_icon('trash'); ?><?php echo rpos_t('rpos_hooks_remove'); ?>
            </button>
        </div>
    </li>
    <?php endforeach; ?>
</ul>
<div class="rpos-wh-pager bootstrap-table bootstrap3"><?php echo $pager; ?></div>
<?php endif; ?>
