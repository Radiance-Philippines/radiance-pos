<?php
/* radiance-pos's own wording for the Radiance integrations (modules/guard, modules/templates): the subscription message
 * (C-051) and linked mode (C-076). RadOSPOS hard-codes these in English (Login.php, hooks/radiance_link.php,
 * views/partial/header.php); Q17 and Q21 make them follow the language. Same keys, same order in en-US. */

$lang["rpos_radiance_unpaid"] = "Pakibayaran ang subscription para magamit ulit ang POS!";
$lang["rpos_radiance_linked_receivings"] = "Sa Radiance Store na ginagawa ang mga receiving.";
$lang["rpos_radiance_linked_products"] = "Sa Radiance Store na nagdadagdag at nag-e-edit ng mga produkto.";
$lang["rpos_radiance_linked_title"] = "Pinamamahalaan sa Radiance Store";
$lang["rpos_radiance_linked_selling"] = "Tuloy ang pagbebenta rito gaya ng dati.";
$lang["rpos_radiance_linked_back"] = "Bumalik sa Kahera";
$lang["rpos_radiance_linked_notice"] = "Sa Radiance Store na pinamamahalaan ang mga produkto at receiving. Tuloy ang pagbebenta rito gaya ng dati.";

// the Notice Board dialog's title, without the date and time (owner, 2026-10-25: "remove date time on the notice board header.", #66)
$lang["rpos_notice_board_title"] = "Mga anunsyo";

// a shop's mode from the admin (owner, 2026-10-25: "allow maintenance / ban / pay balance modes"; core/ShopMode)
$lang["rpos_mode_balance_title"] = "May hindi pa nababayarang balanse";
$lang["rpos_mode_balance_amount"] = "Hindi pa nababayarang balanse: %1";
$lang["rpos_mode_balance_due"] = "Hanggang %1.";
$lang["rpos_mode_balance_settle"] = "Pakibayaran po para tuloy-tuloy ang paggamit ng POS.";
$lang["rpos_mode_balance_overdue"] = "Lumipas na ang %1. Sarado ang pag-sign in hanggang mabayaran.";
$lang["rpos_mode_balance_how"] = "Paano magbayad";
$lang["rpos_mode_balance_qr"] = "QR para sa bayad";
$lang["rpos_mode_signin_note"] = "Radiance lang ang makakapag-sign in ngayon.";
$lang["rpos_mode_signin_stopped"] = "Sarado muna ang tindahang ito. Radiance lang ang makakapag-sign in.";
