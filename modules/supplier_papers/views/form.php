<?php
/*
 * Add a supplier's paper (#140, Supplier_papers::add / save), in the dialog: the monthly statement (#205: a DR goes on
 * its receiving now, Attach its DR; the note says where), its photo or PDF, the supplier, number, date and total; its
 * period and its lines pasted one per line. Errors come back in the form, with the file to choose again (a browser
 * never keeps it). $in, $errors, $suppliers, $bad
 */
use Radiance\Lang;

$rpos_err = static fn (string $f): string => isset($errors[$f]) ? '<p class="rpos-papers-error" role="alert">' . rpos_e(Lang::line($errors[$f], ...($f === 'lines' ? [implode(', ', $bad ?? [])] : []))) . '</p>' : '';
$rpos_statement = $in['kind'] === 'statement';
?>
<div id="rpos_papers_form_wrap" data-rpos-dialog-default="submit">
<form action="<?php echo rpos_e(rpos_url('supplier_papers/save')); ?>" id="rpos_papers_form" enctype="multipart/form-data" method="post" accept-charset="utf-8" novalidate
    hx-post="<?php echo rpos_e(rpos_url('supplier_papers/save')); ?>" hx-encoding="multipart/form-data" hx-target="#rpos_papers_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form class="rpos-papers-form">
    <?php echo rpos_csrf_field(); ?>
    <?php if ($errors !== []) : ?>
        <p class="rpos-papers-error" role="alert"><?php echo rpos_t('rpos_papers_error_again'); ?></p>
    <?php endif; ?>

    <fieldset class="rpos-papers-kind">
        <legend><?php echo rpos_t('rpos_papers_kind'); ?></legend>
        <?php foreach (Paper_store::NEW_KINDS as $rpos_k) : ?>
        <label><input type="radio" name="kind" value="<?php echo $rpos_k; ?>"<?php echo $in['kind'] === $rpos_k ? ' checked' : ''; ?> data-rpos-papers-kind> <span><strong><?php echo rpos_t('rpos_papers_kind_' . $rpos_k); ?></strong> <small><?php echo rpos_t('rpos_papers_kind_' . $rpos_k . '_help'); ?></small></span></label>
        <?php endforeach; ?>
        <?php echo $rpos_err('kind'); ?>
    </fieldset>
    <p class="rpos-papers-note" id="rpos-papers-dr-moved"><span class="glyphicon glyphicon-paperclip" aria-hidden="true"></span> <?php echo rpos_t('rpos_papers_dr_moved'); ?>
        <a href="<?php echo rpos_e(rpos_url('reports/detailed_receivings')); ?>" class="tw-btn tw-btn-default tw-btn-sm"><span class="glyphicon glyphicon-list-alt" aria-hidden="true"></span> <?php echo rpos_t('rpos_papers_dr_moved_link'); ?></a></p>

    <label class="rpos-papers-field"><span><?php echo rpos_t('rpos_papers_file'); ?></span>
        <input type="file" name="paper_file" class="tw-input" accept=".jpg,.jpeg,.png,.webp,.pdf,.xlsx,.csv,image/*,application/pdf">
        <small><?php echo rpos_t('rpos_papers_file_help'); ?></small>
        <small><?php echo rpos_t('rpos_papers_ocr_limits'); ?></small>
        <?php echo $rpos_err('paper_file'); ?>
    </label>
    <p class="rpos-papers-ocr" role="status" aria-live="polite" hidden data-rpos-papers-ocr
       data-src="<?php echo rpos_e(rpos_asset('js/lib/ocr/rpos-ocr.min.js')); ?>" data-base="<?php echo rpos_e(Supplier_papers::OCR_BASE); ?>" data-read="<?php echo rpos_e(rpos_url('supplier_papers/read')); ?>"
       data-first="<?php echo rpos_t('rpos_papers_ocr_first'); ?>" data-reading="<?php echo rpos_t('rpos_papers_ocr_reading'); ?>" data-done="<?php echo rpos_t('rpos_papers_ocr_done'); ?>"
       data-none="<?php echo rpos_t('rpos_papers_ocr_none'); ?>" data-failed="<?php echo rpos_t('rpos_papers_ocr_failed'); ?>"
       data-field-reference="<?php echo rpos_t('rpos_papers_ocr_field_reference'); ?>" data-field-date="<?php echo rpos_t('rpos_papers_ocr_field_date'); ?>"
       data-field-total="<?php echo rpos_t('rpos_papers_ocr_field_total'); ?>" data-field-supplier="<?php echo rpos_t('rpos_papers_ocr_field_supplier'); ?>"></p>

    <div class="rpos-papers-grid">
        <label class="rpos-papers-field"><span><?php echo rpos_t('suppliers_supplier'); ?></span>
            <select name="supplier_id" class="tw-input">
                <option value="0"><?php echo rpos_t('rpos_papers_supplier_none'); ?></option>
                <?php foreach ($suppliers as $rpos_s) : ?>
                <option value="<?php echo (int) $rpos_s['person_id']; ?>"<?php echo (int) $rpos_s['person_id'] === (int) $in['supplier_id'] ? ' selected' : ''; ?>><?php echo rpos_e((string) $rpos_s['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <?php echo $rpos_err('supplier_id'); ?>
        </label>
        <label class="rpos-papers-field"><span data-rpos-papers-dr><?php echo rpos_t('rpos_papers_reference_dr'); ?></span>
            <input type="text" name="reference" maxlength="60" class="tw-input" value="<?php echo rpos_e($in['reference']); ?>" autocomplete="off">
            <?php echo $rpos_err('reference'); ?>
        </label>
        <label class="rpos-papers-field"><span><?php echo rpos_t('rpos_papers_date'); ?></span>
            <input type="date" name="paper_date" class="tw-input" value="<?php echo rpos_e($in['paper_date']); ?>">
            <?php echo $rpos_err('paper_date'); ?>
        </label>
        <label class="rpos-papers-field" data-rpos-papers-statement<?php echo $rpos_statement ? '' : ' hidden'; ?>><span><?php echo rpos_t('rpos_papers_period_to'); ?></span>
            <input type="date" name="period_to" class="tw-input" value="<?php echo rpos_e($in['period_to']); ?>">
            <?php echo $rpos_err('period_to'); ?>
        </label>
        <label class="rpos-papers-field"><span><?php echo rpos_t('rpos_papers_total'); ?></span>
            <input type="text" name="total" inputmode="decimal" maxlength="16" class="tw-input" value="<?php echo rpos_e($in['total']); ?>" placeholder="0.00">
            <?php echo $rpos_err('total'); ?>
        </label>
    </div>

    <label class="rpos-papers-field" data-rpos-papers-statement<?php echo $rpos_statement ? '' : ' hidden'; ?>><span><?php echo rpos_t('rpos_papers_lines_label'); ?></span>
        <textarea name="lines" rows="5" class="tw-input" placeholder="DR-1001, 2026-03-02, 12,500.00"><?php echo rpos_e($in['lines']); ?></textarea>
        <small><?php echo rpos_t('rpos_papers_lines_help'); ?></small>
        <?php echo $rpos_err('lines'); ?>
    </label>

    <label class="rpos-papers-field"><span><?php echo rpos_t('rpos_papers_note'); ?></span>
        <textarea name="note" rows="2" maxlength="500" class="tw-input"><?php echo rpos_e($in['note']); ?></textarea>
    </label>
</form>
<script src="<?php echo rpos_e(rpos_asset('js/rpos-papers-ocr.js')); ?>"></script>
<script>
// a statement has a period and its lines; a DR has neither
(function () {
    var form = document.getElementById('rpos_papers_form');
    if (!form) { return; }
    var sync = function () {
        var statement = (form.querySelector('[data-rpos-papers-kind]:checked') || {}).value === 'statement';
        form.querySelectorAll('[data-rpos-papers-statement]').forEach(function (el) { el.hidden = !statement; });
    };
    form.addEventListener('change', function (e) { if (e.target.hasAttribute('data-rpos-papers-kind')) { sync(); } });
    sync();
}());
</script>
</div>
