<?php
/* radiance-pos's own wording for modules/home (the top bar's Profile, My Remittance and Notice board), modules/notices
 * (the base lines are in radiance_lang.php, notices_lang.php, employees_lang.php and common_lang.php). The first
 * two are lines that employees_lang.php and radiance_lang.php do not have yet. Same keys, same order in tl-PH. */

$lang["rpos_home_mismatch_error"] = "You can only change your own account.";
$lang["rpos_home_notice_show_more"] = "Show more (%1 more)";
$lang["rpos_home_too_long"] = "%s is too long (%s characters at most).";
$lang["rpos_home_text_too_long"] = "%s is too long.";
$lang["rpos_home_notice_all"] = "All";
$lang["rpos_home_notice_target_employees"] = "Target Employees";
$lang["rpos_home_nothing_selected"] = "Nothing selected";
$lang["rpos_home_notice_not_employee"] = "Choose the employees from the list.";
$lang["rpos_home_notice_not_your_location"] = "Choose a location from the list.";
$lang["rpos_home_notices_successful_adding"] = "You have successfully added";
$lang["rpos_home_notices_error_adding_updating"] = "The notice could not be saved:";
$lang["rpos_home_notices_none_selected"] = "You have not selected any notice(s) to delete.";
$lang["rpos_home_notices_cannot_be_deleted"] = "The selected notice(s) could not be deleted.";
$lang["rpos_home_notice_acknowledged"] = "Notice acknowledged successfully.";
$lang["rpos_home_notice_acknowledge_failed"] = "Failed to acknowledge the notice.";
$lang["rpos_home_notice_acknowledge_not_possible"] = "Acknowledgement not possible for this notice.";
$lang["rpos_home_notice_not_yours"] = "This notice is not addressed to you.";

// the Home page's "Today" panels (owner, 2026-10-24)
$lang["rpos_home_today"] = "Today";
$lang["rpos_home_my_sales"] = "My sales today";
$lang["rpos_home_sales_count"] = "%1 transactions";
$lang["rpos_home_sales_count_one"] = "1 transaction";
$lang["rpos_home_no_sales"] = "No sales yet today.";
$lang["rpos_home_open_remittance"] = "Open My Remittance";
$lang["rpos_home_notices"] = "Notices";
$lang["rpos_home_open_board"] = "Open the notice board";
$lang["rpos_home_low_stock"] = "Low stock";
$lang["rpos_home_low_stock_none"] = "No item is at or below its reorder level.";
$lang["rpos_home_more_items"] = "and %1 more";
$lang["rpos_home_see_report"] = "See the report";
$lang["rpos_home_start_order"] = "Start an order";
$lang["rpos_home_expiring"] = "Expiring soon";
$lang["rpos_home_expiring_none"] = "Nothing in stock expires in the next 60 days.";
$lang["rpos_home_expired"] = "Expired";
$lang["rpos_home_panel_failed"] = "This could not be loaded.";
$lang["rpos_home_sales_week"] = "Shop sales, last 7 days";
$lang["rpos_home_week_none"] = "No sales in the last 7 days.";
$lang["rpos_home_weekdays"] = "Sun,Mon,Tue,Wed,Thu,Fri,Sat";
$lang["rpos_home_top_items"] = "Best sellers, last 7 days";
$lang["rpos_home_top_none"] = "No items sold in the last 7 days.";
$lang["rpos_home_sold"] = "%1 sold";
$lang["rpos_home_shop_today"] = "Shop sales today";
$lang["rpos_home_shop_no_sales"] = "No sales yet today.";
// the own week of a person who sees only their own sales (#96)
$lang["rpos_home_my_week"] = "My sales, last 7 days";
$lang["rpos_home_my_week_none"] = "You have no sales in the last 7 days.";

// the notice board's inventory, SRP and receiving cards (owner, 2026-10-24, #61)
$lang["rpos_home_notice_before"] = "Before";
$lang["rpos_home_notice_after"] = "After";
$lang["rpos_home_notice_comment"] = "Comment";
$lang["rpos_home_notice_show_all"] = "Show all %1 items";
$lang["rpos_home_notice_stock"] = "stock %1";
$lang["rpos_home_notice_acknowledged_by"] = "Acknowledged by %1";
$lang["rpos_home_notice_by"] = "Made by %1";
$lang["rpos_home_notice_change"] = "Change";
$lang["rpos_home_notice_location"] = "Location";
$lang["rpos_home_notice_received_label"] = "Received";
$lang["rpos_home_notice_item_gone"] = "No longer in Items";

// Update notices are kept for the months set in Settings > General; a notice to picked people is a chat message now
// (owner, 2026-10-25, #107)
$lang["rpos_home_notice_update_keep"] = "Update notices are kept for %1 months, then removed. Memos, warnings and system notices stay.";
$lang["rpos_home_notice_chat_hint"] = "To tell only some people, send them a message in Chat.";
$lang["rpos_home_notice_use_chat"] = "A notice to people picked by name is no longer made here. Send them a message in Chat.";

// the Home tile of the Operations heatmap (#112)
$lang["rpos_home_operations"] = "When the shop sells";
$lang["rpos_home_operations_period"] = "last 90 days";
$lang["rpos_home_operations_suggest"] = "Suggested hours";
$lang["rpos_home_operations_none"] = "No sales in the last 90 days.";
$lang["rpos_home_operations_few"] = "Not enough history yet for suggested hours.";
$lang["rpos_home_operations_busiest"] = "Busiest: %1, %2 transactions a day on average";
$lang["rpos_home_operations_fewer"] = "Fewer";
$lang["rpos_home_operations_more"] = "More";
$lang["rpos_home_operations_grid"] = "Transactions by day of the week and hour, last 90 days: opens the Operations heatmap";
$lang["rpos_home_operations_cell"] = "%1 %2: %3 transactions a day on average";
$lang["rpos_home_operations_open"] = "See the heatmap";
// the owner's setup checklist on Home (#158, Home_checklist)
$lang["rpos_home_check_title"] = "Sinag's setup list";
$lang["rpos_home_check_lead"] = "A few things the shop still needs. Each one goes away once it is done.";
$lang["rpos_home_check_items_supplier"] = "Items with no supplier: %1. Orders to suppliers and the late stock-in check need one.";
$lang["rpos_home_check_items_supplier_go"] = "Open Items";
$lang["rpos_home_check_suppliers_email"] = "Suppliers with no email: %1. An order can't be emailed to them.";
$lang["rpos_home_check_suppliers_email_go"] = "Open Suppliers";
$lang["rpos_home_check_bir_device"] = "This PC isn't one of the shop's BIR machines: its sales print no BIR invoice number.";
$lang["rpos_home_check_bir_device_go"] = "Set this PC";
$lang["rpos_home_check_special_discounts"] = "Check which categories the SC, PWD, NAAC and Solo Parent discounts cover: until then every category is.";
$lang["rpos_home_check_special_discounts_go"] = "Open Special discounts";
$lang["rpos_home_check_expense_category"] = "There is no expense category yet: an expense needs one.";
$lang["rpos_home_check_expense_category_go"] = "Add a category";
$lang["rpos_home_check_expenses_due"] = "Recurring expenses are due: record each with the real amount, or skip it.";
$lang["rpos_home_check_expenses_due_go"] = "Open Expenses";
$lang["rpos_home_check_no_branch"] = "People who may sell but have no branch: %1. The register won't open for them.";
$lang["rpos_home_check_no_branch_go"] = "Open Employees";
// Home's "For you" band (#179): Sinag's setup list as a small card, the promos one may put away for a while
$lang["rpos_home_for_you"] = "For you";
$lang["rpos_home_check_left_one"] = "1 thing left";
$lang["rpos_home_check_left"] = "%1 things left";
$lang["rpos_home_check_show"] = "See what's left";
$lang["rpos_home_check_close"] = "Close";
$lang["rpos_home_hide"] = "Hide for now";
$lang["rpos_home_hide_title"] = "Hide this for 30 days, only for you";
$lang["rpos_home_hidden_training"] = "Hidden for 30 days. The free training is still in Office.";
$lang["rpos_home_hidden_refer"] = "Hidden for 30 days. Refer & earn is still in your profile (your name at the top) and in Help.";
$lang["rpos_home_hide_failed"] = "It could not be hidden. Please try again.";
// a person's own Sales register view, in their Profile (#188; owner: "the list / tiles is on the user profile")
$lang["rpos_home_register_view"] = "Sales register view";
$lang["rpos_home_register_shop"] = "Shop's default (%1)";
$lang["rpos_home_register_list"] = "List";
$lang["rpos_home_register_tiles"] = "Tiles";
$lang["rpos_home_register_hint"] = "Only for you. Tiles: tap the items. List: find or scan them. The shop's default is set in Settings.";
$lang["rpos_home_register_saved"] = "Saved. Your Sales register view: %1.";
$lang["rpos_home_register_failed"] = "Your view couldn't be saved. Please try again.";
$lang["rpos_home_notice_go"] = "Open %1";
$lang["rpos_home_notice_go_draft"] = "Open the DR";
$lang["rpos_home_notice_go_receiving"] = "Open the receiving";
$lang["rpos_home_notice_go_item"] = "Open the item";
$lang["rpos_home_notice_go_owner_only"] = "Only the owner or an admin (the Employees permission) can open %1.";
