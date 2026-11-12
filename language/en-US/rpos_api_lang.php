<?php

// Radiance Kasama, the phone app (#172, modules/api): the API's answers. Same keys, same order as
// tl-PH/rpos_api_lang.php.
$lang["rpos_api_link_title"] = "Radiance Kasama";
$lang["rpos_api_link_page"] = "This code links a phone to a person of the shop. Open it with Radiance Kasama: in the app, tap Link this phone and scan the code on the PC.";
$lang["rpos_api_count_comment"] = "Counted on the phone (%1)";
$lang["rpos_api_error_code"] = "That code isn't a link from this shop. Show a new one in your Profile (your name at the top) > My phone.";
$lang["rpos_api_error_code_used"] = "That code was used already. Show a new one in your Profile (your name at the top) > My phone.";
$lang["rpos_api_error_code_expired"] = "That code is more than 10 minutes old. Show a new one in your Profile (your name at the top) > My phone.";
$lang["rpos_api_error_chain"] = "The phone's key couldn't be read. Try linking again.";
$lang["rpos_api_error_public_key"] = "The phone's key couldn't be read. Try linking again.";
$lang["rpos_api_error_body"] = "The request couldn't be read. Update the app and try again.";
$lang["rpos_api_error_unsigned"] = "This phone isn't linked. Link it from your Profile (your name at the top) > My phone.";
$lang["rpos_api_error_clock"] = "The phone's clock is off. Set the date and time to automatic, then try again.";
$lang["rpos_api_error_unlinked"] = "This phone was unlinked. Link it again from your Profile (your name at the top) > My phone.";
$lang["rpos_api_error_signature"] = "This phone couldn't prove it's the linked one. Link it again from your Profile (your name at the top) > My phone.";
$lang["rpos_api_error_replay"] = "That was sent twice. It's done once.";
$lang["rpos_api_error_shop_maintenance"] = "The shop is under maintenance. Try again in a few minutes.";
$lang["rpos_api_error_shop_ban"] = "The shop is closed. Ask the owner.";
$lang["rpos_api_error_grant"] = "Your permissions don't include this. Ask the owner.";
$lang["rpos_api_error_location"] = "You can't change the stock of that branch. Ask the owner.";
$lang["rpos_api_error_lines"] = "There's nothing counted to save.";
$lang["rpos_api_error_linked"] = "The stock is kept in Radiance Store for this shop. Count it there.";
$lang["rpos_api_error_no_item"] = "No item has that barcode.";
$lang["rpos_api_error_not_sent"] = "It couldn't be sent to your PC. Try again.";
$lang["rpos_api_error_unknown"] = "The app asked for something this shop doesn't have. Update POS v3 or the app.";
$lang["rpos_api_error_other"] = "Something went wrong. Try again.";
$lang["rpos_api_error_push_token"] = "This phone's alert code couldn't be read. Open the app again.";
$lang["rpos_api_error_phone_waiting"] = "This phone is waiting for an owner or admin to approve it. Once they do, tap Check again.";
$lang["rpos_api_error_kasama_retired"] = "Radiance Kasama is replaced by the Radiance POS app for Android, so this app no longer works for the shop. Time in and out with the Radiance POS app when it's ready.";
$lang["rpos_api_punched_in"] = "Timed in at %1 · %2.";
$lang["rpos_api_punched_out"] = "Timed out at %1 · %2.";
$lang["rpos_api_punched_wifi"] = "Proven by the shop's Wi-Fi.";
$lang["rpos_api_error_no_clock"] = "This shop can't have a time clock yet. Ask Radiance.";
$lang["rpos_api_error_clock_off"] = "The time clock is off in this shop. Whoever has Settings turns it on in Settings > Time clock.";
$lang["rpos_api_error_feature_off"] = "%1: not in this shop's POS v3. If the shop needs it, ask the owner to tell Radiance.";
$lang["rpos_api_error_not_proven"] = "This phone couldn't prove it's yours and untouched, so it can't time you in. Link a phone that can, from your Profile > My phone.";
$lang["rpos_api_error_qr"] = "That isn't this shop's time clock QR. Scan the QR on the time-clock PC.";
$lang["rpos_api_error_qr_expired"] = "That QR is old. Scan the one on the PC now.";
$lang["rpos_api_error_mock"] = "The phone is using a fake location. Turn it off, then try again.";
$lang["rpos_api_error_no_location"] = "The phone's location is off. Turn on Location, or connect to the shop's Wi-Fi, then try again.";
$lang["rpos_api_error_stale_location"] = "The phone's location is old. Wait a moment for a new one, or connect to the shop's Wi-Fi, then try again.";
$lang["rpos_api_error_weak_location"] = "The phone can't tell where it is well enough here. Step near a window or the door, or connect to the shop's Wi-Fi, then try again.";
$lang["rpos_api_error_no_spot"] = "The owner hasn't set where this branch is yet. Connect to the shop's Wi-Fi, or ask the owner to set it from the app at the shop, or on the map in Settings > Time clock.";
$lang["rpos_api_error_far"] = "You're %1 from the shop. Time in at the shop.";
