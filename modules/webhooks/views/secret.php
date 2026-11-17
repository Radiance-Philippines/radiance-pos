<?php
/*
 * Office > Webhooks (#382): a hook's address and secret, shown ONCE (a new hook, a new secret, a new auth mode): each with a Copy
 * button, and a curl example that signs a call the way a provider must. The secret is kept sealed with the shop's key; this is
 * the only time it is in the page. $hook, $secret, $why (made | rotated | mode).
 */
use Radiance\Hooks\Hooks as RposHooks;

$rpos_url = RposHooks::url((string) $hook['hook_id']);
$rpos_bearer = (string) $hook['auth_mode'] === 'bearer';
$rpos_body = '{"order":{"id":"A-1001"}}';
$rpos_curl = $rpos_bearer
    ? "curl -X POST '" . $rpos_url . "' \\\n  -H 'Content-Type: application/json' \\\n  -H 'Authorization: Bearer " . $secret . "' \\\n  -H \"X-Radiance-Nonce: \$(uuidgen)\" \\\n  -d '" . $rpos_body . "'"
    : "SECRET='" . $secret . "'\nBODY='" . $rpos_body . "'\nTS=\$(date +%s)\nSIG=\$(printf '%s.%s' \"\$TS\" \"\$BODY\" | openssl dgst -sha256 -hmac \"\$SECRET\" -hex | sed 's/^.* //')\n"
        . "curl -X POST '" . $rpos_url . "' \\\n  -H 'Content-Type: application/json' \\\n  -H \"X-Radiance-Timestamp: \$TS\" \\\n  -H \"X-Radiance-Nonce: \$(uuidgen)\" \\\n  -H \"X-Radiance-Signature: sha256=\$SIG\" \\\n  -d \"\$BODY\"";
?>
<section class="rpos-wh-secret" data-rpos-wh-secret>
    <h2><?php echo rpos_t('rpos_hooks_secret_title_' . $why, (string) $hook['name']); ?></h2>
    <p class="rpos-wh-lead"><?php echo rpos_t('rpos_hooks_secret_lead'); ?></p>
    <p class="rpos-note" role="alert"><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_t('rpos_hooks_secret_once'); ?></p>
    <div class="rpos-wh-copyrow">
        <label id="rpos-wh-url-label" for="rpos-wh-url"><?php echo rpos_t('rpos_hooks_address'); ?></label>
        <code id="rpos-wh-url" class="rpos-wh-value" tabindex="0" data-rpos-wh-value="url"><?php echo rpos_e($rpos_url); ?></code>
        <button type="button" class="tw-btn tw-btn-default" data-rpos-wh-copy="rpos-wh-url" data-rpos-wh-copied="<?php echo rpos_t('rpos_hooks_copied'); ?>"><?php echo rpos_icon('copy'); ?><?php echo rpos_t('rpos_hooks_copy'); ?></button>
    </div>
    <div class="rpos-wh-copyrow">
        <label for="rpos-wh-secret"><?php echo rpos_t($rpos_bearer ? 'rpos_hooks_token' : 'rpos_hooks_secret'); ?></label>
        <code id="rpos-wh-secret" class="rpos-wh-value" tabindex="0" data-rpos-wh-value="secret"><?php echo rpos_e($secret); ?></code>
        <button type="button" class="tw-btn tw-btn-default" data-rpos-wh-copy="rpos-wh-secret" data-rpos-wh-copied="<?php echo rpos_t('rpos_hooks_copied'); ?>"><?php echo rpos_icon('copy'); ?><?php echo rpos_t('rpos_hooks_copy'); ?></button>
    </div>
    <details class="rpos-wh-dev">
        <summary><?php echo rpos_icon('chevron-right'); ?><?php echo rpos_t('rpos_hooks_dev'); ?></summary>
    <h3><?php echo rpos_t('rpos_hooks_try'); ?></h3>
    <p><?php echo rpos_t($rpos_bearer ? 'rpos_hooks_try_bearer' : 'rpos_hooks_try_hmac'); ?></p>
    <pre class="rpos-wh-code" id="rpos-wh-curl" tabindex="0"><?php echo rpos_e($rpos_curl); ?></pre>
    </details>
    <div class="rpos-wh-nav">
        <button type="button" class="tw-btn tw-btn-default" data-rpos-wh-copy="rpos-wh-curl" data-rpos-wh-copied="<?php echo rpos_t('rpos_hooks_copied'); ?>"><?php echo rpos_icon('copy'); ?><?php echo rpos_t('rpos_hooks_copy_example'); ?></button>
        <span class="rpos-wh-nav-gap"></span>
        <button type="button" class="tw-btn tw-btn-primary" hx-get="<?php echo rpos_e(rpos_url('webhooks')); ?>" hx-target="#rpos-webhooks-body" hx-swap="innerHTML" hx-indicator="#rpos-webhooks-loading" data-rpos-wh-done>
            <?php echo rpos_icon('check-check'); ?><?php echo rpos_t('rpos_hooks_done'); ?>
        </button>
    </div>
</section>
