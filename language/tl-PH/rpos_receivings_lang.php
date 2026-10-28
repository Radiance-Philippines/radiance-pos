<?php
/*
 * radiance-pos's own receivings wording in Taglish (docs/i18n/pos-glossary.md of RadOSPOS: receiving, lokasyon,
 * tauhan, paglalarawan). Same keys, same order as language/en-US/rpos_receivings_lang.php.
 */

$lang["rpos_receivings_stock_in"] = "[%1 sa %2]";
$lang["rpos_receivings_too_long"] = "Masyadong mahaba ang %1 (hanggang %2 na character lang).";
$lang["rpos_receivings_line_too_long"] = "Masyadong mahaba ang paglalarawan ng %1 (hanggang %2 na character lang). Paikliin muna, saka tapusin ulit.";
$lang["rpos_receivings_needs_sqlite"] = "Gumagana ang receiving sa sariling SQLite file ng shop. Sa MySQL pa binabasa ang shop na ito.";
$lang["rpos_receivings_no_location"] = "Wala kang lokasyon na pwedeng pag-receive-an ng stock.";
$lang["rpos_receivings_busy"] = "May ibang receiving o benta na sine-save. Subukan ulit maya-maya.";
$lang["rpos_receivings_not_found"] = "Walang receiving na may ganyang numero.";
$lang["rpos_receivings_supplier_unknown"] = "Piliin ang supplier sa listahan, o iwanang blangko.";
$lang["rpos_receivings_employee_unknown"] = "Piliin ang tauhan sa listahan.";
$lang["rpos_receivings_qty_less"] = "Bawasan ng isa";
$lang["rpos_receivings_qty_more"] = "Dagdagan ng isa";
// the next step after a receiving (#159): its DR into Supplier papers
$lang["rpos_receivings_file_dr"] = "I-file ang DR nito";
