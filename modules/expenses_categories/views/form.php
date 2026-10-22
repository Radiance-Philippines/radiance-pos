<?php
/*
 * The expense category form (RadOSPOS views/expenses_categories/form.php): Category (required), Category
 * Description. The same markup and classes; rpos-float.js floats the labels as radiance-float.js does.
 * @var int|null $expense_category_id
 * @var array<string, string> $values
 * @var array<string, array{0: string, 1: list<string>}> $errors
 */
$rpos_action = rpos_url('expenses_categories/save/' . ($expense_category_id ?? -1));
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$rpos_v = static fn (string $field): string => rpos_e($values[$field] ?? '');
?>
<div id="expense_category_form_wrap" class="rpos-office-form" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<?= $this->render_office('errors', ['errors' => $errors]) ?>

<form action="<?= rpos_e($rpos_action) ?>" id="expense_category_edit_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#expense_category_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="expenses_categories">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('category_name') ?>">
            <label for="category_name" class="required tw-form-label tw-col-3"><?= rpos_t('expenses_categories_name') ?></label>
            <div class="tw-col-8">
                <input type="text" name="category_name" value="<?= $rpos_v('category_name') ?>" id="category_name" class="tw-input tw-input-sm">
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('category_description') ?>">
            <label for="category_description" class="tw-form-label tw-col-3"><?= rpos_t('expenses_categories_description') ?></label>
            <div class="tw-col-8">
                <textarea name="category_description" cols="40" rows="10" id="category_description" class="tw-input tw-input-sm"><?= "\n" . $rpos_v('category_description') ?></textarea>
            </div>
        </div>
    </fieldset>
</form>
</div>
