<?php

// The Radiance POS apps' sync with the shop (radiance-pos-apps#6, modules/sync): the answers a device is given. Same
// keys, same order as tl-PH/rpos_sync_lang.php.
$lang["rpos_sync_error_body"] = "The request couldn't be read. Update the app and try again.";
$lang["rpos_sync_error_unknown"] = "The app asked for something this shop doesn't have. Update POS v3 or the app.";
$lang["rpos_sync_error_code"] = "That isn't a pairing code of this shop. Make a new one in Office > Devices > Pair a device.";
$lang["rpos_sync_error_code_used"] = "That code was used already. Make a new one in Office > Devices > Pair a device.";
$lang["rpos_sync_error_code_expired"] = "That code is more than 10 minutes old. Make a new one in Office > Devices > Pair a device.";
$lang["rpos_sync_error_public_key"] = "This device's key couldn't be read. Try pairing again.";
$lang["rpos_sync_error_schema"] = "This app is older than the shop's POS v3. Update the app, then try again.";
$lang["rpos_sync_error_unsigned"] = "This device isn't paired with the shop. Pair it with a code from Office > Devices.";
$lang["rpos_sync_error_clock"] = "This device's clock is off. Set the date and time to automatic, then try again.";
$lang["rpos_sync_error_unpaired"] = "This device isn't paired with the shop. Pair it with a code from Office > Devices.";
$lang["rpos_sync_error_revoked"] = "This device was unpaired in Office > Devices. Ask the owner to pair it again.";
$lang["rpos_sync_error_signature"] = "This device couldn't prove it's the paired one. Pair it again with a code from Office > Devices.";
$lang["rpos_sync_error_replay"] = "That was sent twice. It's done once.";
$lang["rpos_sync_error_login"] = "The username or the password is wrong.";
$lang["rpos_sync_error_wait"] = "Too many wrong passwords on this device. Wait 10 minutes, then try again.";
$lang["rpos_sync_error_unpaid"] = "The shop's subscription is off, so no one can sign in now. Ask the owner.";
$lang["rpos_sync_error_stopped"] = "The shop is under maintenance or closed. Try again later.";
$lang["rpos_sync_error_shop_maintenance"] = "The shop is under maintenance. Try again in a few minutes.";
$lang["rpos_sync_error_shop_ban"] = "The shop is closed. Ask the owner.";
$lang["rpos_sync_error_chain"] = "This device's records don't follow on from what the shop has. Nothing was sent. Radiance and the owner were told.";
$lang["rpos_sync_error_refused"] = "The shop didn't take a change from this device. Nothing was sent. The owner can see why in Office > Devices.";
$lang["rpos_sync_error_linked"] = "The items and the receiving are kept in Radiance Store for this shop. Make that change there.";
$lang["rpos_sync_error_copy"] = "The shop's copy couldn't be made just now. Try again in a minute.";
$lang["rpos_sync_error_no_copy"] = "That copy of the shop isn't there any more. Start the download again.";
$lang["rpos_sync_error_person"] = "Someone has to sign in on this device through the shop's server first (their username and password), then it syncs again.";
$lang["rpos_sync_error_copy_wait"] = "This device asked for a new copy of the shop a moment ago. Wait 10 minutes, then try again.";
$lang["rpos_sync_error_copies_full"] = "The shop's server has no more room for the devices' copies of the shop. The owner sees it in Office > Devices; ask Radiance to make room.";
$lang["rpos_sync_error_too_old"] = "This device was away so long that the shop no longer has all the changes it missed. Its copy of the shop must be downloaded again: unpair it in Office > Devices and pair it again.";
$lang["rpos_sync_error_too_old_schema"] = "The shop was updated, and this device needs a new copy of it. Keep it online while the new copy downloads.";
$lang["rpos_sync_error_grant"] = "Your account doesn't have this part of Office. Ask the owner: Office > Employees > your name > Permissions.";
$lang["rpos_sync_error_not_found"] = "That isn't there any more. Pull down to refresh the list.";
$lang["rpos_sync_error_invalid"] = "Some details need fixing. Check the fields marked.";
$lang["rpos_sync_error_clock_off"] = "Time clock is off for this shop. Ask Radiance support to turn it on in Settings > Time clock.";
$lang["rpos_sync_error_training_open"] = "This shop already has a training request open. Cancel it first, or wait until it's done.";
$lang["rpos_sync_error_not_cancelled"] = "That training request can't be cancelled any more. Ask Radiance for help.";
$lang["rpos_sync_error_not_fixed"] = "Nothing was changed. Check the punch and the reason, then try again.";
$lang["rpos_sync_error_own_phone"] = "You can't approve your own phone. Ask another owner or admin.";
$lang["rpos_sync_error_passkey"] = "That passkey didn't sign you in. Try again, or use your password.";
$lang["rpos_sync_error_challenge"] = "The passkey check took too long or was already used. Try again.";
$lang["rpos_sync_error_no_passkey"] = "There's no passkey for this person in this shop. Sign in with the password.";
$lang["rpos_sync_error_page"] = "That page can't be opened from the app. Update the app.";
$lang["rpos_sync_error_new_password"] = "The password given when this shop was made must be replaced. Choose a new one only you know.";
$lang["rpos_sync_error_not_due"] = "Your password doesn't need to be replaced. Sign in with it.";
$lang["rpos_sync_error_other"] = "Something went wrong. Try again.";
