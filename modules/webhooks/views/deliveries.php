<?php
/*
 * Office > Webhooks (#382): what one hook received, newest first, a page at a time, filtered by what became of it (done, failed,
 * ignored, stored). A wrong signature is on the list too, without its body. Open shows the delivery. $hook, $status, $total (of
 * this filter), $all (of the hook), $rows, $pager, $back (the list's own query, for Back from a delivery).
 */
use Radiance\Hooks\Actions;
use Radiance\Hooks\Hooks as RposHooks;

$rpos_target = 'hx-target="#rpos-webhooks-body" hx-swap="innerHTML" hx-indicator="#rpos-webhooks-loading"';
$rpos_base = rpos_url('webhooks/deliveries/' . $hook['hook_id']);
?>
<div class="rpos-wh-bar">
    <button type="button" class="tw-btn tw-btn-default" hx-get="<?php echo rpos_e(rpos_url('webhooks')); ?>" <?php echo $rpos_target; ?> data-rpos-wh-back-list>
        <?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_hooks_back_hooks'); ?>
    </button>
    <h2><?php echo rpos_e((string) $hook['name']); ?> <small><?php echo rpos_t('rpos_hooks_deliveries_title'); ?></small></h2>
</div>
<p class="rpos-wh-privacy"><?php echo rpos_icon('shield'); ?><?php echo rpos_t('rpos_hooks_pd_note'); ?></p>
<?php if ((int) $hook['enabled'] !== 1) : ?>
<p class="rpos-note"><?php echo rpos_icon('pause'); ?><?php echo rpos_t('rpos_hooks_is_off'); ?></p>
<?php endif; ?>
<?php if ($all === 0) : ?>
<section class="rpos-wh-empty" data-rpos-wh-none>
    <h2><?php echo rpos_t('rpos_hooks_deliveries_none_title'); ?></h2>
    <p><?php echo rpos_t('rpos_hooks_deliveries_none'); ?></p>
</section>
<?php else : ?>
<div class="rpos-wh-filters" role="group" aria-label="<?php echo rpos_t('rpos_hooks_filter'); ?>">
    <?php foreach (['' => ['rpos_hooks_status_all', 'list'], 'done' => ['rpos_hooks_status_done', 'ok'], 'failed' => ['rpos_hooks_status_failed', 'warning-sign'], 'ignored' => ['rpos_hooks_status_ignored', 'ban'], 'stored' => ['rpos_hooks_status_stored', 'archive']] as $rpos_s => [$rpos_k, $rpos_i]) : ?>
    <button type="button" class="rpos-wh-filter<?php echo $status === $rpos_s ? ' is-on' : ''; ?>" hx-get="<?php echo rpos_e($rpos_base . ($rpos_s !== '' ? '?status=' . $rpos_s : '')); ?>" <?php echo $rpos_target; ?><?php echo $status === $rpos_s ? ' aria-pressed="true"' : ' aria-pressed="false"'; ?>><?php echo rpos_icon($rpos_i); ?><?php echo rpos_t($rpos_k); ?></button>
    <?php endforeach; ?>
</div>
<?php if ($total === 0) : ?>
<p class="rpos-devices-none" data-rpos-wh-noresults><?php echo rpos_t('rpos_hooks_no_results'); ?></p>
<?php else : ?>
<table class="rpos-wh-table">
    <thead>
        <tr>
            <th scope="col"><?php echo rpos_t('rpos_hooks_col_when'); ?></th>
            <th scope="col"><?php echo rpos_t('rpos_hooks_col_status'); ?></th>
            <th scope="col"><?php echo rpos_t('rpos_hooks_col_result'); ?></th>
            <th scope="col"><?php echo rpos_t('rpos_hooks_col_size'); ?></th>
            <th scope="col"><span class="rpos-sr"><?php echo rpos_t('rpos_hooks_col_open'); ?></span></th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($rows as $rpos_r) : ?>
        <tr data-rpos-delivery="<?php echo (int) $rpos_r['delivery_id']; ?>">
            <td data-label="<?php echo rpos_t('rpos_hooks_col_when'); ?>"><?php echo rpos_e(RposHooks::when((string) $rpos_r['received_at'])); ?><small>#<?php echo (int) $rpos_r['delivery_id']; ?><?php echo $rpos_r['ip'] !== '' ? ' · ' . rpos_e((string) $rpos_r['ip']) : ''; ?></small></td>
            <td data-label="<?php echo rpos_t('rpos_hooks_col_status'); ?>">
                <span class="rpos-wh-chip is-<?php echo rpos_e((string) $rpos_r['status']); ?>"><?php echo rpos_t('rpos_hooks_status_' . $rpos_r['status']); ?></span>
                <?php if ((int) $rpos_r['signature_ok'] !== 1) : ?><span class="rpos-wh-chip is-failed"><?php echo rpos_icon('lock'); ?><?php echo rpos_t('rpos_hooks_sig_bad'); ?></span><?php endif; ?>
                <?php if ($rpos_r['replayed_at'] !== null) : ?><span class="rpos-wh-chip"><?php echo rpos_icon('rotate-ccw'); ?><?php echo rpos_t('rpos_hooks_replayed_chip'); ?></span><?php endif; ?>
            </td>
            <td data-label="<?php echo rpos_t('rpos_hooks_col_result'); ?>"><?php echo rpos_e(Actions::words((string) $rpos_r['result'])); ?></td>
            <td data-label="<?php echo rpos_t('rpos_hooks_col_size'); ?>"><?php echo rpos_e(number_format((int) $rpos_r['size'])); ?> B</td>
            <td class="rpos-wh-open">
                <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-get="<?php echo rpos_e(rpos_url('webhooks/delivery/' . (int) $rpos_r['delivery_id'] . '?back=' . rawurlencode($back))); ?>" <?php echo $rpos_target; ?>>
                    <?php echo rpos_icon('eye-open'); ?><?php echo rpos_t('rpos_hooks_open'); ?>
                </button>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<div class="rpos-wh-pager bootstrap-table bootstrap3"><?php echo $pager; ?></div>
<?php endif; ?>
<?php endif; ?>
