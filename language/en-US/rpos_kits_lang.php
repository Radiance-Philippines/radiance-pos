<?php
// Kits v2 (#256; owner, 2026-11-08, option A of radiance-pos-apps docs/KITS-REDESIGN.md): the conversion report
// (modules/item_kits/lib/Kit_report, item_kits/report), its reasons (core/Pos/KitMap) and the price rule's words
// (core/Pos/Kit). The same keys in the same order as tl-PH/rpos_kits_lang.php.
$lang["rpos_kits_report_open"] = "Kits v2 report";
$lang["rpos_kits_report_title"] = "Kits v2: what each kit will cost";
$lang["rpos_kits_report_lead"] = "Before Kits v2 is turned on for this shop: each kit as it is today, what the list and the register charge for one kit, and what it will cost. Nothing changes until Radiance turns Kits v2 on for this shop.";
$lang["rpos_kits_report_switch_off"] = "Kits v2 is off in this shop: kits ring as before.";
$lang["rpos_kits_report_switch_on"] = "Kits v2 is on in this shop.";
$lang["rpos_kits_report_counts"] = "%1 kits: %2 the same, %3 change price, %4 need their price checked, %5 won't ring until fixed.";
$lang["rpos_kits_report_made"] = "Worked out %1, at today's prices.";
$lang["rpos_kits_report_none"] = "This shop has no kits.";
$lang["rpos_kits_report_kit"] = "Kit";
$lang["rpos_kits_report_today"] = "Today";
$lang["rpos_kits_report_list"] = "List and label";
$lang["rpos_kits_report_register"] = "Register charges";
$lang["rpos_kits_report_new"] = "With Kits v2";
$lang["rpos_kits_report_change"] = "Change";
$lang["rpos_kits_report_why"] = "Why";
$lang["rpos_kits_report_items_price"] = "its items' prices";
$lang["rpos_kits_report_own_price"] = "its own price";
$lang["rpos_kits_report_check"] = "Check this price";
$lang["rpos_kits_report_not_rung"] = "Won't ring until fixed";
$lang["rpos_kits_report_under"] = "%1 less: the centavos can't be shared evenly";
$lang["rpos_kits_report_deleted"] = "deleted";
$lang["rpos_kits_report_kit_item"] = "Kit item";
$lang["rpos_kits_report_kit_items_title"] = "Old kit items (item type Kit)";
$lang["rpos_kits_report_kit_items_lead"] = "They stay ordinary items. A new item can't be a Kit any more. Archive one if the shop doesn't sell it on its own.";
$lang["rpos_kits_report_kit_items_used"] = "In %1 kits";
$lang["rpos_kits_why_same"] = "Same money: the percent stays on every item.";
$lang["rpos_kits_why_amount_once"] = "The amount off is taken once per kit, as the list and the label show.";
$lang["rpos_kits_why_kit_item_kept"] = "Its kit item becomes one more item of the kit, at its price.";
$lang["rpos_kits_why_kit_item_free"] = "Its kit item at ₱0.00 is left out: it only printed a ₱0.00 line.";
$lang["rpos_kits_why_kit_item_deleted"] = "Its kit item was deleted.";
$lang["rpos_kits_why_own_from_kit_item"] = "Its own price: what the register charged for its kit item.";
$lang["rpos_kits_why_was_free"] = "The register rang it at ₱0.00: now its items' prices less its discount. Check this price.";
$lang["rpos_kits_why_own_from_list"] = "Its own price: the list's and the label's price.";
$lang["rpos_kits_why_own_capped"] = "The list's price was more than its items: kept at its items' total.";
$lang["rpos_kits_why_print"] = "The receipt now prints the kit, then all its items.";
$lang["rpos_kits_why_deleted_item"] = "One of its items is deleted: fix the kit before it can be rung.";
$lang["rpos_kits_rule_unknown"] = "This kit's price rule isn't one Kits v2 knows.";
$lang["rpos_kits_no_items"] = "This kit has no items.";
$lang["rpos_kits_whole_kits"] = "Kits are rung whole.";
$lang["rpos_kits_item_quantity"] = "Each item needs a quantity above 0 and a price of 0 or more.";
$lang["rpos_kits_percent_range"] = "The percent off is from 0 to 100.";
$lang["rpos_kits_price_needed"] = "Type the kit's price.";
$lang["rpos_kits_price_above_items"] = "The kit costs more than its items.";
$lang["rpos_kits_off_above_items"] = "The amount off is more than its items.";
