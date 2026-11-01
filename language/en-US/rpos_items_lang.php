<?php
/* radiance-pos's own wording for modules/items (the base lines are in items_lang.php). Same keys, same order
   in tl-PH. */

$lang["rpos_items_image_dimensions"] = "The image is larger than %s x %s pixels.";
$lang["rpos_items_image_too_large"] = "The image is larger than %s KB.";
$lang["rpos_items_image_type"] = "The image must be one of: %s.";
$lang["rpos_items_image_upload_failed"] = "The image could not be uploaded.";
$lang["rpos_items_location_not_allowed"] = "Choose one of your stock locations.";
$lang["rpos_items_select_to_delete"] = "Select the items to delete first.";
$lang["rpos_items_text_too_long"] = "%s is too long (255 characters at most).";
$lang["rpos_items_stock_note"] = "Stock changes only through Receiving or %1 (the pin button in the Items list).";
$lang["rpos_items_qty_less"] = "One fewer";
$lang["rpos_items_qty_more"] = "One more";
$lang["rpos_items_new_total"] = "New total quantity: %1";
// why stock is cut or added by hand (#199): Update stock's reason; the stock move keeps the English label
$lang["rpos_items_reason"] = "Reason";
$lang["rpos_items_reason_pick"] = "Pick a reason";
$lang["rpos_items_reason_help"] = "Kept with the change, for the owner's checks. Remarks are optional, except for Other.";
$lang["rpos_items_reason_out"] = "Taking stock out (−)";
$lang["rpos_items_reason_in"] = "Adding stock (+)";
$lang["rpos_items_reason_either"] = "Either way";
$lang["rpos_items_reason_lacking"] = "Lacking (count short)";
$lang["rpos_items_reason_over"] = "Over (count surplus)";
$lang["rpos_items_reason_expired"] = "Expired / damaged";
$lang["rpos_items_reason_transfer"] = "Transfer / pull-out";
$lang["rpos_items_reason_wrong_entry"] = "Wrong entry";
$lang["rpos_items_reason_switch"] = "Switch (one item for another)";
$lang["rpos_items_reason_staff"] = "Charged to staff";
$lang["rpos_items_reason_supplier"] = "Returned to supplier";
$lang["rpos_items_reason_other"] = "Other (write what happened)";
$lang["rpos_items_reason_required"] = "Pick the reason for this change.";
$lang["rpos_items_reason_note_required"] = "Other: write what happened in Remarks.";
$lang["rpos_items_reason_note_too_long"] = "Remarks are too long (255 characters at most).";
$lang["rpos_items_reason_cut_only"] = "That reason takes stock out: put a minus (−) before the amount, or pick another reason.";
$lang["rpos_items_reason_add_only"] = "Over adds stock: take the minus (−) off the amount, or pick another reason.";

// which goods the special discounts cover (#99): Items > Categories, the item form, Bulk Edit
$lang["rpos_items_categories"] = "Categories";
$lang["rpos_items_cover_title"] = "Categories and the special discounts";
$lang["rpos_items_cover_intro"] = "Senior citizens (SC), persons with disability (PWD), national athletes and coaches (NAAC) and solo parents get their discount, and but for NAAC the VAT exemption, only on what the law covers. Every category starts covered, as every sale was rung before. Switch a code off where a category's items are not covered: that buyer then pays their full price with VAT, and the BIR books count them as ordinary sales. An item can differ from its category in its own form.";
$lang["rpos_items_cover_back"] = "Items";
$lang["rpos_items_cover_not_ready"] = "This shop's file is not up to date yet (tools/migrate.php, migration 0015): the special discounts cover every item until it is.";
$lang["rpos_items_cover_law_title"] = "What the law covers";
$lang["rpos_items_cover_code_sc"] = "Senior Citizen (SC)";
$lang["rpos_items_cover_code_pwd"] = "Person with Disability (PWD)";
$lang["rpos_items_cover_code_naac"] = "National Athletes and Coaches (NAAC)";
$lang["rpos_items_cover_code_sp"] = "Solo Parent (SP)";
$lang["rpos_items_cover_law_sc"] = "Medicines, with or without a prescription, and vaccines; medical supplies such as eyeglasses, hearing aids, dentures, walkers, wheelchairs, canes and adult diapers; vitamins only when prescribed for the senior. Not food. 20% (RA 9994, RR 7-2010).";
$lang["rpos_items_cover_law_pwd"] = "At a drugstore, generic and branded medicines only. 20% (RA 10754, RR 5-2017).";
$lang["rpos_items_cover_law_naac"] = "Medicines, vaccines, and vitamins a doctor prescribed. 20% (RA 10699, RR 13-2020).";
$lang["rpos_items_cover_law_sp"] = "For a child 6 or under: baby's milk, food and micronutrient supplements, diapers, and medicines and vaccines prescribed for the child. 10% (RA 11861, RR 1-2023).";
$lang["rpos_items_cover_vat_exempt"] = "VAT-exempt";
$lang["rpos_items_cover_vat_kept"] = "VAT stays";
$lang["rpos_items_cover_filter"] = "Find a category";
$lang["rpos_items_cover_count"] = "%1 categories";
$lang["rpos_items_cover_empty"] = "No items yet: their categories show here.";
$lang["rpos_items_cover_category"] = "Category";
$lang["rpos_items_cover_items"] = "Items";
$lang["rpos_items_cover_all"] = "Cover all";
$lang["rpos_items_cover_none"] = "Cover none";
$lang["rpos_items_cover_no_match"] = "No category has that name.";
$lang["rpos_items_cover_no_category"] = "(no category)";
$lang["rpos_items_cover_review"] = "Not medicine? Review";
$lang["rpos_items_cover_review_why"] = "Its name does not look like medicine, and %1 still cover it. Switch off the codes the law does not cover, or press Cover all to keep it covered.";
$lang["rpos_items_cover_own"] = "%1 with their own marks";
$lang["rpos_items_cover_on"] = "%1: %2 is covered. Switch off";
$lang["rpos_items_cover_off"] = "%1: %2 is not covered. Switch on";
$lang["rpos_items_cover_yes"] = "Covered";
$lang["rpos_items_cover_no"] = "Not covered";
$lang["rpos_items_cover_saved"] = "%1: special discounts saved.";
$lang["rpos_items_cover_not_saved"] = "Nothing was saved: that category or code is not known.";
$lang["rpos_items_cover_heading"] = "Special discounts";
$lang["rpos_items_cover_follow"] = "Same as its category (%1): %2";
$lang["rpos_items_cover_nobody"] = "none";
$lang["rpos_items_cover_own_choice"] = "Its own:";
$lang["rpos_items_cover_help"] = "Which SC, PWD, NAAC and Solo Parent buyers get their discount, and the VAT exemption, on this item. The law covers medicines; a buyer pays an item it does not cover (food, toiletries) at its full price with VAT.";
$lang["rpos_items_cover_more"] = "What the law covers";
$lang["rpos_items_cover_bulk_follow"] = "Same as their category";
$lang["rpos_items_cover_bulk_own"] = "Their own:";
// the owner says the special discounts are right as they are (#158: Home's setup list)
$lang["rpos_items_cover_reviewed"] = "These are right";
$lang["rpos_items_cover_reviewed_done"] = "Checked %1: Home stops asking.";
// a new item's next steps, in its toast (#159)
$lang["rpos_items_next_receive"] = "Receive its stock";
$lang["rpos_items_next_label"] = "Print its label";
