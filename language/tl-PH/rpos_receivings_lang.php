<?php
/*
 * radiance-pos's own receivings wording in Taglish (the glossary's receiving, lokasyon, tauhan, paglalarawan). Same
 * keys, same order as language/en-US/rpos_receivings_lang.php.
 */

$lang["rpos_receivings_stock_in"] = "[%1 sa %2]";
$lang["rpos_receivings_too_long"] = "Masyadong mahaba ang %1 (hanggang %2 na character lang).";
$lang["rpos_receivings_line_branch"] = "May linya na nasa lokasyong hindi mo hawak sa pagtanggap (resibo ng ibang lokasyon). Alisin ito, o ipatapos sa may hawak doon.";
$lang["rpos_receivings_line_too_long"] = "Masyadong mahaba ang paglalarawan ng %1 (hanggang %2 na character lang). Paikliin muna, saka tapusin ulit.";
$lang["rpos_receivings_needs_sqlite"] = "Gumagana ang receiving sa sariling SQLite file ng shop. Sa MySQL pa binabasa ang shop na ito.";
$lang["rpos_receivings_no_location"] = "Wala kang lokasyon na pwedeng pag-receive-an ng stock.";
$lang["rpos_receivings_busy"] = "May ibang receiving o benta na sine-save. Subukan ulit maya-maya.";
$lang["rpos_receivings_not_found"] = "Walang receiving na may ganyang numero.";
$lang["rpos_receivings_supplier_unknown"] = "Piliin ang supplier sa listahan, o iwanang blangko.";
$lang["rpos_receivings_employee_unknown"] = "Piliin ang tauhan sa listahan.";
// ang petsa sa Edit dialog, lampas 24 oras mula nang gawin ang receiving (#199)
$lang["rpos_receivings_date_locked"] = "Naka-lock: lampas 24 oras na mula nang gawin ang receiving na ito, kaya ang may-ari o admin lang ang puwedeng magpalit ng petsa nito.";
$lang["rpos_receivings_date_late"] = "Lampas 24 oras na mula nang gawin ang receiving na ito. Bilang may-ari o admin, puwede mo pa ring palitan ang petsa: nasa activity log ang petsa bago at pagkatapos. Hindi gagalaw ang oras ng pagpasok ng stock nito.";
$lang["rpos_receivings_date_locked_refused"] = "Walang na-save: lampas 24 oras na mula nang gawin ang receiving na ito, kaya ang may-ari o admin lang ang puwedeng magpalit ng petsa nito. Ibalik ang petsa, o ipapalit sa kanila.";
$lang["rpos_receivings_qty_less"] = "Bawasan ng isa";
$lang["rpos_receivings_qty_more"] = "Dagdagan ng isa";
// the next step after a receiving (#159): its DR into Supplier papers
