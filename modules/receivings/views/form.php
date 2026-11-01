<?php
/*
 * The Edit dialog of a saved receiving (drawn as rpos-float.js leaves it:
 * floating labels inside the fields): Receiving # (the receipt), the date, the supplier (type to search; an emptied
 * box means no supplier), the reference, the employee, the comments. Submit saves; Delete sits in the dialog's footer
 * (public/js/rpos-receivings.js asks first). A problem comes back as this form with the messages in #error_message_box.
 * More than 24 hours after the receiving was made ($date_late, #199) its date is read-only ($date_locked) unless the
 * person is the owner or an admin, and a line under it says so. Under the receipt's number, its DRs (#205, $drs: each
 * opens its draft), or Attach its DR when it has none.
 */
$receiving_id = (int) $row['receiving_id'];
$action = rpos_url('receivings/save/' . $receiving_id);
$sent = static fn (string $name, string $stored): string => is_string($posted[$name] ?? null) ? $posted[$name] : $stored;
$employee = (int) $sent('employee_id', (string) (int) $row['employee_id']);
?>
<div id="receivings_edit_wrap" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?php echo rpos_t('common_fields_required_message'); ?></div>

<ul id="error_message_box" class="error_message_box"<?php echo $errors === [] ? ' hidden' : ''; ?>>
    <?php foreach (array_unique($errors) as $message) : ?>
        <li><label class="has-error"><?php echo rpos_e($message); ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?php echo rpos_e($action); ?>" id="receivings_edit_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
      hx-post="<?php echo rpos_e($action); ?>" hx-target="#receivings_edit_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog"
      data-rpos-dialog-form data-rpos-receivings-edit data-confirm-delete="<?php echo rpos_t('receivings_confirm_delete'); ?>">
    <?php echo rpos_csrf_field(); ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="receiving_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption">
            <label for="receipt_number" class="tw-form-label tw-col-3 rf-caption-label"><?php echo rpos_t('receivings_receipt_number'); ?></label>
            <a href="<?php echo rpos_e(rpos_url('receivings/receipt/' . $receiving_id)); ?>" target="_blank" class="tw-form-label tw-col-8" id="receipt_number" style="text-align:left">RECV <?php echo $receiving_id; ?></a>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption" id="receiving_dr">
            <span class="tw-form-label tw-col-3 rf-caption-label"><?php echo rpos_t('rpos_drafts_panel_title'); ?></span>
            <div class="tw-col-8" style="text-align:left">
                <?php if (($drs ?? []) === []) : ?>
                <span class="tw-text-sm tw-text-slate-600"><?php echo rpos_t('rpos_drafts_panel_none'); ?></span>
                <a href="<?php echo rpos_e(rpos_url('receiving_drafts/attach/' . $receiving_id)); ?>" target="_blank" class="tw-btn tw-btn-default tw-btn-sm"><span class="glyphicon glyphicon-paperclip" aria-hidden="true"></span> <?php echo rpos_t('rpos_drafts_panel_attach'); ?></a>
                <?php else : ?>
                <?php foreach ($drs as $dr) : ?>
                <a href="<?php echo rpos_e(rpos_url('receiving_drafts/show/' . (int) $dr['draft_id'])); ?>" target="_blank" class="rpos-recv-dr-link"><span class="glyphicon glyphicon-file" aria-hidden="true"></span> DR <?php echo rpos_e(trim((string) $dr['dr_no']) !== '' ? (string) $dr['dr_no'] : '#' . (int) $dr['draft_id']); ?></a>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8 rf-host">
                <?php $stored_date = date($date_format, strtotime((string) $row['receiving_time']) ?: 0); ?>
                <input type="text" name="date" id="datetime" value="<?php echo rpos_e($date_locked ? $stored_date : $sent('date', $stored_date)); ?>" class="datetime tw-input tw-input-sm" placeholder=" " autocomplete="off" spellcheck="false"<?php echo $date_locked ? ' readonly aria-describedby="rpos-recv-date-note" data-rpos-recv-date-locked' : ($date_late ? ' aria-describedby="rpos-recv-date-note"' : ''); ?>>
                <label for="datetime" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?php echo rpos_t('receivings_date'); ?></label>
                <?php if ($date_late) : /* #199: more than 24 hours since it was made */ ?>
                <p id="rpos-recv-date-note" class="tw-text-sm tw-text-slate-600 tw-mt-1 tw-mb-0"><span class="glyphicon glyphicon-lock" aria-hidden="true"></span> <?php echo rpos_t($date_locked ? 'rpos_receivings_date_locked' : 'rpos_receivings_date_late'); ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8 rf-host rpos-suggest-host">
                <input type="text" name="supplier_name" id="supplier_name" value="<?php echo rpos_e($sent('supplier_name', $supplier_name)); ?>" class="tw-input tw-input-sm" placeholder=" "
                       role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="supplier_picks" autocomplete="off" spellcheck="false"
                       hx-get="<?php echo rpos_e(rpos_url('receivings/pick_supplier')); ?>" hx-trigger="input changed delay:300ms" hx-target="#supplier_picks" hx-swap="innerHTML" hx-sync="this:replace" hx-indicator="this"
                       hx-vals='js:{term: document.getElementById("supplier_name").value}' data-rpos-pick="supplier_id">
                <label for="supplier_name" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?php echo rpos_t('receivings_supplier'); ?></label>
                <input type="hidden" name="supplier_id" id="supplier_id" value="<?php echo rpos_e($sent('supplier_id', $row['supplier_id'] === null ? '' : (string) (int) $row['supplier_id'])); ?>">
                <div id="supplier_picks" class="rpos-suggest" data-for="supplier_name"></div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8 rf-host">
                <input type="text" name="reference" id="recv_edit_reference" value="<?php echo rpos_e($sent('reference', (string) ($row['reference'] ?? ''))); ?>" class="tw-input tw-input-sm" placeholder=" " maxlength="<?php echo Receivings_rules::MAX_REFERENCE; ?>">
                <label for="recv_edit_reference" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?php echo rpos_t('receivings_reference'); ?></label>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption">
            <label for="employee_id" class="tw-form-label tw-col-3 rf-caption-label"><?php echo rpos_t('receivings_employee'); ?></label>
            <div class="tw-col-8">
                <select name="employee_id" id="employee_id" class="tw-input">
                    <?php foreach ($employees as $id => $name) : ?>
                        <option value="<?php echo (int) $id; ?>"<?php echo $id === $employee ? ' selected' : ''; ?>><?php echo rpos_e($name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8 rf-host">
                <textarea name="comment" id="comment" cols="40" rows="10" class="tw-input tw-input-sm" placeholder=" "><?php echo rpos_e($sent('comment', (string) ($row['comment'] ?? ''))); ?></textarea>
                <label for="comment" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?php echo rpos_t('receivings_comments'); ?></label>
            </div>
        </div>
    </fieldset>
</form>
</div>
