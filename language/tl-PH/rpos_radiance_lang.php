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

// Radiance support (#124; owner, 2026-10-26: "switch to sso ... super seperate account from their db"): "super" signs in
// only from admin.radianceph.com (modules/sso), never with a password (core/Auth, core/Support)
$lang["rpos_support_back_admin"] = "Bumalik sa admin.radianceph.com";
$lang["rpos_support_banner"] = "Naka-sign in bilang Radiance support";
$lang["rpos_support_no_password"] = "Sa Radiance support nagsa-sign in ang account na ito, mula sa admin.radianceph.com. Wala itong password.";
$lang["rpos_support_stop_view"] = "Itigil";
$lang["rpos_support_view_as"] = "Tingnan bilang tauhan";
$lang["rpos_support_view_as_lead"] = "Makikita mo ang POS gaya ng nakikita ng taong ito: ang menu, mga page at mga numero niya. Tingin lang: walang mase-save, mabebenta, mabibilang o mabubura habang tumitingin ka, at hindi siya lalabas na online.";
$lang["rpos_support_view_as_none"] = "Walang ibang tauhan ang shop na ito.";
$lang["rpos_support_view_as_open"] = "Tingnan";
$lang["rpos_support_view_refused"] = "Tingin lang habang tinitingnan mo ang POS bilang ibang tao: walang mababago. Pindutin ang Itigil sa itaas para makagawa ulit.";
$lang["rpos_support_viewing"] = "Tinitingnan bilang";
$lang["rpos_support_viewing_note"] = "tingin lang, walang mababago";
