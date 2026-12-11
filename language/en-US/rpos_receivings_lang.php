<?php
/*
 * radiance-pos's own receivings wording (keys receivings_lang.php does not have, such as the "[29 in stock]" under
 * an item). Same keys, same order, in language/tl-PH/rpos_receivings_lang.php.
 */

$lang["rpos_receivings_stock_in"] = "[%1 in %2]";
$lang["rpos_receivings_too_long"] = "%1 is too long (%2 characters at most).";
$lang["rpos_receivings_line_branch"] = "A line is at a location you do not receive at (a receipt from another location). Remove it, or ask someone who receives there to finish.";
$lang["rpos_receivings_line_too_long"] = "The description of %1 is too long (%2 characters at most). Shorten it, then finish again.";
$lang["rpos_receivings_needs_sqlite"] = "Receivings work on the shop's own SQLite file. This shop is still read from MySQL.";
$lang["rpos_receivings_no_location"] = "You may not receive stock at any location.";
$lang["rpos_receivings_busy"] = "Another receiving or sale is being saved. Try again in a moment.";
$lang["rpos_receivings_not_found"] = "There is no receiving with that number.";
$lang["rpos_receivings_supplier_unknown"] = "Choose the supplier from the list, or leave the box empty.";
$lang["rpos_receivings_employee_unknown"] = "Choose the employee from the list.";
// the Edit dialog's date, more than 24 hours after the receiving was made (#199)
$lang["rpos_receivings_date_locked"] = "Locked: this receiving was made more than 24 hours ago, so only the owner or an admin can change its date.";
$lang["rpos_receivings_date_late"] = "This receiving was made more than 24 hours ago. You can still change its date as the owner or an admin: the activity log keeps the date before and after. Its stock keeps the time it came in.";
$lang["rpos_receivings_date_locked_refused"] = "Nothing was saved: this receiving was made more than 24 hours ago, so only the owner or an admin can change its date. Put the date back, or ask them to change it.";
$lang["rpos_receivings_qty_less"] = "One fewer";
$lang["rpos_receivings_qty_more"] = "One more";
// the next step after a receiving (#159): its DR into Supplier papers
