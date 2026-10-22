<?php
/*
 * The Send SMS page (RadOSPOS views/messages/sms.php): phone number(s) and the message in a centred panel, Submit.
 * Posted with HTMX; the answer is a toast (the page stays as typed, as there). rpos-float.js floats the labels.
 */
$rpos_action = rpos_url('messages/send');
?>
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<div class="tw-jumbotron phone:!tw-max-w-none phone:tw-px-[15px]" style="max-width: 60%; margin:auto">
    <form action="<?= rpos_e($rpos_action) ?>" id="send_sms_form" method="post" accept-charset="utf-8" autocomplete="off"
        hx-post="<?= rpos_e($rpos_action) ?>" hx-swap="none" hx-sync="this:drop">
        <?= rpos_csrf_field() ?>
        <fieldset>
            <legend style="text-align: center;"><?= rpos_t('messages_sms_send') ?></legend>
            <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                <label for="phone" class="tw-col-3 tw-form-label"><?= rpos_t('messages_phone') ?></label>
                <div class="tw-col-9">
                    <input class="tw-input tw-input-sm" type="text" name="phone" id="phone" placeholder="<?= rpos_t('messages_phone_placeholder') ?>" inputmode="tel">
                    <span class="tw-help-block" style="text-align:center;"><?= rpos_t('messages_multiple_phones') ?></span>
                </div>
            </div>

            <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                <label for="message" class="tw-col-3 tw-form-label"><?= rpos_t('messages_message') ?></label>
                <div class="tw-col-9">
                    <textarea class="tw-input tw-input-sm" rows="3" id="message" name="message" placeholder="<?= rpos_t('messages_message_placeholder') ?>"></textarea>
                </div>
            </div>

            <input type="submit" name="submit_form" value="<?= rpos_t('common_submit') ?>" id="submit_form" class="tw-btn tw-btn-primary tw-btn-sm tw-float-right">
        </fieldset>
    </form>
</div>
