<?php
/*
 * Every return names its original receipt and its reason (#350; owner, 2026-11-15 dialog "Cashiers keep Return +
 * alert"; core/Pos/Returns): the box beside Complete, what the server refuses, the return's receipt. The same keys in the
 * same order (sorted) in language/tl-PH/rpos_return_lang.php. The phone alert's words are in rpos_push_lang.php.
 */

$lang["rpos_return_both_required"] = "This return needs its reason and the original receipt number.";
$lang["rpos_return_from_device"] = "No reason or receipt (from a device)";
$lang["rpos_return_heading"] = "Return details";
$lang["rpos_return_help"] = "Every return needs the original receipt and a reason, and the owner is told.";
$lang["rpos_return_mark_for"] = "Return for %1";
$lang["rpos_return_not_on_receipt"] = "%1 is not on %2: only what that receipt sold can be returned.";
$lang["rpos_return_ok"] = "The receipt and the items match: return for %1.";
$lang["rpos_return_price_over"] = "%1 is refunded at most %2 on %3: what that receipt charged for it.";
$lang["rpos_return_reason_changed_mind"] = "Customer changed their mind";
$lang["rpos_return_reason_choose"] = "Choose a reason";
$lang["rpos_return_reason_defective"] = "Defective or expired";
$lang["rpos_return_reason_exchange"] = "Exchange for another item";
$lang["rpos_return_reason_label"] = "Reason";
$lang["rpos_return_reason_other"] = "Other (say what)";
$lang["rpos_return_reason_required"] = "Choose why the item is returned.";
$lang["rpos_return_reason_wrong_item"] = "Wrong item";
$lang["rpos_return_receipt_hint"] = "Scan or type, e.g. POS 123";
$lang["rpos_return_receipt_is_return"] = "%1 is itself a return: scan the receipt of the sale.";
$lang["rpos_return_receipt_label"] = "Original receipt";
$lang["rpos_return_receipt_open"] = "%1 is not a completed sale (on hold, a quote or a work order), so nothing on it can be returned.";
$lang["rpos_return_receipt_required"] = "Scan or type the number of the receipt being returned, e.g. POS 123.";
$lang["rpos_return_receipt_unknown"] = "No sale has the number %1: check the number on the receipt.";
$lang["rpos_return_receipt_voided"] = "%1 was voided, so it can't be returned.";
$lang["rpos_return_serial_not_on_receipt"] = "%1 with serial %2 is not on %3: return the serial that receipt sold.";
$lang["rpos_return_serial_returned"] = "%1 with serial %2 already came back against %3.";
$lang["rpos_return_text_hint"] = "Required for Other";
$lang["rpos_return_text_label"] = "Details";
$lang["rpos_return_text_required"] = "Say what the reason is: Other needs the details.";
$lang["rpos_return_text_too_long"] = "The details are at most %1 characters.";
$lang["rpos_return_too_many"] = "%1: at most %2 can be returned on %3 (bought %4, returned before %5).";
