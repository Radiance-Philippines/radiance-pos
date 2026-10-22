<?php
/*
 * The SMS form for one person (RadOSPOS views/messages/form_sms.php: the people lists' phone icon opens it in the
 * slide-over dialog): first and last name (read only), the phone (theirs, editable), the message (the shop's saved
 * message, Settings > Mensahe). The same markup and classes; posted with HTMX into the dialog: a problem comes back
 * as this form again, a send closes the dialog with the toast.
 * $person_id, $person, $phone, $message, $errors field => language key
 */
$rpos_action = rpos_url('messages/send_form' . ($person_id !== null ? '/' . $person_id : ''));
$rpos_row = static fn (string $field): string => 'form-group tw-form-group form-group-sm tw-form-group-sm' . (isset($errors[$field]) ? ' has-error' : '');
?>
<div id="sms_form_wrap" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : ' role="alert"' ?>>
    <?php foreach ($errors as $rpos_for => $rpos_key) : ?>
    <li><label class="has-error" for="<?= rpos_e((string) $rpos_for) ?>"><?= rpos_t($rpos_key) ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?= rpos_e($rpos_action) ?>" id="send_sms_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#sms_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <label for="first_name" class="tw-form-label tw-col-2"><?= rpos_t('messages_first_name') ?></label>
            <div class="tw-col-10">
                <input class="tw-input tw-input-sm" type="text" name="first_name" id="first_name" value="<?= rpos_e((string) $person['first_name']) ?>" readonly>
            </div>
        </div>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <label for="last_name" class="tw-form-label tw-col-2"><?= rpos_t('messages_last_name') ?></label>
            <div class="tw-col-10">
                <input class="tw-input tw-input-sm" type="text" name="last_name" id="last_name" value="<?= rpos_e((string) $person['last_name']) ?>" readonly>
            </div>
        </div>
        <div class="<?= $rpos_row('phone') ?>">
            <label for="phone" class="tw-form-label tw-col-2 required"><?= rpos_t('messages_phone') ?></label>
            <div class="tw-col-10">
                <div class="input-group tw-input-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-phone-alt"></span></span>
                    <input class="tw-input tw-input-sm required" type="text" name="phone" id="phone" value="<?= rpos_e($phone) ?>" inputmode="tel">
                </div>
            </div>
        </div>
        <div class="<?= $rpos_row('message') ?>">
            <label for="message" class="tw-form-label tw-col-2 required"><?= rpos_t('messages_message') ?></label>
            <div class="tw-col-10">
                <textarea class="tw-input tw-input-sm required" name="message" id="message" cols="40" rows="10"><?= rpos_e($message) ?></textarea>
            </div>
        </div>
    </fieldset>
</form>
</div>
