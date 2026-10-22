<?php
/*
 * The gift card form (RadOSPOS views/giftcards/form.php): Customer (type to search the customers), Gift Card Number
 * (required with series numbering; with random numbering a blank number on a new card is made on save), Value. The
 * same markup and classes; rpos-float.js floats the labels as radiance-float.js does. Posted with HTMX into the
 * dialog; a problem comes back as this form again, with the messages in #error_message_box and the fields marked
 * .has-error.
 * @var int|null $giftcard_id
 * @var array<string, string> $values
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var bool $series
 * @var string $currency_symbol
 * @var bool $currency_after
 */
$rpos_action = rpos_url('giftcards/save/' . ($giftcard_id ?? -1));
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$rpos_v = static fn (string $field): string => rpos_e($values[$field] ?? '');
$rpos_addon = '<span class="tw-input-group-addon tw-input-group-addon-sm">' . rpos_e($currency_symbol) . '</span>';
?>
<div id="giftcard_form_wrap" class="rpos-office-form" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<?= $this->render_office('errors', ['errors' => $errors]) ?>

<form action="<?= rpos_e($rpos_action) ?>" id="giftcard_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#giftcard_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="giftcard_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('person_name') ?>">
            <label for="person_name" class="tw-form-label tw-col-3"><?= rpos_t('giftcards_person_id') ?></label>
            <div class="tw-col-8 rpos-office-suggest-host">
                <input type="text" name="person_name" value="<?= $rpos_v('person_name') ?>" id="person_name" class="tw-input tw-input-sm" autocomplete="off" spellcheck="false"
                    role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="person_name_suggestions" data-rpos-office-pick="person_id"
                    hx-get="<?= rpos_e(rpos_url('giftcards/suggest_customer')) ?>" hx-trigger="input changed delay:300ms" hx-target="#person_name_suggestions" hx-swap="innerHTML" hx-sync="this:replace"
                    hx-vals='js:{term: document.getElementById("person_name").value}'>
                <input type="hidden" name="person_id" value="<?= $rpos_v('person_id') ?>" id="person_id">
                <div id="person_name_suggestions" class="rpos-office-suggest" data-for="person_name"></div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('giftcard_number') ?>">
            <label for="giftcard_number" class="tw-form-label tw-col-3<?= $series ? ' required' : '' ?>"><?= rpos_t('giftcards_giftcard_number') ?></label>
            <div class="tw-col-4">
                <input type="text" name="giftcard_number" value="<?= $rpos_v('giftcard_number') ?>" id="giftcard_number" class="tw-input tw-input-sm"<?= $series ? ' inputmode="numeric"' : '' ?>>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('giftcard_amount') ?>">
            <label for="giftcard_amount" class="required tw-form-label tw-col-3"><?= rpos_t('giftcards_card_value') ?></label>
            <div class="tw-col-4">
                <div class="input-group tw-input-group tw-input-group-sm">
                    <?= $currency_after ? '' : $rpos_addon ?>
                    <input type="text" name="giftcard_amount" value="<?= $rpos_v('giftcard_amount') ?>" id="giftcard_amount" class="tw-input tw-input-sm" inputmode="decimal">
                    <?= $currency_after ? $rpos_addon : '' ?>
                </div>
            </div>
        </div>
    </fieldset>
</form>
</div>
