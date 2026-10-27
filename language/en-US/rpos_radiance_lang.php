<?php
/* radiance-pos's own wording for the Radiance integrations (modules/guard, modules/templates): the subscription message
 * (C-051) and linked mode (C-076). RadOSPOS hard-codes these in English (Login.php, hooks/radiance_link.php,
 * views/partial/header.php); Q17 and Q21 make them follow the language. Same keys, same order in tl-PH. */

$lang["rpos_radiance_unpaid"] = "Please pay your subscription to continue using POS!";
$lang["rpos_radiance_linked_receivings"] = "Receivings are now done in Radiance Store.";
$lang["rpos_radiance_linked_products"] = "Products are now added and edited in Radiance Store.";
$lang["rpos_radiance_linked_title"] = "Managed in Radiance Store";
$lang["rpos_radiance_linked_selling"] = "Selling continues here as usual.";
$lang["rpos_radiance_linked_back"] = "Back to Sales";
$lang["rpos_radiance_linked_notice"] = "Products and receivings are now managed in Radiance Store. Selling continues here as usual.";

// the Notice Board dialog's title, without the date and time (owner, 2026-10-25: "remove date time on the notice board header.", #66)
$lang["rpos_notice_board_title"] = "Notice Board";

// a shop's mode from the admin (owner, 2026-10-25: "allow maintenance / ban / pay balance modes"; core/ShopMode)
$lang["rpos_mode_balance_title"] = "Unpaid balance";
$lang["rpos_mode_balance_amount"] = "Unpaid balance %1";
$lang["rpos_mode_balance_due"] = "Due %1.";
$lang["rpos_mode_balance_settle"] = "Please settle it to keep using the POS.";
$lang["rpos_mode_balance_overdue"] = "It was due %1. New sign-ins are closed until it is settled.";
$lang["rpos_mode_balance_how"] = "How to pay";
$lang["rpos_mode_balance_qr"] = "Payment QR";
$lang["rpos_mode_signin_note"] = "Only Radiance can sign in right now.";
$lang["rpos_mode_signin_stopped"] = "This shop is closed for now. Only Radiance can sign in.";

// Radiance support (#124; owner, 2026-10-26: "switch to sso ... super seperate account from their db"): "super" signs in
// only from admin.radianceph.com (modules/sso), never with a password (core/Auth, core/Support)
$lang["rpos_support_back_admin"] = "Back to admin.radianceph.com";
$lang["rpos_support_banner"] = "Signed in as Radiance support";
$lang["rpos_support_no_password"] = "This account signs in through Radiance support, from admin.radianceph.com. It has no password.";
$lang["rpos_support_stop_view"] = "Stop";
$lang["rpos_support_view_as"] = "View as an employee";
$lang["rpos_support_view_as_lead"] = "You see the POS as this person sees it: their menu, pages and numbers. View only: nothing is saved, sold, counted or deleted while you view, and they are not shown as online.";
$lang["rpos_support_view_as_none"] = "This shop has no other employees.";
$lang["rpos_support_view_as_open"] = "View";
$lang["rpos_support_view_refused"] = "View only while you view the POS as someone else: nothing can change. Press Stop at the top to work again.";
$lang["rpos_support_viewing"] = "Viewing as";
$lang["rpos_support_viewing_note"] = "view only, nothing changes";
