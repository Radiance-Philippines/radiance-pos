<?php

// radiance-pos Settings (modules/config). The first 13 are RadOSPOS's own config_ keys (its config_lang.php, newer than
// the copy in language/), the rest are radiance-pos's. Same keys, same order as tl-PH/rpos_config_lang.php.
$lang["config_sc_pwd_vat_exempt"] = "SC/PWD/Solo Parent Sales VAT-exempt";
$lang["config_sc_pwd_vat_exempt_tooltip"] = "When ticked, a sale to a customer marked SC, PWD or SP (Solo Parent) charges no VAT: each price loses the VAT inside it (P112.00 becomes P100.00) before the discount (20%, Solo Parent 10%), as the BIR rules for VAT-registered sellers. A sale to an NAAC customer keeps its VAT (RR 13-2020). Off: VAT is charged as before.";
$lang["config_business_min"] = "MIN (Machine Identification No.)";
$lang["config_business_sn"] = "Machine Serial No.";
$lang["config_business_tin"] = "Business TIN";
$lang["config_provider_accreditation"] = "Accreditation No.";
$lang["config_provider_address"] = "POS Provider Address";
$lang["config_provider_expire_date"] = "Accreditation Valid Until";
$lang["config_provider_issue_date"] = "Accreditation Date Issued";
$lang["config_provider_name"] = "POS Provider Name";
$lang["config_provider_ptu_no"] = "PTU No. (Permit to Use)";
$lang["config_provider_tin"] = "POS Provider TIN";
$lang["rpos_config_add_row"] = "Add another";
$lang["rpos_config_remove_row"] = "Remove";
$lang["rpos_config_required"] = "%s is a required field.";
$lang["rpos_config_number"] = "%s must be a number.";
$lang["rpos_config_number_range"] = "%1\$s must be a number from %2\$s to %3\$s.";
$lang["rpos_config_invalid_choice"] = "Choose one of the listed options for %s.";
$lang["rpos_config_too_long"] = "Use at most %s characters.";
$lang["rpos_config_reward_points_required"] = "The points percent of a reward is a required field.";
$lang["rpos_config_reward_points_number"] = "The points percent of a reward must be a number of 0 or more.";
$lang["rpos_config_stock_location_reserved"] = "A permission already has this name (for example: delete, change price). Choose another name.";
$lang["rpos_config_no_encryption_key"] = "The password was not saved: this shop's settings file has no ENCRYPTION_KEY.";
$lang["rpos_config_upload_too_big"] = "The image is larger than the allowed 1024 KB.";
$lang["rpos_config_upload_bad_type"] = "Only a GIF, JPG or PNG image can be the logo.";
$lang["rpos_config_upload_too_large"] = "The image is bigger than %s × %s pixels.";
$lang["rpos_config_upload_failed"] = "The image could not be saved. Try again.";
$lang["rpos_config_backup_unavailable"] = "A backup can be downloaded only from a shop's own database file.";
$lang["rpos_config_backup_failed"] = "The backup could not be made. Try again.";
$lang["rpos_config_password_saved"] = "A password is saved. Leave this blank to keep it.";
$lang["rpos_config_items_selected"] = "{0} items selected";
$lang["rpos_config_live"] = "Live notices and chat";
$lang["rpos_config_live_tooltip"] = "New notices and staff chat messages show at once, without reloading the page.";
$lang["rpos_config_chat_retention"] = "Chat retention (months)";
$lang["rpos_config_chat_retention_tooltip"] = "Chat messages and their pictures and files older than this are deleted every night (1 to 24 months).";
$lang["rpos_config_notice_update_months"] = "Keep Update notices (months)";
$lang["rpos_config_notice_update_months_help"] = "Update notices (stock changes, SRP changes, receivings) older than this are removed every night, with who they were for. Memos, warnings and system notices are never removed. 1 to 24 months.";
$lang["rpos_config_order_lead_days"] = "Order lead time (days)";
$lang["rpos_config_order_cover_days"] = "Order days of cover";
$lang["rpos_config_company_invalid"] = "Type the shop's name in letters.";
$lang["rpos_config_address_invalid"] = "Type the full address, e.g. 123 Rizal St., Brgy. San Roque, Antipolo City.";
$lang["rpos_config_phone_invalid"] = "Type a Philippine number, e.g. 0917 123 4567 or (02) 8123 4567; more than one with \" / \".";
