<?php
/*
 * Office > Webhooks (#382): one delivery: when, from where, what became of it and why, the headers kept (never Authorization, the
 * signature cut short), the body as pretty JSON with every secret-looking value masked, and Replay (the action run again on this
 * body, after a question: a held sale or a notice made twice is made twice). $hook, $delivery, $back.
 */
use Radiance\Hooks\Actions;
use Radiance\Hooks\Hooks as RposHooks;
use Radiance\Hooks\Path;

$rpos_target = 'hx-target="#rpos-webhooks-body" hx-swap="innerHTML" hx-indicator="#rpos-webhooks-loading"';
$rpos_headers = json_decode((string) $delivery['headers'], true);
$rpos_headers = is_array($rpos_headers) ? $rpos_headers : [];
[$rpos_pretty, $rpos_parsed] = Path::pretty((string) $delivery['body'], (string) ($rpos_headers['content-type'] ?? ''));
$rpos_back = rpos_url('webhooks/deliveries/' . $hook['hook_id'] . ((string) $back !== '' ? '?' . $back : ''));
$rpos_ref = (string) $delivery['action_ref'];
?>
<div class="rpos-wh-bar">
    <button type="button" class="tw-btn tw-btn-default" hx-get="<?php echo rpos_e($rpos_back); ?>" <?php echo $rpos_target; ?> data-rpos-wh-back-list>
        <?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_hooks_back_deliveries'); ?>
    </button>
    <h2><?php echo rpos_t('rpos_hooks_delivery_n', (string) (int) $delivery['delivery_id']); ?> <small><?php echo rpos_e((string) $hook['name']); ?></small></h2>
</div>
<dl class="rpos-wh-facts">
    <div><dt><?php echo rpos_t('rpos_hooks_col_when'); ?></dt><dd><?php echo rpos_e(RposHooks::when((string) $delivery['received_at'])); ?></dd></div>
    <div><dt><?php echo rpos_t('rpos_hooks_from'); ?></dt><dd><?php echo rpos_e((string) $delivery['ip'] !== '' ? (string) $delivery['ip'] : '—'); ?></dd></div>
    <div><dt><?php echo rpos_t('rpos_hooks_col_status'); ?></dt><dd><span class="rpos-wh-chip is-<?php echo rpos_e((string) $delivery['status']); ?>" data-rpos-wh-status><?php echo rpos_t('rpos_hooks_status_' . $delivery['status']); ?></span></dd></div>
    <div><dt><?php echo rpos_t('rpos_hooks_signature'); ?></dt><dd><?php echo rpos_t((int) $delivery['signature_ok'] === 1 ? 'rpos_hooks_sig_ok' : 'rpos_hooks_sig_bad'); ?></dd></div>
    <div><dt><?php echo rpos_t('rpos_hooks_col_size'); ?></dt><dd><?php echo rpos_e(number_format(strlen((string) $delivery['body']))); ?> B</dd></div>
    <?php if ($rpos_ref !== '') : ?>
    <div><dt><?php echo rpos_t('rpos_hooks_resulted'); ?></dt><dd><?php
        [$rpos_kind, $rpos_n] = array_pad(explode(':', $rpos_ref, 2), 2, '');
        echo rpos_t('rpos_hooks_ref_' . ($rpos_kind === 'sale' || $rpos_kind === 'notice' ? $rpos_kind : 'other'), $rpos_n !== '' ? $rpos_n : $rpos_ref);
    ?></dd></div>
    <?php endif; ?>
    <?php if ($delivery['replayed_at'] !== null) : ?>
    <div><dt><?php echo rpos_t('rpos_hooks_replayed_chip'); ?></dt><dd><?php echo rpos_e(RposHooks::when((string) $delivery['replayed_at'])); ?></dd></div>
    <?php endif; ?>
</dl>
<section class="rpos-wh-result is-<?php echo rpos_e((string) $delivery['status']); ?>" data-rpos-wh-result>
    <h3><?php echo rpos_t('rpos_hooks_col_result'); ?></h3>
    <p><?php echo rpos_e((string) $delivery['result'] !== '' ? Actions::words((string) $delivery['result']) : '—'); ?></p>
</section>
<?php if ((string) $delivery['body'] !== '' && (int) $delivery['signature_ok'] === 1) : ?>
<div class="rpos-wh-bar">
    <button type="button" class="tw-btn tw-btn-default" hx-post="<?php echo rpos_e(rpos_url('webhooks/replay/' . (int) $delivery['delivery_id'] . ((string) $back !== '' ? '?back=' . rawurlencode($back) : ''))); ?>" <?php echo $rpos_target; ?> hx-confirm="<?php echo rpos_t('rpos_hooks_replay_confirm'); ?>" data-rpos-wh-replay>
        <?php echo rpos_icon('rotate-ccw'); ?><?php echo rpos_t('rpos_hooks_replay'); ?>
    </button>
    <small><?php echo rpos_t('rpos_hooks_replay_hint'); ?></small>
</div>
<?php endif; ?>
<details class="rpos-wh-dev">
    <summary><?php echo rpos_icon('chevron-right'); ?><?php echo rpos_t('rpos_hooks_dev'); ?></summary>
<h3><?php echo rpos_t('rpos_hooks_headers'); ?></h3>
<?php if ($rpos_headers === []) : ?>
<p class="rpos-devices-none">—</p>
<?php else : ?>
<table class="rpos-wh-table rpos-wh-headers">
    <tbody>
        <?php foreach ($rpos_headers as $rpos_name => $rpos_value) : ?>
        <tr><th scope="row"><?php echo rpos_e((string) $rpos_name); ?></th><td><code><?php echo rpos_e((string) $rpos_value); ?></code></td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<h3><?php echo rpos_t('rpos_hooks_body'); ?> <small><?php echo rpos_t('rpos_hooks_masked'); ?></small></h3>
<?php if ((string) $delivery['body'] === '') : ?>
<p class="rpos-devices-none"><?php echo rpos_t('rpos_hooks_body_none'); ?></p>
<?php else : ?>
<pre class="rpos-wh-code" tabindex="0" data-rpos-wh-body><?php echo rpos_e($rpos_pretty); ?></pre>
<?php endif; ?>
</details>
