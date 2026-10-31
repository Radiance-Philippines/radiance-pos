<?php
/*
 * A sale's notes (#97), under the sale in its dialog and answered again by POST sales/note/<id>: each note with who and
 * when (the activity log's sale.note rows), then a box to add one. A note is kept beside the sale, never in it: the
 * sale, its comment, its receipt and every figure stay as they were issued.
 * $sale_id, $notes (Activity::notes), $errors (messages), $typed (the box's text after a refusal), $date_format.
 */
// drawn inside the sale's dialog ($form set: its own $errors and $typed are the dialog's, not the notes'), or alone
$inside = isset($form);
$sale_id = (int) ($inside ? $form['sale']['sale_id'] : $sale_id);
$notes = $inside ? $form['notes'] : $notes;
$note_errors = $inside ? [] : ($errors ?? []);
$note_typed = $inside ? '' : (string) ($typed ?? '');
?>
<section class="rpos-sale-notes" id="rpos-sale-notes" aria-labelledby="rpos-sale-notes-title">
    <h3 class="rpos-sale-notes-title" id="rpos-sale-notes-title"><?php echo rpos_t('rpos_void_notes'); ?></h3>
    <?php if ($notes === []) : ?>
        <p class="rpos-void-help"><?php echo rpos_t('rpos_void_notes_none'); ?></p>
    <?php else : ?>
        <ol class="rpos-sale-notes-list">
            <?php foreach ($notes as $note) : ?>
                <li><span class="rpos-sale-note-meta"><?php echo rpos_e(date($date_format, strtotime((string) $note['at']) ?: 0) . ' · ' . trim(($note['first_name'] ?? '') . ' ' . ($note['last_name'] ?? ''))); ?></span>
                    <span class="rpos-sale-note-text"><?php echo rpos_e((string) $note['summary']); ?></span></li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
    <?php foreach ($note_errors as $message) : ?>
        <p class="has-error rpos-sale-note-error" role="alert"><?php echo rpos_e($message); ?></p>
    <?php endforeach; ?>
    <label for="rpos-sale-note" class="rpos-void-label"><?php echo rpos_t('rpos_void_note_label'); ?></label>
    <textarea name="note" id="rpos-sale-note" rows="2" maxlength="<?php echo Sales_edit::NOTE_MAX; ?>" class="tw-input tw-input-sm" aria-describedby="rpos-sale-note-help"><?php echo rpos_e($note_typed); ?></textarea>
    <p class="rpos-void-help" id="rpos-sale-note-help"><?php echo rpos_t('rpos_void_note_help'); ?></p>
    <button type="button" class="tw-btn tw-btn-default tw-btn-sm" id="rpos-sale-note-add" hx-post="<?php echo rpos_e(rpos_url('sales/note/' . $sale_id)); ?>"
            hx-include="#rpos-sale-note" hx-target="#rpos-sale-notes" hx-swap="outerHTML" hx-disabled-elt="this"><?php echo rpos_icon('plus'); ?><?php echo rpos_t('rpos_void_note_add'); ?></button>
</section>
