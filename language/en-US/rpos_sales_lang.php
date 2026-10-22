<?php
/*
 * radiance-pos's own cashier wording (keys RadOSPOS's sales_lang.php does not have, or had hard-coded in English:
 * the default receipt's Cashier / Item / Amount / TOTAL / Payment / CHANGE, DECISIONS.md Q21). Same keys, same
 * order, in language/tl-PH/rpos_sales_lang.php.
 */

$lang["rpos_sales_vat_exempt"] = "VAT-exempt sale (SC/PWD)";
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
$lang["rpos_sales_no_suspended"] = "There are no suspended sales.";
$lang["rpos_sales_discount_code_none"] = "None";
$lang["rpos_sales_discount_code_sc"] = "(SC) - Senior Citizen";
$lang["rpos_sales_discount_code_pwd"] = "(PWD) - Person with Disabilities";
$lang["rpos_sales_discount_code_hint"] = "SC and PWD customers get 20% off each item.";
$lang["rpos_sales_deleted_filter"] = "Deleted";
$lang["rpos_sales_customer_unknown"] = "Choose the customer from the list, or leave the box empty.";
$lang["rpos_sales_employee_unknown"] = "Choose the employee from the list.";
$lang["rpos_sales_receipt_qty"] = "Qty";
$lang["rpos_sales_receipt_vatable"] = "VATable sales";
$lang["rpos_sales_mail_not_set_up"] = "This shop has no email set up yet (Configuration > Setup & Conf > Email).";
