<?php
/*
 * radiance-pos's own cashier wording (keys RadOSPOS's sales_lang.php does not have, or had hard-coded in English:
 * the default receipt's Cashier / Item / Amount / TOTAL / Payment / CHANGE, DECISIONS.md Q21). Same keys, same
 * order, in language/tl-PH/rpos_sales_lang.php.
 */

$lang["rpos_sales_vat_exempt"] = "VAT-exempt sale (SC/PWD/Solo Parent)";
$lang["rpos_sales_stock_in"] = "[%1 in %2]";
$lang["rpos_sales_receipt_cashier"] = "Cashier";
$lang["rpos_sales_receipt_item"] = "Item";
$lang["rpos_sales_receipt_amount"] = "Amount";
$lang["rpos_sales_receipt_total"] = "TOTAL:";
$lang["rpos_sales_receipt_items"] = "%1 Items";
$lang["rpos_sales_receipt_payment"] = "%1 Payment";
$lang["rpos_sales_receipt_change"] = "CHANGE";
$lang["rpos_sales_receipt_not_found"] = "There is no sale with that number.";
$lang["rpos_sales_needs_sqlite"] = "The cashier works on the shop's own SQLite file. This shop is still read from MySQL.";
$lang["rpos_sales_busy"] = "Another cashier is saving a sale. Try again in a moment.";
$lang["rpos_sales_deleted_filter"] = "Voided";
$lang["rpos_sales_own_only"] = "Only your sales: %1";
$lang["rpos_sales_own_only_help"] = "You see only the sales you rang up yourself. Everyone's sales need the permission See the whole shop's sales (Employees > Permissions > Reports).";
$lang["rpos_sales_customer_unknown"] = "Choose the customer from the list, or leave the box empty.";
$lang["rpos_sales_employee_unknown"] = "Choose the employee from the list.";
$lang["rpos_sales_receipt_qty"] = "Qty";
$lang["rpos_sales_receipt_vatable"] = "VATable sales";
$lang["rpos_sales_mail_not_set_up"] = "This shop has no email set up yet (Configuration > Setup & Conf > Email).";
$lang["rpos_sales_qty_less"] = "One fewer";
$lang["rpos_sales_qty_more"] = "One more";

// the special-discount buyer: SC, PWD, NAAC, Solo Parent (owner, 2026-10-25: "do all that", #85); the ID's own name
// ("SC ID No.", "PNSTM ID No.") and "TIN" are BIR's wording, in English in both languages (core/Pos/DiscountBuyer)
$lang["rpos_sales_buyer_hint"] = "The %1 discount is given only on seeing the ID: type its number before completing the sale.";
$lang["rpos_sales_buyer_name"] = "Name";
$lang["rpos_sales_buyer_child"] = "Child's name (6 years old or under)";
$lang["rpos_sales_buyer_child_birth"] = "Child's birth date";
$lang["rpos_sales_buyer_id_required"] = "Type the buyer's %1 first: the discount is given only on seeing the ID.";
$lang["rpos_sales_buyer_heading"] = "%1 discount given to";

// the customer email (owner, 2026-10-25: "make it more beaiutiful", #79)
$lang["rpos_sales_email_receipt_subject"] = "Your receipt from %1 · %2 · %3";
$lang["rpos_sales_email_document_subject"] = "%1 %2 from %3 · %4";
$lang["rpos_sales_email_receipt_hello"] = "Hi %1, thank you for your purchase! Here is your receipt.";
$lang["rpos_sales_email_receipt_thanks"] = "Thank you for your purchase! Here is your receipt.";
$lang["rpos_sales_email_document_hello"] = "Hi %1, here is your %2 from %3.";
// who served the customer, not "Employee" (owner, 2026-10-25: "lets not use the term employee here." -> "how about Representative ?", "Sales Representative???")
$lang["rpos_sales_email_rep"] = "Sales Representative";
$lang["rpos_sales_email_sent_by"] = "Sent by %1 through Radiance POS";
$lang["rpos_sales_email_preview_button"] = "Preview email";
$lang["rpos_sales_email_preview"] = "Preview: this email was not sent";
$lang["rpos_sales_email_preview_to"] = "It would go to %1";
$lang["rpos_sales_email_preview_subject"] = "Subject: %1";
$lang["rpos_sales_withholding_over"] = "Withholding Tax is part of what is due: more than 0 and at most %1.";

// the BIR machine this device is (#86, Configuration > Tax > Machines)
$lang["rpos_sales_machine"] = "Machine: %1";
$lang["rpos_sales_machine_ask"] = "Ask whoever has Settings in your shop to set this device as its BIR machine.";
$lang["rpos_sales_machine_none"] = "This device is not one of the shop's BIR machines: its sales take no machine invoice number.";
$lang["rpos_sales_machine_settings"] = "Set it in Configuration > Tax";

// which lines the special discount covers (#99, Items > Categories and the item form): the register's mark per line,
// and on a sale it did not cover every line of, the receipts' note ("[SC]" after each line it covered)
$lang["rpos_sales_special_on"] = "%1 discount";
$lang["rpos_sales_special_on_exempt"] = "%1 discount, VAT-exempt";
$lang["rpos_sales_special_off_category"] = "No %1 discount: its category %2 is marked not covered (Items > Categories).";
$lang["rpos_sales_special_off_item"] = "No %1 discount: this item is marked not covered (the item's form).";
$lang["rpos_sales_special_off_saved"] = "No %1 discount: it was not covered when it was sold.";
$lang["rpos_sales_special_summary"] = "The %1 discount is on %2 of %3 items; the others keep their price and VAT.";
$lang["rpos_sales_receipt_special_note"] = "[%1] = with the %1 discount; the other items at their own price, with VAT.";
// no branch to sell from (#154): refused, with who to ask and where it is set
$lang["rpos_sales_no_branch"] = "You have no branch to sell from yet, so the register can't open. Ask the owner to set your branch: Office > Employees > you > Permissions > the branch.";
$lang["rpos_sales_no_branch_open"] = "Open Employees";
