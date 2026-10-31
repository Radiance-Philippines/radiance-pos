<?php
/*
 * A completed sale is never changed: a mistake is voided with a reason, then rung again (owner, 2026-10-25: "Void with
 * reason"; #97). Daily Sales' sale dialog, its Void, its notes, the VOID slip and the VOID mark of a reprint. The same
 * keys in the same order (sorted) in language/tl-PH/rpos_void_lang.php. BIR's own words (VOID, VOID No., Invoice No.)
 * stay in English in both languages (DECISIONS Q21).
 */

$lang["rpos_void_after_z"] = "Invoice No. %1 is in Z-Reading %2, already closed: BIR does not allow voiding a sale after its day's Z-Reading. Return it instead (Return mode, scan %3).";
$lang["rpos_void_already"] = "This sale is already voided. A void is final.";
$lang["rpos_void_button"] = "Void";
$lang["rpos_void_confirm"] = "Void %1? The sale stays on record, marked VOID with its own void number, and its stock comes back. A void cannot be undone: ring the sale again if needed.";
$lang["rpos_void_done"] = "%1 voided (%2). Ring it again if needed.";
$lang["rpos_void_final"] = "A void is final: it is never restored. Ring the sale again if needed.";
$lang["rpos_void_grant"] = "Voiding a sale needs the switch Void a sale (Employees > Permissions > Selling). Ask the shop's manager.";
$lang["rpos_void_heading"] = "Void this sale";
$lang["rpos_void_help"] = "For a mistake: the sale is kept and marked VOID with its own void number, its stock comes back, and you ring it again correctly. Choose why, then press Void.";
$lang["rpos_void_locked"] = "A completed sale is never changed (BIR). If it is wrong, void it with a reason and ring it again.";
$lang["rpos_void_locked_note"] = "Completed: this sale is never changed (BIR). A mistake is voided with a reason, then rung again.";
$lang["rpos_void_next_ring"] = "Ring it again";
$lang["rpos_void_no_restore"] = "A voided sale is not restored: a void is final. Ring the sale again.";
$lang["rpos_void_not_completed"] = "Only a completed sale is voided here. A suspended sale, a quote or a work order is canceled at the register.";
$lang["rpos_void_note_add"] = "Add note";
$lang["rpos_void_note_added"] = "Note added to %1.";
$lang["rpos_void_note_empty"] = "Type the note first.";
$lang["rpos_void_note_help"] = "A note is kept beside the sale with your name and the time. It never changes the sale or its receipt.";
$lang["rpos_void_note_label"] = "New note";
$lang["rpos_void_note_too_long"] = "A note is at most %1 characters.";
$lang["rpos_void_notes"] = "Notes";
$lang["rpos_void_notes_none"] = "No notes on this sale.";
$lang["rpos_void_reason_customer_cancelled"] = "Customer cancelled";
$lang["rpos_void_reason_duplicate"] = "Rung twice (duplicate)";
$lang["rpos_void_reason_label"] = "Reason";
$lang["rpos_void_reason_none"] = "No reason recorded (voided before reasons were kept).";
$lang["rpos_void_reason_other"] = "Other (say what)";
$lang["rpos_void_reason_required"] = "Choose why the sale is voided.";
$lang["rpos_void_reason_text_required"] = "Say what the reason is: Other needs the details.";
$lang["rpos_void_reason_too_long"] = "The details are at most %1 characters.";
$lang["rpos_void_reason_wrong_customer"] = "Wrong customer";
$lang["rpos_void_reason_wrong_item"] = "Wrong item";
$lang["rpos_void_reason_wrong_price"] = "Wrong price";
$lang["rpos_void_record_no"] = "Void record no. %1";
$lang["rpos_void_slip_amount"] = "Amount";
$lang["rpos_void_slip_at"] = "Voided at";
$lang["rpos_void_slip_by"] = "Voided by";
$lang["rpos_void_slip_machine"] = "Machine";
$lang["rpos_void_slip_print"] = "Print the VOID slip";
$lang["rpos_void_slip_sale_date"] = "Sale date";
$lang["rpos_void_slip_voids"] = "Voids";
$lang["rpos_void_text_help"] = "Required for Other; for the other reasons it may say more (e.g. the right price).";
$lang["rpos_void_text_label"] = "Details";
$lang["rpos_void_total"] = "Total";
$lang["rpos_void_use_void"] = "A completed sale is not deleted or changed: open it and press Void, with a reason.";
$lang["rpos_void_view_title"] = "Sale";
$lang["rpos_void_voided_by"] = "Voided %1 by %2.";
