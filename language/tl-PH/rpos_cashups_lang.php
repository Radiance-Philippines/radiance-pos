<?php
/* Ang sariling salita ng radiance-pos para sa Panimulang cash bago magbenta at sa pagtutugma ng drawer sa pagsasara
   (#94): modules/cashups (ang form ng pagsasara, ang listahan, ang slip, ang bahagi sa Settings / setup wizard) at
   ang "Buksan muna ang cash count" ng Kahera (modules/sales). Nasa cashups_lang.php ang sa OSPOS. Pareho ang mga key
   at ang ayos sa en-US. */

$lang["rpos_cashups_badge_even"] = "TUGMA";
$lang["rpos_cashups_badge_over"] = "OVER";
$lang["rpos_cashups_badge_short"] = "SHORT";
$lang["rpos_cashups_cash_expenses"] = "Gastos na cash";
$lang["rpos_cashups_cash_refunds"] = "Ibinalik na cash (return)";
$lang["rpos_cashups_cash_sales"] = "Benta na cash";
$lang["rpos_cashups_closed_even"] = "Naisara ang cash count. Tugma ang drawer.";
$lang["rpos_cashups_closed_over"] = "Naisara ang cash count. OVER ng %1 (sobra).";
$lang["rpos_cashups_closed_short"] = "Naisara ang cash count. SHORT ng %1 (kulang).";
$lang["rpos_cashups_count_placeholder"] = "Bilangin ang drawer";
$lang["rpos_cashups_count_required"] = "Bilangin ang cash sa drawer at i-type sa Cash sa pagsasara, o bilangin ayon sa denominasyon.";
$lang["rpos_cashups_counted"] = "Nabilang na cash";
$lang["rpos_cashups_dates_first"] = "Ayusin ang Petsa ng pagbukas at Petsa ng pagsasara para makita ang dapat nasa drawer.";
$lang["rpos_cashups_denomination_invalid"] = "Ilan ang %1: mag-type ng buong numero (0 pataas).";
$lang["rpos_cashups_denomination_total"] = "Sumatotal ng bilang";
$lang["rpos_cashups_denominations"] = "Bilangin ayon sa denominasyon (opsyonal)";
$lang["rpos_cashups_denominations_help"] = "I-type kung ilan ang bawat papel at barya; kusang susumahin ang bilang at ito ang magiging Cash sa pagsasara.";
$lang["rpos_cashups_denominations_slip"] = "Bilang ayon sa denominasyon";
$lang["rpos_cashups_expected"] = "Dapat nasa drawer";
$lang["rpos_cashups_from_count"] = "Mula sa bilang ayon sa denominasyon sa ibaba.";
$lang["rpos_cashups_not_counted"] = "Bilangin ang drawer: i-type ang nabilang na cash sa Cash sa pagsasara, o bilangin ayon sa denominasyon.";
$lang["rpos_cashups_open_amount_required"] = "I-type ang Panimulang cash (0.00 kung walang laman ang drawer).";
$lang["rpos_cashups_open_button"] = "Buksan at magsimulang magbenta";
$lang["rpos_cashups_open_cashier"] = "Kahera: %1";
$lang["rpos_cashups_open_default_note"] = "%1 ang karaniwang Panimulang cash ng shop. Palitan kung iba ang laman ng drawer.";
$lang["rpos_cashups_open_item_kept"] = "Idadagdag ang %1 sa benta pagkabukas ng cash count.";
$lang["rpos_cashups_open_lead"] = "Bilangin ang cash sa drawer bago ang unang benta mo. Iyan ang Panimulang cash mo; pagkatapos ng shift mo, bibilangin ulit ang drawer sa Cash count.";
$lang["rpos_cashups_open_negative"] = "Hindi maaaring mas mababa sa 0.00 ang Panimulang cash.";
$lang["rpos_cashups_open_no_default"] = "I-type ang cash sa drawer, 0.00 kung wala itong laman.";
$lang["rpos_cashups_open_reprint"] = "I-print ulit ang huling resibo";
$lang["rpos_cashups_open_stale"] = "Bukas pa ang cash count mo mula %1. Isara ito sa Cash count pagkatapos ng shift mo.";
$lang["rpos_cashups_open_title"] = "Buksan muna ang cash count";
$lang["rpos_cashups_open_ways_out"] = "Kahit hindi pa bukas, magagawa mo pa rin ang:";
$lang["rpos_cashups_opened"] = "Nabuksan ang cash count na may %1. Makakapagbenta ka na.";
$lang["rpos_cashups_other_none"] = "Walang ibang bayad sa shift na ito.";
$lang["rpos_cashups_other_payments"] = "Ibang bayad sa shift (wala sa drawer)";
$lang["rpos_cashups_reconcile_help"] = "Panimulang cash + benta na cash - ibinalik na cash + cash na pumasok/lumabas - gastos na cash = ang dapat nasa drawer.";
$lang["rpos_cashups_reconcile_title"] = "Suriin ang drawer";
$lang["rpos_cashups_remark_over"] = "Sobra ng %1 ang drawer: isulat kung bakit sa Paglalarawan.";
$lang["rpos_cashups_remark_short"] = "Kulang ng %1 ang drawer: isulat kung bakit sa Paglalarawan.";
$lang["rpos_cashups_setting_default"] = "Karaniwang Panimulang cash";
$lang["rpos_cashups_setting_default_help"] = "Ang karaniwang laman ng drawer sa simula. Nakalagay na ito para sa kahera at mapapalitan niya; iwanang blangko para i-type ito tuwing magbubukas.";
$lang["rpos_cashups_setting_default_number"] = "Dapat halaga ang Karaniwang Panimulang cash, gaya ng 1,500.00.";
$lang["rpos_cashups_setting_required"] = "Hingin ang Panimulang cash bago magbenta";
$lang["rpos_cashups_setting_required_help"] = "Naka-on: bibilangin ng bawat kahera ang drawer at bubuksan ang cash count bago ang unang benta niya. Matatapos muna ang benta na nasimulan na; bukas pa rin ang return at ang mga resibo. Naka-off: gaya ng dati ang pagbebenta.";
$lang["rpos_cashups_settings_heading"] = "Cash count";
$lang["rpos_cashups_settings_help"] = "Ang cash sa drawer, binibilang sa pagbukas at sa pagsasara ng shift, para makita kung SHORT o OVER ang drawer (at para may Opening Fund at SHORT/OVER ang X at Z Reading ng BIR).";
$lang["rpos_cashups_short_over"] = "Kulang / Sobra";
$lang["rpos_cashups_slip_back"] = "Bumalik sa Cash count";
$lang["rpos_cashups_slip_checked_by"] = "Sinuri ni";
$lang["rpos_cashups_slip_counted_by"] = "Binilang ni";
$lang["rpos_cashups_slip_paper_80"] = "80 mm";
$lang["rpos_cashups_slip_paper_a4"] = "A4";
$lang["rpos_cashups_slip_print"] = "I-print ang slip";
$lang["rpos_cashups_slip_printed"] = "Na-print %1";
$lang["rpos_cashups_slip_still_open"] = "Bukas pa: hindi pa nabibilang ang drawer.";
$lang["rpos_cashups_slip_title"] = "Slip ng cash count";
$lang["rpos_cashups_state_open"] = "Bukas";
$lang["rpos_cashups_words_even"] = "Eksakto ang laman ng drawer.";
$lang["rpos_cashups_words_over"] = "Sobra ng %1 ang drawer kaysa sa dapat.";
$lang["rpos_cashups_words_short"] = "Kulang ng %1 ang drawer kaysa sa dapat.";
