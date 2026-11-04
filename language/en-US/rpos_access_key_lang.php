<?php
/* Access keys (#213, core/AccessKey; owner, 2026-11-03/04): a time-limited key from admin.radianceph.com that signs its
 * holder in by itself, as the key's label, with the owner's rights, even while the shop is closed. "Have an access key?"
 * on the closed page (in English and Taglish there) and the sign-in page, the bar of a key's session, and its refusals.
 * Same keys, same order in tl-PH. */

$lang["rpos_access_key_have"] = "Have an access key?";
$lang["rpos_access_key_lead"] = "A key from Radiance signs you in by itself, with no username or password. Type it as it was given to you.";
$lang["rpos_access_key_field"] = "Access key";
$lang["rpos_access_key_go"] = "Sign in with the key";

// a key refused: wrong (or not a key at all), expired, turned off, too many tries, the shop on maintenance
$lang["rpos_access_key_wrong"] = "That key didn't work. A key starts with RAK- and has 6 groups of 5 letters and numbers. Check it and try again.";
$lang["rpos_access_key_expired"] = "This access key has expired. Ask Radiance for a new one.";
$lang["rpos_access_key_revoked"] = "This access key was turned off by Radiance.";
$lang["rpos_access_key_limited"] = "Too many tries from this connection. Try again in %1 minutes.";
$lang["rpos_access_key_maintenance"] = "This shop is being updated by Radiance. Access keys work again once it is back.";
$lang["rpos_access_key_failed"] = "The key is good, but the sign-in could not be finished. Try again in a moment.";

// a key's session that ended: the holder is signed out at once, and the next page says why
$lang["rpos_access_key_ended_expired"] = "Your access key has expired, so you were signed out.";
$lang["rpos_access_key_ended_revoked"] = "Your access key was turned off by Radiance, so you were signed out.";
$lang["rpos_access_key_ended_gone"] = "Your access key no longer works, so you were signed out.";

// the bar on every page of a key's session
$lang["rpos_access_key_banner"] = "Signed in with an access key:";
$lang["rpos_access_key_until"] = "Access ends %1";
$lang["rpos_access_key_left_days"] = "%1 days %2 h left";
$lang["rpos_access_key_left_hours"] = "%1 h %2 min left";
$lang["rpos_access_key_left_minutes"] = "%1 min left";
$lang["rpos_access_key_left_soon"] = "less than a minute left";
$lang["rpos_access_key_sign_out"] = "Sign out";

// what a key's sign-in is not: an employee with a password
$lang["rpos_access_key_no_password"] = "You signed in with an access key from Radiance. It has no password.";
$lang["rpos_access_key_no_employee"] = "This is an access key's sign-in from Radiance, not one of the shop's employees. It is managed in the admin.";
