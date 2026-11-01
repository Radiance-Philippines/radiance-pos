<?php
/* radiance-pos's own wording for modules/items (the base lines are in items_lang.php). Same keys, same order
   as en-US. */

$lang["rpos_items_image_dimensions"] = "Lampas sa %s x %s pixels ang larawan.";
$lang["rpos_items_image_too_large"] = "Lampas sa %s KB ang laki ng larawan.";
$lang["rpos_items_image_type"] = "Dapat isa sa mga ito ang larawan: %s.";
$lang["rpos_items_image_upload_failed"] = "Hindi na-upload ang larawan.";
$lang["rpos_items_location_not_allowed"] = "Pumili ng isa sa mga lokasyon mo.";
$lang["rpos_items_select_to_delete"] = "Pumili muna ng mga item na buburahin.";
$lang["rpos_items_text_too_long"] = "Masyadong mahaba ang %s (hanggang 255 na character lang).";
$lang["rpos_items_stock_note"] = "Nagbabago lang ang stock sa Receiving o sa %1 (ang pin button sa listahan ng mga item).";
$lang["rpos_items_qty_less"] = "Bawasan ng isa";
$lang["rpos_items_qty_more"] = "Dagdagan ng isa";
$lang["rpos_items_new_total"] = "Magiging kabuuang dami: %1";
// kung bakit binawasan o dinagdagan ng kamay ang stock (#199): ang dahilan sa Update stock; Ingles ang label sa stock move
$lang["rpos_items_reason"] = "Dahilan";
$lang["rpos_items_reason_pick"] = "Pumili ng dahilan";
$lang["rpos_items_reason_help"] = "Kasama ito ng pagbabago, para sa pagsusuri ng may-ari. Hindi kailangan ang komento, maliban sa Iba pa.";
$lang["rpos_items_reason_out"] = "Pagbawas ng stock (−)";
$lang["rpos_items_reason_in"] = "Pagdagdag ng stock (+)";
$lang["rpos_items_reason_either"] = "Alinman";
$lang["rpos_items_reason_lacking"] = "Kulang (kulang sa bilang)";
$lang["rpos_items_reason_over"] = "Sobra (sobra sa bilang)";
$lang["rpos_items_reason_expired"] = "Expired / sira";
$lang["rpos_items_reason_transfer"] = "Transfer / pull-out";
$lang["rpos_items_reason_wrong_entry"] = "Maling entry";
$lang["rpos_items_reason_switch"] = "Switch (pinalit sa ibang item)";
$lang["rpos_items_reason_staff"] = "Sinisingil sa staff";
$lang["rpos_items_reason_supplier"] = "Ibinalik sa supplier";
$lang["rpos_items_reason_other"] = "Iba pa (isulat ang nangyari)";
$lang["rpos_items_reason_required"] = "Piliin ang dahilan ng pagbabagong ito.";
$lang["rpos_items_reason_note_required"] = "Iba pa: isulat ang nangyari sa Mga komento.";
$lang["rpos_items_reason_note_too_long"] = "Masyadong mahaba ang komento (hanggang 255 na character lang).";
$lang["rpos_items_reason_cut_only"] = "Pagbawas ng stock ang dahilang iyan: lagyan ng minus (−) ang dami, o pumili ng ibang dahilan.";
$lang["rpos_items_reason_add_only"] = "Pagdagdag ng stock ang Sobra: tanggalin ang minus (−) sa dami, o pumili ng ibang dahilan.";

// kung aling paninda ang sakop ng special discount (#99): Mga Item > Mga Kategorya, ang form ng item, Bulk Edit
$lang["rpos_items_categories"] = "Mga Kategorya";
$lang["rpos_items_cover_title"] = "Mga Kategorya at ang special discount";
$lang["rpos_items_cover_intro"] = "May discount ang mga senior citizen (SC), PWD, national athlete at coach (NAAC) at solo parent, at maliban sa NAAC ay walang VAT, sa mga sakop lang ng batas. Sakop ang bawat Kategorya sa simula, gaya ng dati. I-off ang code kung hindi sakop ang mga item ng Kategorya: buong presyo na may VAT ang babayaran ng mamimiling iyon, at karaniwang benta ang mga iyon sa mga book ng BIR. Maaaring iba ang isang item sa Kategorya nito, sa sarili nitong form.";
$lang["rpos_items_cover_back"] = "Mga item";
$lang["rpos_items_cover_not_ready"] = "Hindi pa updated ang file ng tindahan (tools/migrate.php, migration 0015): sakop ng special discount ang bawat item hangga't hindi pa.";
$lang["rpos_items_cover_law_title"] = "Ano ang sakop ng batas";
$lang["rpos_items_cover_code_sc"] = "Senior Citizen (SC)";
$lang["rpos_items_cover_code_pwd"] = "Person with Disability (PWD)";
$lang["rpos_items_cover_code_naac"] = "National Athletes and Coaches (NAAC)";
$lang["rpos_items_cover_code_sp"] = "Solo Parent (SP)";
$lang["rpos_items_cover_law_sc"] = "Gamot, may reseta man o wala, at bakuna; mga medical supply gaya ng salamin sa mata, hearing aid, pustiso, walker, wheelchair, tungkod at adult diaper; bitamina kung may reseta lang para sa senior. Hindi kasama ang pagkain. 20% (RA 9994, RR 7-2010).";
$lang["rpos_items_cover_law_pwd"] = "Sa botika, gamot lang (generic at branded). 20% (RA 10754, RR 5-2017).";
$lang["rpos_items_cover_law_naac"] = "Gamot, bakuna, at bitaminang inireseta ng doktor. 20% (RA 10699, RR 13-2020).";
$lang["rpos_items_cover_law_sp"] = "Para sa batang 6 na taon pababa: gatas ng sanggol, food at micronutrient supplement, diaper, at gamot at bakunang inireseta para sa bata. 10% (RA 11861, RR 1-2023).";
$lang["rpos_items_cover_vat_exempt"] = "Walang VAT";
$lang["rpos_items_cover_vat_kept"] = "May VAT pa rin";
$lang["rpos_items_cover_filter"] = "Hanapin ang Kategorya";
$lang["rpos_items_cover_count"] = "%1 Kategorya";
$lang["rpos_items_cover_empty"] = "Wala pang item: dito lalabas ang mga Kategorya nila.";
$lang["rpos_items_cover_category"] = "Kategorya";
$lang["rpos_items_cover_items"] = "Mga item";
$lang["rpos_items_cover_all"] = "Sakop lahat";
$lang["rpos_items_cover_none"] = "Walang sakop";
$lang["rpos_items_cover_no_match"] = "Walang Kategoryang may ganyang pangalan.";
$lang["rpos_items_cover_no_category"] = "(walang Kategorya)";
$lang["rpos_items_cover_review"] = "Hindi gamot? Suriin";
$lang["rpos_items_cover_review_why"] = "Mukhang hindi gamot ang pangalan nito, at sakop pa rin ng %1. I-off ang mga code na hindi sakop ng batas, o pindutin ang Sakop lahat para manatiling sakop.";
$lang["rpos_items_cover_own"] = "%1 ang may sariling marka";
$lang["rpos_items_cover_on"] = "%1: sakop ang %2. I-off";
$lang["rpos_items_cover_off"] = "%1: hindi sakop ang %2. I-on";
$lang["rpos_items_cover_yes"] = "Sakop";
$lang["rpos_items_cover_no"] = "Hindi sakop";
$lang["rpos_items_cover_saved"] = "%1: na-save ang mga special discount.";
$lang["rpos_items_cover_not_saved"] = "Walang na-save: hindi kilala ang Kategorya o code na iyon.";
$lang["rpos_items_cover_heading"] = "Mga special discount";
$lang["rpos_items_cover_follow"] = "Kapareho ng Kategorya nito (%1): %2";
$lang["rpos_items_cover_nobody"] = "wala";
$lang["rpos_items_cover_own_choice"] = "Sariling marka:";
$lang["rpos_items_cover_help"] = "Kung aling mamimiling SC, PWD, NAAC at Solo Parent ang may discount, at walang VAT, sa item na ito. Sakop ng batas ang gamot; buong presyo na may VAT ang bayad sa item na hindi sakop (pagkain, toiletries).";
$lang["rpos_items_cover_more"] = "Ano ang sakop ng batas";
$lang["rpos_items_cover_bulk_follow"] = "Kapareho ng Kategorya nila";
$lang["rpos_items_cover_bulk_own"] = "Sariling marka nila:";
// the owner says the special discounts are right as they are (#158: Home's setup list)
$lang["rpos_items_cover_reviewed"] = "Tama na ang mga ito";
$lang["rpos_items_cover_reviewed_done"] = "Nasuri %1: hindi na ito itatanong sa Home.";
// a new item's next steps, in its toast (#159)
$lang["rpos_items_next_receive"] = "I-receive ang stock nito";
$lang["rpos_items_next_label"] = "I-print ang label nito";
