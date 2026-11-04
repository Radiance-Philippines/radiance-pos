<?php
/* Access keys (#213, core/AccessKey; owner, 2026-11-03/04): a time-limited key from admin.radianceph.com that signs its
 * holder in by itself, as the key's label, with the owner's rights, even while the shop is closed. "Have an access key?"
 * on the closed page (in English and Taglish there) and the sign-in page, the bar of a key's session, and its refusals.
 * Same keys, same order as en-US. */

$lang["rpos_access_key_have"] = "May access key ka ba?";
$lang["rpos_access_key_lead"] = "Ang key mula sa Radiance na mismo ang magsa-sign in sa iyo, walang username o password. I-type ito gaya ng pagkabigay sa iyo.";
$lang["rpos_access_key_field"] = "Access key";
$lang["rpos_access_key_go"] = "Mag-sign in gamit ang key";

// a key refused: wrong (or not a key at all), expired, turned off, too many tries, the shop on maintenance
$lang["rpos_access_key_wrong"] = "Hindi gumana ang key na iyan. Nagsisimula ang key sa RAK- at may 6 na grupo ng tig-5 letra at numero. Tingnan at subukan ulit.";
$lang["rpos_access_key_expired"] = "Expired na ang access key na ito. Humingi ng bago sa Radiance.";
$lang["rpos_access_key_revoked"] = "Pinatay na ng Radiance ang access key na ito.";
$lang["rpos_access_key_limited"] = "Sobrang daming subok mula sa connection na ito. Subukan ulit pagkalipas ng %1 minuto.";
$lang["rpos_access_key_maintenance"] = "Inaayos pa ng Radiance ang tindahang ito. Gagana ulit ang mga access key pagbalik nito.";
$lang["rpos_access_key_failed"] = "Tama ang key, pero hindi natapos ang pag-sign in. Subukan ulit maya-maya.";

// a key's session that ended: the holder is signed out at once, and the next page says why
$lang["rpos_access_key_ended_expired"] = "Expired na ang access key mo, kaya na-sign out ka.";
$lang["rpos_access_key_ended_revoked"] = "Pinatay ng Radiance ang access key mo, kaya na-sign out ka.";
$lang["rpos_access_key_ended_gone"] = "Hindi na gumagana ang access key mo, kaya na-sign out ka.";

// the bar on every page of a key's session
$lang["rpos_access_key_banner"] = "Naka-sign in gamit ang access key:";
$lang["rpos_access_key_until"] = "Matatapos ang access sa %1";
$lang["rpos_access_key_left_days"] = "%1 araw at %2 oras pa";
$lang["rpos_access_key_left_hours"] = "%1 oras at %2 min pa";
$lang["rpos_access_key_left_minutes"] = "%1 min pa";
$lang["rpos_access_key_left_soon"] = "wala nang isang minuto";
$lang["rpos_access_key_sign_out"] = "Mag-sign out";

// what a key's sign-in is not: an employee with a password
$lang["rpos_access_key_no_password"] = "Nag-sign in ka gamit ang access key mula sa Radiance. Wala itong password.";
$lang["rpos_access_key_no_employee"] = "Sign-in ito ng access key mula sa Radiance, hindi isa sa mga empleyado ng tindahan. Sa admin ito inaayos.";
