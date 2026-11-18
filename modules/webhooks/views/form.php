<?php
/*
 * Office > Webhooks (#382): the hook's form, three steps with Back / Next (the script shows one at a time; without it all three
 * show): 1 the hook (its name, how it is signed), 2 what it does (ONE action), 3 where each field of the payload goes (dotted
 * paths), with a test against a pasted sample or the hook's last delivery. Nothing here becomes a sale by itself.
 * $hook (null: a new one), $values (name, auth_mode, action, map_<field>), $errors, $employees (person id => name), $sample, $has_last, $key_ok.
 */
use Radiance\Hooks\Actions;

$rpos_new = $hook === null;
$rpos_url = $rpos_new ? rpos_url('webhooks/create') : rpos_url('webhooks/save/' . $hook['hook_id']);
// the first step with an error opens first
$rpos_step = 3;
foreach (array_keys($errors) as $rpos_field) {
    $rpos_step = min($rpos_step, $rpos_field === 'name' || $rpos_field === 'auth_mode' || $rpos_field === '_' ? 1 : ($rpos_field === 'action' ? 2 : 3));
}
if ($errors === []) {
    $rpos_step = 1;
}
$rpos_err = static function (string $field) use ($errors): string {
    if (!isset($errors[$field])) {
        return '';
    }

    return '<p class="rpos-wh-error" id="rpos-wh-err-' . rpos_e($field) . '" role="alert">' . rpos_icon('circle-alert') . rpos_e(\Radiance\Lang::line($errors[$field][0], ...$errors[$field][1])) . '</p>';
};
$rpos_hints = [
    Actions::ORDER => 'rpos_hooks_do_order', Actions::NOTICE => 'rpos_hooks_do_notice', Actions::PAYMENT_REF => 'rpos_hooks_do_payment_ref',
];
$rpos_examples = [
    'items' => 'order.lines', 'item' => 'sku', 'qty' => 'qty', 'reference' => 'order.id', 'customer' => 'customer.name', 'note' => 'note',
    'title' => 'Order {order.id}', 'message' => '{customer.name}: {total}',
];
$rpos_examples_for = [Actions::PAYMENT_REF => ['sale' => 'order.pos', 'reference' => 'payment.id', 'amount' => 'payment.amount', 'provider' => 'payment.method', 'note' => 'payment.note']];
?>
<form class="rpos-wh-form" id="rpos-wh-form" hx-post="<?php echo rpos_e($rpos_url); ?>" hx-target="#rpos-webhooks-body" hx-swap="innerHTML" hx-indicator="#rpos-webhooks-loading" data-rpos-wh-form data-step="<?php echo $rpos_step; ?>"
    novalidate>
    <h2><?php echo rpos_t($rpos_new ? 'rpos_hooks_new' : 'rpos_hooks_edit_title'); ?></h2>
    <ol class="rpos-wh-steps" aria-label="<?php echo rpos_t('rpos_hooks_steps'); ?>">
        <?php foreach ([1 => 'rpos_hooks_step_1', 2 => 'rpos_hooks_step_2', 3 => 'rpos_hooks_step_3', 4 => 'rpos_hooks_step_4'] as $rpos_n => $rpos_key) : ?>
        <li data-rpos-wh-dot="<?php echo $rpos_n; ?>"><span class="rpos-wh-dot"><?php echo $rpos_n; ?></span><?php echo rpos_t($rpos_key); ?></li>
        <?php endforeach; ?>
    </ol>
    <?php if (isset($errors['_'])) : ?>
    <p class="rpos-note" role="alert"><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_e(\Radiance\Lang::line($errors['_'][0], ...$errors['_'][1])); ?></p>
    <?php endif; ?>
    <?php if (!$rpos_new) : ?><input type="hidden" name="hook" value="<?php echo rpos_e((string) $hook['hook_id']); ?>"><?php endif; ?>

    <fieldset class="rpos-wh-step" data-rpos-wh-step="1">
        <legend><?php echo rpos_t('rpos_hooks_step_1'); ?></legend>
        <label class="rpos-wh-field">
            <span><?php echo rpos_t('rpos_hooks_f_name'); ?></span>
            <input type="text" name="name" value="<?php echo rpos_e((string) $values['name']); ?>" maxlength="80" autocomplete="off" class="form-control" required aria-describedby="rpos-wh-err-name">
            <small><?php echo rpos_t('rpos_hooks_h_name'); ?></small>
            <?php echo $rpos_err('name'); ?>
        </label>
        <div class="rpos-wh-field" role="radiogroup" aria-labelledby="rpos-wh-auth-label">
            <span id="rpos-wh-auth-label"><?php echo rpos_t('rpos_hooks_f_auth'); ?></span>
            <?php foreach (['hmac', 'bearer'] as $rpos_mode) : ?>
            <label class="rpos-wh-choice">
                <input type="radio" name="auth_mode" value="<?php echo $rpos_mode; ?>"<?php echo $values['auth_mode'] === $rpos_mode ? ' checked' : ''; ?>>
                <span><b><?php echo rpos_t('rpos_hooks_auth_' . $rpos_mode); ?></b><small><?php echo rpos_t('rpos_hooks_auth_' . $rpos_mode . '_hint'); ?></small></span>
            </label>
            <?php endforeach; ?>
            <?php echo $rpos_err('auth_mode'); ?>
            <?php if (!$rpos_new) : ?><small><?php echo rpos_t('rpos_hooks_auth_change'); ?></small><?php endif; ?>
        </div>
    </fieldset>

    <fieldset class="rpos-wh-step" data-rpos-wh-step="2" hidden>
        <legend><?php echo rpos_t('rpos_hooks_step_2'); ?></legend>
        <p class="rpos-wh-lead"><?php echo rpos_t('rpos_hooks_pick_one'); ?></p>
        <div class="rpos-wh-field" role="radiogroup" aria-label="<?php echo rpos_t('rpos_hooks_step_2'); ?>">
            <?php foreach (Actions::ALL as $rpos_action) : ?>
            <label class="rpos-wh-choice">
                <input type="radio" name="action" value="<?php echo $rpos_action; ?>"<?php echo $values['action'] === $rpos_action ? ' checked' : ''; ?> data-rpos-wh-action>
                <span><b><?php echo rpos_t('rpos_hooks_action_' . $rpos_action); ?></b><small><?php echo rpos_t($rpos_hints[$rpos_action]); ?></small></span>
            </label>
            <?php endforeach; ?>
            <?php echo $rpos_err('action'); ?>
        </div>
        <p class="rpos-wh-promise"><?php echo rpos_icon('shield-check'); ?><?php echo rpos_t('rpos_hooks_no_sale'); ?></p>
    </fieldset>

    <fieldset class="rpos-wh-step" data-rpos-wh-step="3" hidden>
        <legend><?php echo rpos_t('rpos_hooks_step_3'); ?></legend>
        <p class="rpos-wh-lead"><?php echo rpos_t('rpos_hooks_map_lead'); ?></p>
        <details class="rpos-wh-dev">
            <summary><?php echo rpos_icon('chevron-right'); ?><?php echo rpos_t('rpos_hooks_dev'); ?></summary>
            <p><?php echo rpos_t('rpos_hooks_map_dev'); ?></p>
        </details>
        <?php foreach (Actions::FIELDS as $rpos_action => $rpos_fields) : ?>
        <div class="rpos-wh-group" data-rpos-wh-group="<?php echo $rpos_action; ?>"<?php echo $values['action'] === $rpos_action ? '' : ' hidden'; ?>>
            <?php foreach ($rpos_fields as $rpos_field => [$rpos_required, $rpos_is_path]) : ?>
            <?php $rpos_key = 'map_' . $rpos_field; ?>
            <label class="rpos-wh-field">
                <span><?php echo rpos_t('rpos_hooks_f_' . $rpos_action . '_' . $rpos_field); ?><?php if (!$rpos_required) : ?> <em><?php echo rpos_t('rpos_hooks_optional'); ?></em><?php endif; ?></span>
                <?php if ($rpos_field === 'assign_to') : ?>
                <select name="<?php echo $rpos_key; ?>" class="form-control" data-rpos-wh-map="<?php echo $rpos_action; ?>">
                    <option value=""><?php echo rpos_t('rpos_hooks_assign_me'); ?></option>
                    <?php foreach ($employees as $rpos_pid => $rpos_name) : ?>
                    <option value="<?php echo (int) $rpos_pid; ?>"<?php echo (string) $values[$rpos_key] === (string) $rpos_pid ? ' selected' : ''; ?>><?php echo rpos_e($rpos_name); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php else : ?>
                <input type="text" name="<?php echo $rpos_key; ?>" value="<?php echo rpos_e((string) ($values[$rpos_key] ?? '')); ?>" maxlength="200" autocomplete="off" spellcheck="false" class="form-control rpos-wh-path"
                    placeholder="<?php echo rpos_e($rpos_examples_for[$rpos_action][$rpos_field] ?? $rpos_examples[$rpos_field] ?? ''); ?>" data-rpos-wh-map="<?php echo $rpos_action; ?>" aria-describedby="rpos-wh-err-<?php echo $rpos_key; ?>">
                <?php endif; ?>
                <small><?php echo rpos_t('rpos_hooks_h_' . $rpos_action . '_' . $rpos_field); ?></small>
                <?php echo $rpos_err($rpos_key); ?>
            </label>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </fieldset>

    <fieldset class="rpos-wh-step" data-rpos-wh-step="4" hidden>
        <legend><?php echo rpos_t('rpos_hooks_step_4'); ?></legend>
        <section class="rpos-wh-test" aria-labelledby="rpos-wh-test-title">
            <h3 id="rpos-wh-test-title"><?php echo rpos_t('rpos_hooks_test_title'); ?></h3>
            <p><?php echo rpos_t($has_last ? 'rpos_hooks_test_lead_last' : 'rpos_hooks_test_lead'); ?></p>
            <label class="rpos-wh-field">
                <span><?php echo rpos_t('rpos_hooks_f_sample'); ?></span>
                <textarea name="sample" rows="7" class="form-control rpos-wh-path" spellcheck="false" placeholder='{"order": {"id": "A-1001", "lines": [{"sku": "4800016644115", "qty": 2}]}}'><?php echo rpos_e($sample); ?></textarea>
            </label>
            <button type="button" class="tw-btn tw-btn-default" hx-post="<?php echo rpos_e(rpos_url('webhooks/test')); ?>" hx-include="#rpos-wh-form" hx-target="#rpos-wh-test-result" hx-swap="innerHTML" data-rpos-wh-test>
                <?php echo rpos_icon('clipboard-check'); ?><?php echo rpos_t('rpos_hooks_test'); ?>
            </button>
            <div id="rpos-wh-test-result" aria-live="polite"></div>
        </section>
    </fieldset>

    <div class="rpos-wh-nav">
        <button type="button" class="tw-btn tw-btn-default" hx-get="<?php echo rpos_e(rpos_url('webhooks')); ?>" hx-target="#rpos-webhooks-body" hx-swap="innerHTML" hx-indicator="#rpos-webhooks-loading" data-rpos-wh-cancel>
            <?php echo rpos_icon('x'); ?><?php echo rpos_t('rpos_hooks_cancel'); ?>
        </button>
        <span class="rpos-wh-nav-gap"></span>
        <button type="button" class="tw-btn tw-btn-default" data-rpos-wh-back hidden><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_hooks_back'); ?></button>
        <button type="button" class="tw-btn tw-btn-primary" data-rpos-wh-next><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_hooks_next'); ?></button>
        <button type="submit" class="tw-btn tw-btn-primary" data-rpos-wh-save hidden><?php echo rpos_icon('save'); ?><?php echo rpos_t('rpos_hooks_save'); ?></button>
    </div>
</form>
