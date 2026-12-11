<?php
/*
 * radiance-pos's own cashier wording (keys sales_lang.php does not have, such as the default receipt's Cashier / Item /
 * Amount / TOTAL / Payment / CHANGE, DECISIONS.md Q21). Same keys, same order, in language/tl-PH/rpos_sales_lang.php.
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
$lang["rpos_sales_mail_not_set_up"] = "This shop has no email set up yet (Settings > Setup > Email).";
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
$lang["rpos_sales_tender_over"] = "Payments are more than 0 and, apart from cash, at most %1 (what is due).";
$lang["rpos_sales_tender_decimals"] = "A payment has at most %1 decimals, as the shop's money does.";
$lang["rpos_sales_feature_off"] = "%1 is off in this shop now, so it was taken off this sale. Check the sale and complete it again.";
$lang["rpos_sales_line_branch"] = "An item on this sale is from a branch you do not sell from. Remove it, or ask someone who sells there to complete the sale.";
$lang["rpos_sales_refund_over"] = "A refund is typed below 0 and is at most %1, what the goods coming back are worth.";

// the BIR machine this device is (#86, Configuration > Tax > Machines)
$lang["rpos_sales_machine"] = "Machine: %1";
$lang["rpos_sales_machine_ask"] = "Ask whoever has Settings in your shop to set this device as its BIR machine.";
$lang["rpos_sales_machine_none"] = "This device is not one of the shop's BIR machines: its sales take no machine invoice number.";
$lang["rpos_sales_machine_settings"] = "Set it in Settings > Tax";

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
// held sales are each cashier's own (#218): Resume of another cashier's held sale, refused
$lang["rpos_sales_held_not_yours"] = "This sale was put on hold by another cashier. Only that cashier, or the owner, can resume it.";
// and opened by its number anywhere else (#219: Return, its receipt, invoice and email, Daily Sales' Update), refused
$lang["rpos_sales_held_not_yours_open"] = "This sale was put on hold by another cashier. Only that cashier, or the owner, can open it.";
// owner, 2026-11-09: an item just made in Add item was never sold, so it is never returned (Sales::add)
$lang["rpos_sales_new_item_no_return"] = "A new item was never sold, so it can't be returned. Switch to Sale to sell it.";

// the Tiles view (#188; owner, 2026-10-31: "Item tiles to tap"): the items as tiles under "Find or scan"
$lang["rpos_sales_tiles_label"] = "Items to tap";
$lang["rpos_sales_tiles_categories"] = "Categories";
$lang["rpos_sales_tiles_best"] = "Best sellers";
$lang["rpos_sales_tiles_best_note"] = "Sold most at this branch in the last %1 days.";
$lang["rpos_sales_tiles_all"] = "All items";
$lang["rpos_sales_tiles_kits"] = "Kits";
$lang["rpos_sales_tiles_add"] = "Add %1";
$lang["rpos_sales_tiles_in_stock"] = "%1 in stock";
$lang["rpos_sales_tiles_out"] = "Out of stock";
$lang["rpos_sales_tiles_kit_one"] = "Kit · 1 item";
$lang["rpos_sales_tiles_kit_parts"] = "Kit · %1 items";
$lang["rpos_sales_tiles_more"] = "Show more (%1 left)";
$lang["rpos_sales_tiles_found"] = "%1 found for “%2”";
$lang["rpos_sales_tiles_clear"] = "Clear search";
$lang["rpos_sales_tiles_no_match_title"] = "Nothing matches “%1”";
$lang["rpos_sales_tiles_no_match"] = "Check the spelling, or type fewer letters. Typing a barcode or a receipt number? Press Enter to add it.";
$lang["rpos_sales_tiles_empty_tab_title"] = "No items here yet";
$lang["rpos_sales_tiles_empty_tab"] = "Pick another category, or type the item's name above.";
$lang["rpos_sales_tiles_none_title"] = "No items yet";
$lang["rpos_sales_tiles_none"] = "Add the shop's items and they show here as tiles to tap.";
$lang["rpos_sales_tiles_none_ask"] = "Ask the owner or a manager to add the shop's items in Items. Until then, a scanned barcode still works.";
$lang["rpos_sales_tiles_none_return"] = "Nothing to return yet: a return is for an item the shop has sold.";
$lang["rpos_sales_tiles_add_item"] = "Add an item";
$lang["rpos_sales_tiles_error_title"] = "The items didn't load";
$lang["rpos_sales_tiles_error"] = "Something went wrong on the way. Try again; you can still scan or type an item above.";
$lang["rpos_sales_tiles_offline_title"] = "You're offline";
$lang["rpos_sales_tiles_offline"] = "The tiles come back once the internet does. Check the Wi-Fi or data, then try again.";
$lang["rpos_sales_tiles_session_title"] = "You were signed out";
$lang["rpos_sales_tiles_session"] = "Your sign-in ended. Sign in again to keep selling.";
$lang["rpos_sales_tiles_retry"] = "Try again";
$lang["rpos_sales_tiles_signin"] = "Sign in again";
$lang["rpos_sales_tiles_ticket"] = "Items in this sale";
$lang["rpos_sales_more"] = "More";
