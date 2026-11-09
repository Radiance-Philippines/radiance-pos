<?php

// Devices (radiance-pos-apps#6, modules/devices): the devices paired with the shop, in Office. Same keys, same order as
// tl-PH/rpos_devices_lang.php.
$lang["rpos_devices_title"] = "Devices";
$lang["rpos_devices_lead"] = "The devices that run the Radiance POS app for this shop. Each is paired once with a code from here. It keeps selling without the internet and sends its sales here every few seconds while it's online.";
$lang["rpos_devices_how_1"] = "Install the Radiance POS app on the device and open it.";
$lang["rpos_devices_how_2"] = "In its setup, type the shop's link, then the code Pair a device shows here (it works for 10 minutes, once).";
$lang["rpos_devices_how_3"] = "Sign in on the device with your own username and password. It downloads the shop and is ready to sell.";
$lang["rpos_devices_pair"] = "Pair a device";
$lang["rpos_devices_failed"] = "The code couldn't be made just now. Try again.";
$lang["rpos_devices_code_title"] = "Type this code on the device";
$lang["rpos_devices_code_help"] = "In the app's setup, at Pair this device. It works for %1 minutes, once.";
$lang["rpos_devices_code_once"] = "Don't send it to anyone: it pairs one device with your shop. Show it on this screen only.";
$lang["rpos_devices_code_log"] = "a pairing code, good for %1 minutes";
$lang["rpos_devices_none"] = "No device is paired yet. Pair the first one with Pair a device.";
$lang["rpos_devices_unnamed"] = "Device %1";
$lang["rpos_devices_platform_windows"] = "Windows PC";
$lang["rpos_devices_platform_android"] = "Phone or tablet";
$lang["rpos_devices_platform_other"] = "Device";
$lang["rpos_devices_key_tpm"] = "Says its key is in its security chip (TPM): not proven";
$lang["rpos_devices_key_software"] = "Says it has a software key (no security chip)";
$lang["rpos_devices_key_strongbox"] = "Says its key is in its security chip (StrongBox): not proven";
$lang["rpos_devices_key_tee"] = "Says its key is in the device's secure hardware (TEE): not proven";
$lang["rpos_devices_paired_on"] = "paired %1 by %2";
$lang["rpos_devices_synced"] = "last sync %1";
$lang["rpos_devices_never_synced"] = "not synced yet";
$lang["rpos_devices_stale"] = "Not synced since %1";
$lang["rpos_devices_checked"] = "%1 sales checked";
$lang["rpos_devices_mismatch"] = "%1 sale(s) POS v3 worked out differently. Each stays as it was issued; see Office > Activity log (Register mismatch).";
$lang["rpos_devices_problem"] = "Problem on %1: %2";
$lang["rpos_devices_revoke"] = "Unpair";
$lang["rpos_devices_revoke_confirm"] = "Unpair %1? It stops syncing at once. Its sales already sent stay.";
$lang["rpos_devices_revoked"] = "Unpaired. That device can't sync with this shop now.";
$lang["rpos_devices_revoked_chip"] = "Unpaired %1";
$lang["rpos_devices_refused"] = "Devices are paired by the shop's owner or admin (the Employees permission).";
$lang["rpos_devices_copies_full"] = "The devices' copies of the shop take %1 MB of the %2 MB this shop may use, so no device can download the shop again until there is room. Nothing is deleted: ask Radiance to move the old copies off the server.";
$lang["rpos_devices_unlock_on"] = "Fingerprint unlock: on";
$lang["rpos_devices_unlock_off"] = "Fingerprint unlock: off";
$lang["rpos_devices_unlock_turn_on"] = "Allow fingerprint unlock";
$lang["rpos_devices_unlock_turn_off"] = "Stop fingerprint unlock";
$lang["rpos_devices_unlock_saved_on"] = "Its people may now unlock it with their fingerprint or face.";
$lang["rpos_devices_unlock_saved_off"] = "Fingerprint unlock is off here: its people use their password.";
