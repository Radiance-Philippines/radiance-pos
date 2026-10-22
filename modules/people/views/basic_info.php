<?php
/*
 * The person fields (RadOSPOS views/people/form_basic_info.php), the same rows, ids and classes; public/js/rpos-float.js
 * floats the labels into the fields as radiance-float.js does there. $person: the stored or posted values; $errors:
 * field => [key, args] (the field's row is marked .has-error, as jQuery validate's highlight).
 * Not ported: the Nominatim (OpenStreetMap) look-up of postcode / city / state / country.
 */
$v = static fn (string $field): string => rpos_e(isset($person[$field]) ? (string) $person[$field] : '');
$row = static fn (string $field): string => 'form-group tw-form-group form-group-sm tw-form-group-sm' . (isset($errors[$field]) ? ' has-error' : '');
$gender = isset($person['gender']) && $person['gender'] !== null && $person['gender'] !== '' ? (string) $person['gender'] : '';
$plain = static function (string $field, string $label, string $id = '') use ($v, $row): string {
    $id = $id !== '' ? $id : $field;

    return '<div class="' . $row($field) . '">'
        . '<label for="' . $id . '" class="tw-form-label tw-col-3">' . rpos_t($label) . '</label>'
        . '<div class="tw-col-8"><input type="text" name="' . $field . '" value="' . $v($field) . '" id="' . $id . '" class="tw-input tw-input-sm"></div>'
        . '</div>';
};
?>
<div class="<?= $row('first_name') ?>">
    <label for="first_name" class="required tw-form-label tw-col-3"><?= rpos_t('common_first_name') ?></label>
    <div class="tw-col-8">
        <input type="text" name="first_name" value="<?= $v('first_name') ?>" id="first_name" class="tw-input tw-input-sm">
    </div>
</div>

<div class="<?= $row('last_name') ?>">
    <label for="last_name" class="required tw-form-label tw-col-3"><?= rpos_t('common_last_name') ?></label>
    <div class="tw-col-8">
        <input type="text" name="last_name" value="<?= $v('last_name') ?>" id="last_name" class="tw-input tw-input-sm">
    </div>
</div>

<div class="form-group tw-form-group form-group-sm tw-form-group-sm">
    <label for="gender" class="tw-form-label tw-col-3"><?= rpos_t('common_gender') ?></label>
    <div class="tw-col-4">
        <label class="tw-radio-inline">
            <input type="radio" name="gender" value="1" id="gender"<?= $gender === '1' ? ' checked="checked"' : '' ?>> <?= rpos_t('common_gender_male') ?>
        </label>
        <label class="tw-radio-inline">
            <input type="radio" name="gender" value="0" id="gender_female"<?= $gender === '0' ? ' checked="checked"' : '' ?>> <?= rpos_t('common_gender_female') ?>
        </label>
    </div>
</div>

<div class="<?= $row('email') ?>">
    <label for="email" class="tw-form-label tw-col-3"><?= rpos_t('common_email') ?></label>
    <div class="tw-col-8">
        <div class="input-group tw-input-group">
            <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-envelope"></span></span>
            <input type="text" name="email" value="<?= $v('email') ?>" id="email" class="tw-input tw-input-sm">
        </div>
    </div>
</div>

<div class="<?= $row('phone_number') ?>">
    <label for="phone_number" class="tw-form-label tw-col-3"><?= rpos_t('common_phone_number') ?></label>
    <div class="tw-col-8">
        <div class="input-group tw-input-group">
            <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-phone-alt"></span></span>
            <input type="text" name="phone_number" value="<?= $v('phone_number') ?>" id="phone_number" class="tw-input tw-input-sm">
        </div>
    </div>
</div>

<?= $plain('address_1', 'common_address_1') ?>

<?= $plain('address_2', 'common_address_2') ?>

<?= $plain('city', 'common_city') ?>

<?= $plain('state', 'common_state') ?>

<?= $plain('zip', 'common_zip', 'postcode') ?>

<?= $plain('country', 'common_country') ?>

<div class="<?= $row('comments') ?>">
    <label for="comments" class="tw-form-label tw-col-3"><?= rpos_t('common_comments') ?></label>
    <div class="tw-col-8">
        <textarea name="comments" cols="40" rows="10" id="comments" class="tw-input tw-input-sm"><?= $v('comments') ?></textarea>
    </div>
</div>
