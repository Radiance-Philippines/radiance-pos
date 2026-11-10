<?php

// Ang sync ng Radiance POS apps sa shop (radiance-pos-apps#6, modules/sync): ang mga sagot sa isang device. Parehong
// keys, parehong ayos ng en-US/rpos_sync_lang.php.
$lang["rpos_sync_error_body"] = "Hindi mabasa ang request. I-update ang app at subukan ulit.";
$lang["rpos_sync_error_unknown"] = "May hiningi ang app na wala sa shop na ito. I-update ang POS v3 o ang app.";
$lang["rpos_sync_error_code"] = "Hindi pairing code ng shop na ito iyan. Gumawa ng bago sa Office > Mga device > I-pair ang device.";
$lang["rpos_sync_error_code_used"] = "Nagamit na ang code. Gumawa ng bago sa Office > Mga device > I-pair ang device.";
$lang["rpos_sync_error_code_expired"] = "Lampas 10 minuto na ang code. Gumawa ng bago sa Office > Mga device > I-pair ang device.";
$lang["rpos_sync_error_public_key"] = "Hindi mabasa ang key ng device na ito. Subukang i-pair ulit.";
$lang["rpos_sync_error_schema"] = "Mas luma ang app na ito kaysa sa POS v3 ng shop. I-update ang app, saka subukan ulit.";
$lang["rpos_sync_error_unsigned"] = "Hindi naka-pair sa shop ang device na ito. I-pair ito gamit ang code mula sa Office > Mga device.";
$lang["rpos_sync_error_clock"] = "Mali ang orasan ng device na ito. Gawing automatic ang petsa at oras, saka subukan ulit.";
$lang["rpos_sync_error_unpaired"] = "Hindi naka-pair sa shop ang device na ito. I-pair ito gamit ang code mula sa Office > Mga device.";
$lang["rpos_sync_error_revoked"] = "Tinanggal ang pairing ng device na ito sa Office > Mga device. Pakiusapan ang may-ari na i-pair ito ulit.";
$lang["rpos_sync_error_signature"] = "Hindi mapatunayan ng device na ito na ito ang naka-pair. I-pair ulit gamit ang code mula sa Office > Mga device.";
$lang["rpos_sync_error_replay"] = "Dalawang beses itong naipadala. Isang beses lang itong ginawa.";
$lang["rpos_sync_error_login"] = "Mali ang username o ang password.";
$lang["rpos_sync_error_wait"] = "Sobrang daming maling password sa device na ito. Maghintay ng 10 minuto, saka subukan ulit.";
$lang["rpos_sync_error_unpaid"] = "Naka-off ang subscription ng shop, kaya walang makakapag-sign in ngayon. Pakiusapan ang may-ari.";
$lang["rpos_sync_error_stopped"] = "Naka-maintenance o sarado ang shop. Subukan ulit mamaya.";
$lang["rpos_sync_error_shop_maintenance"] = "Naka-maintenance ang shop. Subukan ulit pagkalipas ng ilang minuto.";
$lang["rpos_sync_error_shop_ban"] = "Sarado ang shop. Pakiusapan ang may-ari.";
$lang["rpos_sync_error_chain"] = "Hindi tugma ang records ng device na ito sa nasa shop. Walang naipadala. Nasabihan na ang Radiance at ang may-ari.";
$lang["rpos_sync_error_refused"] = "May pagbabago mula sa device na ito na hindi tinanggap ng shop. Walang naipadala. Makikita ng may-ari ang dahilan sa Office > Mga device.";
$lang["rpos_sync_error_linked"] = "Sa Radiance Store nakatago ang mga item at ang receiving ng shop na ito. Doon gawin ang pagbabagong iyan.";
$lang["rpos_sync_error_copy"] = "Hindi magawa ang kopya ng shop ngayon. Subukan ulit pagkalipas ng isang minuto.";
$lang["rpos_sync_error_no_copy"] = "Wala na ang kopyang iyan ng shop. Simulan ulit ang download.";
$lang["rpos_sync_error_person"] = "Kailangan munang may mag-sign in sa device na ito sa server ng shop (gamit ang username at password niya), saka ito magsi-sync ulit.";
$lang["rpos_sync_error_copy_wait"] = "Humingi ang device na ito ng bagong kopya ng shop kani-kanina lang. Maghintay ng 10 minuto, saka subukan ulit.";
$lang["rpos_sync_error_copies_full"] = "Wala nang lugar sa server ng shop para sa mga kopya ng shop ng mga device. Makikita ito ng may-ari sa Office > Mga device; magpatulong sa Radiance para magkalugar.";
$lang["rpos_sync_error_too_old"] = "Napakatagal na nawala ang device na ito kaya wala na sa shop ang lahat ng pagbabagong hindi nito nakuha. Kailangang i-download ulit ang kopya ng shop: i-unpair ito sa Office > Mga device at i-pair ulit.";
$lang["rpos_sync_error_too_old_schema"] = "Na-update ang shop, at kailangan ng device na ito ng bagong kopya nito. Panatilihing online habang dina-download ang bagong kopya.";
$lang["rpos_sync_error_grant"] = "Wala sa account mo ang bahaging ito ng Opisina. Hilingin sa may-ari: Opisina > Mga tauhan > ang pangalan mo > Mga permission.";
$lang["rpos_sync_error_not_found"] = "Wala na iyon. Hilahin pababa para i-refresh ang listahan.";
$lang["rpos_sync_error_invalid"] = "May mga detalyeng kailangang ayusin. Tingnan ang mga may marka.";
$lang["rpos_sync_error_clock_off"] = "Naka-off ang Time clock sa shop na ito. Pakiusapan ang Radiance support na i-on ito sa Mga setting > Time clock.";
$lang["rpos_sync_error_training_open"] = "May bukas nang training request ang shop na ito. I-cancel muna iyon, o hintaying matapos.";
$lang["rpos_sync_error_not_cancelled"] = "Hindi na pwedeng i-cancel ang training request na iyon. Magpatulong sa Radiance.";
$lang["rpos_sync_error_not_fixed"] = "Walang nabago. Tingnan ang punch at ang dahilan, saka subukan ulit.";
$lang["rpos_sync_error_own_phone"] = "Hindi mo pwedeng i-approve ang sarili mong phone. Magpa-approve sa ibang owner o admin.";
$lang["rpos_sync_error_passkey"] = "Hindi ka na-sign in ng passkey na iyon. Subukan ulit, o gamitin ang password mo.";
$lang["rpos_sync_error_challenge"] = "Natagalan o nagamit na ang pagtingin sa passkey. Subukan ulit.";
$lang["rpos_sync_error_no_passkey"] = "Walang passkey ang taong ito sa shop na ito. Mag-sign in gamit ang password.";
$lang["rpos_sync_error_page"] = "Hindi mabubuksan ang page na iyon mula sa app. I-update ang app.";
$lang["rpos_sync_error_new_password"] = "Kailangang palitan ang password na ibinigay noong ginawa ang shop na ito. Pumili ng bago na ikaw lang ang nakakaalam.";
$lang["rpos_sync_error_not_due"] = "Hindi kailangang palitan ang password mo. Mag-sign in gamit ito.";
$lang["rpos_sync_error_other"] = "May nangyaring mali. Subukan ulit.";
