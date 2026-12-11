<?php
/*
 * Ang sariling salita ng kahera sa radiance-pos (mga key na wala sa sales_lang.php, gaya ng mga nasa resibo). Pareho
 * ang mga key at ang ayos sa language/en-US/rpos_sales_lang.php.
 */

$lang["rpos_sales_vat_exempt"] = "VAT-exempt na benta (SC/PWD/Solo Parent)";
$lang["rpos_sales_stock_in"] = "[%1 sa %2]";
$lang["rpos_sales_receipt_cashier"] = "Kahera";
$lang["rpos_sales_receipt_item"] = "Item";
$lang["rpos_sales_receipt_amount"] = "Halaga";
$lang["rpos_sales_receipt_total"] = "SUMATOTAL:";
$lang["rpos_sales_receipt_items"] = "%1 item";
$lang["rpos_sales_receipt_payment"] = "Bayad (%1)";
$lang["rpos_sales_receipt_change"] = "SUKLI";
$lang["rpos_sales_receipt_not_found"] = "Walang benta na may ganyang numero.";
$lang["rpos_sales_needs_sqlite"] = "Gumagana ang kahera sa sariling SQLite file ng shop. Sa MySQL pa binabasa ang shop na ito.";
$lang["rpos_sales_busy"] = "May ibang kahera na nagse-save ng benta. Subukan ulit maya-maya.";
$lang["rpos_sales_deleted_filter"] = "Na-void";
$lang["rpos_sales_own_only"] = "Benta mo lang: %1";
$lang["rpos_sales_own_only_help"] = "Ang sarili mong benta lang ang nakikita mo. Para makita ang benta ng lahat, kailangan ang permission na Makita ang benta ng buong tindahan (Mga tauhan > Mga permission > Mga report).";
$lang["rpos_sales_customer_unknown"] = "Piliin ang customer sa listahan, o iwanang blangko.";
$lang["rpos_sales_employee_unknown"] = "Piliin ang tauhan sa listahan.";
$lang["rpos_sales_receipt_qty"] = "Dami";
$lang["rpos_sales_receipt_vatable"] = "Benta na may VAT";
$lang["rpos_sales_mail_not_set_up"] = "Wala pang email na naka-set up ang shop na ito (Mga setting > Setup at settings > Email).";
$lang["rpos_sales_qty_less"] = "Bawasan ng isa";
$lang["rpos_sales_qty_more"] = "Dagdagan ng isa";

// the special-discount buyer: SC, PWD, NAAC, Solo Parent (owner, 2026-10-25: "do all that", #85); the ID's own name
// ("SC ID No.", "PNSTM ID No.") and "TIN" are BIR's wording, in English in both languages (core/Pos/DiscountBuyer)
$lang["rpos_sales_buyer_hint"] = "Ibinibigay lang ang %1 discount kapag nakita ang ID: ilagay ang numero nito bago tapusin ang benta.";
$lang["rpos_sales_buyer_name"] = "Pangalan";
$lang["rpos_sales_buyer_child"] = "Pangalan ng anak (6 na taong gulang pababa)";
$lang["rpos_sales_buyer_child_birth"] = "Petsa ng kapanganakan ng anak";
$lang["rpos_sales_buyer_id_required"] = "Ilagay muna ang %1 ng mamimili: ibinibigay lang ang discount kapag nakita ang ID.";
$lang["rpos_sales_buyer_heading"] = "Binigyan ng %1 discount";

// the customer email (owner, 2026-10-25: "make it more beaiutiful", #79)
$lang["rpos_sales_email_receipt_subject"] = "Ang iyong resibo mula sa %1 · %2 · %3";
$lang["rpos_sales_email_document_subject"] = "%1 %2 mula sa %3 · %4";
$lang["rpos_sales_email_receipt_hello"] = "Hi %1, salamat sa iyong pagbili! Narito ang iyong resibo.";
$lang["rpos_sales_email_receipt_thanks"] = "Salamat sa iyong pagbili! Narito ang iyong resibo.";
$lang["rpos_sales_email_document_hello"] = "Hi %1, narito ang iyong %2 mula sa %3.";
// who served the customer, not "Employee" (owner, 2026-10-25: "lets not use the term employee here." -> "how about Representative ?", "Sales Representative???")
$lang["rpos_sales_email_rep"] = "Kinatawan sa Benta";
$lang["rpos_sales_email_sent_by"] = "Ipinadala ng %1 sa pamamagitan ng Radiance POS";
$lang["rpos_sales_email_preview_button"] = "Silipin ang email";
$lang["rpos_sales_email_preview"] = "Silip lang: hindi naipadala ang email na ito";
$lang["rpos_sales_email_preview_to"] = "Ipapadala ito sa %1";
$lang["rpos_sales_email_preview_subject"] = "Paksa: %1";
$lang["rpos_sales_withholding_over"] = "Bahagi ng babayaran ang Withholding Tax: higit sa 0 at hanggang %1 lang.";
$lang["rpos_sales_tender_over"] = "Higit sa 0 ang bayad, at maliban sa cash, hanggang %1 lang (ang babayaran).";
$lang["rpos_sales_tender_decimals"] = "Hanggang %1 na decimal lang po ang bayad, gaya ng pera ng shop.";
$lang["rpos_sales_feature_off"] = "Naka-off na po ang %1 sa shop na ito, kaya tinanggal ito sa benta. Tingnan ang benta at i-complete ulit.";
$lang["rpos_sales_line_branch"] = "May item sa benta na ito na galing sa branch na hindi mo hawak. Alisin ito, o ipa-complete sa may hawak ng branch na iyon.";
$lang["rpos_sales_refund_over"] = "Isinusulat ang refund na mas mababa sa 0, at hanggang %1 lang, ang halaga ng ibinabalik.";

// the BIR machine this device is (#86, Configuration > Tax > Machines)
$lang["rpos_sales_machine"] = "Makina: %1";
$lang["rpos_sales_machine_ask"] = "Ipaayos ito sa may access sa Mga setting ng shop ninyo: itakda ang device na ito bilang BIR machine nito.";
$lang["rpos_sales_machine_none"] = "Hindi isa sa mga BIR machine ng shop ang device na ito: walang machine invoice number ang mga benta rito.";
$lang["rpos_sales_machine_settings"] = "Itakda sa Mga setting > Buwis";

// kung aling linya ang sakop ng special discount (#99, Mga Item > Mga Kategorya at ang form ng item)
$lang["rpos_sales_special_on"] = "May %1 discount";
$lang["rpos_sales_special_on_exempt"] = "May %1 discount, walang VAT";
$lang["rpos_sales_special_off_category"] = "Walang %1 discount: minarkahang hindi sakop ang Kategorya nitong %2 (Mga Item > Mga Kategorya).";
$lang["rpos_sales_special_off_item"] = "Walang %1 discount: minarkahang hindi sakop ang item na ito (sa form ng item).";
$lang["rpos_sales_special_off_saved"] = "Walang %1 discount: hindi ito sakop noong naibenta.";
$lang["rpos_sales_special_summary"] = "May %1 discount ang %2 sa %3 item; ang iba ay nasa sariling presyo at may VAT.";
$lang["rpos_sales_receipt_special_note"] = "[%1] = may %1 discount; ang ibang item ay nasa sariling presyo, may VAT.";
// no branch to sell from (#154): refused, with who to ask and where it is set
$lang["rpos_sales_no_branch"] = "Wala ka pang branch na pagbebentahan, kaya hindi mabubuksan ang Kahera. Hilingin sa may-ari na itakda ang branch mo: Opisina > Mga tauhan > ikaw > Mga permission > ang branch.";
$lang["rpos_sales_no_branch_open"] = "Buksan ang Mga tauhan";
// held sales are each cashier's own (#218): Resume of another cashier's held sale, refused
$lang["rpos_sales_held_not_yours"] = "Naka-hold ang bentang ito ng ibang kahera. Siya lang, o ang may-ari, ang pwedeng magtuloy nito.";
// and opened by its number anywhere else (#219: Return, its receipt, invoice and email, Daily Sales' Update), refused
$lang["rpos_sales_held_not_yours_open"] = "Naka-hold ang bentang ito ng ibang kahera. Siya lang, o ang may-ari, ang pwedeng magbukas nito.";
// owner, 2026-11-09: hindi pa naibebenta ang item na kagagawa lang sa Bagong item, kaya hindi ito ini-return (Sales::add)
$lang["rpos_sales_new_item_no_return"] = "Hindi pa naibebenta ang bagong item, kaya hindi ito mai-return. Lumipat sa Benta para ibenta ito.";

// ang Tiles view (#188; owner, 2026-10-31: "Item tiles to tap"): ang mga item bilang tile sa ilalim ng "Hanapin o i-scan"
$lang["rpos_sales_tiles_label"] = "Mga item na pipindutin";
$lang["rpos_sales_tiles_categories"] = "Mga kategorya";
$lang["rpos_sales_tiles_best"] = "Pinakamabenta";
$lang["rpos_sales_tiles_best_note"] = "Pinakamaraming nabenta sa branch na ito nitong nakaraang %1 araw.";
$lang["rpos_sales_tiles_all"] = "Lahat ng item";
$lang["rpos_sales_tiles_kits"] = "Mga kit";
$lang["rpos_sales_tiles_add"] = "Idagdag ang %1";
$lang["rpos_sales_tiles_in_stock"] = "%1 ang stock";
$lang["rpos_sales_tiles_out"] = "Ubos na";
$lang["rpos_sales_tiles_kit_one"] = "Kit na may 1 item";
$lang["rpos_sales_tiles_kit_parts"] = "Kit na may %1 item";
$lang["rpos_sales_tiles_more"] = "Ipakita pa (%1 pa)";
$lang["rpos_sales_tiles_found"] = "%1 ang nakita para sa “%2”";
$lang["rpos_sales_tiles_clear"] = "Burahin ang hinahanap";
$lang["rpos_sales_tiles_no_match_title"] = "Walang tumugma sa “%1”";
$lang["rpos_sales_tiles_no_match"] = "Tingnan ang spelling, o mag-type ng mas kaunting letra. Barcode o numero ng resibo ang tina-type? Pindutin ang Enter para idagdag.";
$lang["rpos_sales_tiles_empty_tab_title"] = "Wala pang item dito";
$lang["rpos_sales_tiles_empty_tab"] = "Pumili ng ibang kategorya, o i-type ang pangalan ng item sa itaas.";
$lang["rpos_sales_tiles_none_title"] = "Wala pang item";
$lang["rpos_sales_tiles_none"] = "Idagdag ang mga item ng shop at lalabas sila rito bilang mga tile na pipindutin.";
$lang["rpos_sales_tiles_none_ask"] = "Hilingin sa may-ari o manager na idagdag ang mga item ng shop sa Mga item. Habang wala pa, gumagana pa rin ang pag-scan ng barcode.";
$lang["rpos_sales_tiles_none_return"] = "Wala pang maibabalik: ang ibinabalik ay item na nabenta na ng shop.";
$lang["rpos_sales_tiles_add_item"] = "Magdagdag ng item";
$lang["rpos_sales_tiles_error_title"] = "Hindi na-load ang mga item";
$lang["rpos_sales_tiles_error"] = "May nagka-problema habang kinukuha. Subukan ulit; pwede pa ring mag-scan o mag-type ng item sa itaas.";
$lang["rpos_sales_tiles_offline_title"] = "Offline ka";
$lang["rpos_sales_tiles_offline"] = "Babalik ang mga tile kapag may internet na. Tingnan ang Wi-Fi o data, saka subukan ulit.";
$lang["rpos_sales_tiles_session_title"] = "Na-sign out ka";
$lang["rpos_sales_tiles_session"] = "Natapos na ang sign-in mo. Mag-sign in ulit para makapagbenta.";
$lang["rpos_sales_tiles_retry"] = "Subukan ulit";
$lang["rpos_sales_tiles_signin"] = "Mag-sign in ulit";
$lang["rpos_sales_tiles_ticket"] = "Mga item sa bentang ito";
$lang["rpos_sales_more"] = "Iba pa";
