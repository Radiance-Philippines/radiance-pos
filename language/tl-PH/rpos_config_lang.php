<?php

// radiance-pos Settings (modules/config). The first 13 are RadOSPOS's own config_ keys (its config_lang.php, newer than
// the copy in language/), the rest are radiance-pos's. Same keys, same order as en-US/rpos_config_lang.php.
$lang["config_sc_pwd_vat_exempt"] = "Walang VAT ang benta sa SC/PWD/Solo Parent";
$lang["config_sc_pwd_vat_exempt_tooltip"] = "Kapag naka-check, walang VAT ang benta sa customer na SC, PWD o SP (Solo Parent): inaalis muna ang VAT sa presyo (P112.00 ay nagiging P100.00) bago ibawas ang discount (20%, Solo Parent 10%), ayon sa patakaran ng BIR para sa VAT-registered. May VAT pa rin ang benta sa customer na NAAC (RR 13-2020). Kapag hindi: may VAT gaya ng dati.";
$lang["config_business_min"] = "MIN (Machine Identification No.)";
$lang["config_business_sn"] = "Serial No. ng makina";
$lang["config_business_tin"] = "TIN ng negosyo";
$lang["config_provider_accreditation"] = "Accreditation No.";
$lang["config_provider_address"] = "Address ng POS provider";
$lang["config_provider_expire_date"] = "Valid hanggang (accreditation)";
$lang["config_provider_issue_date"] = "Petsa ng accreditation";
$lang["config_provider_name"] = "Pangalan ng POS provider";
$lang["config_provider_ptu_no"] = "PTU No. (Permit to Use)";
$lang["config_provider_tin"] = "TIN ng POS provider";
$lang["rpos_config_add_row"] = "Magdagdag ng isa pa";
$lang["rpos_config_remove_row"] = "Alisin";
$lang["rpos_config_required"] = "Kailangang ilagay ang %s.";
$lang["rpos_config_number"] = "Dapat numero ang %s.";
$lang["rpos_config_number_range"] = "Dapat numero mula %2\$s hanggang %3\$s ang %1\$s.";
$lang["rpos_config_invalid_choice"] = "Pumili ng isa sa mga nakalista para sa %s.";
$lang["rpos_config_too_long"] = "Hanggang %s na character lang ang pwede.";
$lang["rpos_config_reward_points_required"] = "Kailangang ilagay ang porsyento ng points ng reward.";
$lang["rpos_config_reward_points_number"] = "Dapat numero na 0 pataas ang porsyento ng points ng reward.";
$lang["rpos_config_stock_location_reserved"] = "May permission nang ganitong pangalan (halimbawa: delete, change price). Pumili ng ibang pangalan.";
$lang["rpos_config_no_encryption_key"] = "Hindi na-save ang password: walang ENCRYPTION_KEY ang settings file ng shop.";
$lang["rpos_config_upload_too_big"] = "Lampas sa pinapayagang 1024 KB ang larawan.";
$lang["rpos_config_upload_bad_type"] = "GIF, JPG o PNG lang ang pwedeng gawing logo.";
$lang["rpos_config_upload_too_large"] = "Mas malaki sa %s × %s pixel ang larawan.";
$lang["rpos_config_upload_failed"] = "Hindi na-save ang larawan. Subukan ulit.";
$lang["rpos_config_backup_unavailable"] = "Makaka-download lang ng backup mula sa sariling database file ng shop.";
$lang["rpos_config_backup_failed"] = "Hindi nagawa ang backup. Subukan ulit.";
$lang["rpos_config_password_saved"] = "May naka-save nang password. Iwanang blangko para hindi ito mapalitan.";
$lang["rpos_config_items_selected"] = "{0} ang napili";
$lang["rpos_config_live"] = "Live na anunsyo at chat";
$lang["rpos_config_live_tooltip"] = "Agad lumalabas ang bagong anunsyo at mensahe sa chat, kahit hindi i-reload ang page.";
$lang["rpos_config_chat_retention"] = "Tagal ng chat (buwan)";
$lang["rpos_config_chat_retention_tooltip"] = "Binubura gabi-gabi ang mga mensahe sa chat, pati larawan at file, na mas luma pa rito (1 hanggang 24 na buwan).";
$lang["rpos_config_notice_update_months"] = "Tagal ng Update na anunsyo (buwan)";
$lang["rpos_config_notice_update_months_help"] = "Binubura gabi-gabi ang mga Update na anunsyo (pagbabago ng stock at SRP, mga natanggap) na mas luma pa rito, pati kung para kanino ang mga ito. Hindi kailanman binubura ang mga memo, babala at System na anunsyo. 1 hanggang 24 na buwan.";
$lang["rpos_config_order_lead_days"] = "Lead time ng order (araw)";
$lang["rpos_config_order_cover_days"] = "Araw na sakop ng order";
$lang["rpos_config_company_invalid"] = "Ilagay ang pangalan ng shop sa mga titik.";
$lang["rpos_config_address_invalid"] = "Ilagay ang buong address, hal. 123 Rizal St., Brgy. San Roque, Antipolo City.";
$lang["rpos_config_phone_invalid"] = "Ilagay ang numero sa Pilipinas, hal. 0917 123 4567 o (02) 8123 4567; higit sa isa, may \" / \".";
