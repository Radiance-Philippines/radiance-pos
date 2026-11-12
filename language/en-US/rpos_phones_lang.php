<?php

// Phones (#172, #194, modules/phones; the Profile's My phone, modules/home): each person links their own phone, an owner
// or admin approves it. Same keys, same order as tl-PH/rpos_phones_lang.php.
$lang["rpos_phones_title"] = "Phones";
$lang["rpos_phones_lead"] = "Each person links their own phone, in their Profile (their name at the top) > My phone, and an owner or admin approves it here. Their phone then scans for their PC, checks prices, counts stock, and clocks them in and out, signed by a key inside that phone that can't be copied.";
$lang["rpos_phones_how_1"] = "The person installs Radiance Kasama on their phone.";
$lang["rpos_phones_how_2"] = "Signed in as themselves, they open Profile (their name at the top) > My phone > Link my phone, and scan the QR with the app.";
$lang["rpos_phones_how_3"] = "Their phone waits here: approve it, or reject it. One phone per person: an approved new one unlinks the first.";
$lang["rpos_phones_none"] = "No phone";
$lang["rpos_phones_proven"] = "Proven phone";
$lang["rpos_phones_scan_only"] = "Scan only: this phone couldn't prove itself, so it can't clock in";
$lang["rpos_phones_linked_on"] = "linked %1";
$lang["rpos_phones_seen"] = "last used %1";
$lang["rpos_phones_waiting"] = "Waiting for approval";
$lang["rpos_phones_asked_on"] = "asked %1";
$lang["rpos_phones_approve"] = "Approve";
$lang["rpos_phones_reject"] = "Reject";
$lang["rpos_phones_reject_confirm"] = "Reject %1's phone? It won't work for this shop.";
$lang["rpos_phones_approved"] = "Approved. %1's phone works now.";
$lang["rpos_phones_rejected"] = "Rejected. That phone can't do anything for this shop.";
$lang["rpos_phones_own_waiting"] = "Your own phone: another owner or admin approves it.";
$lang["rpos_phones_unlink"] = "Unlink";
$lang["rpos_phones_unlink_confirm"] = "Unlink %1's phone? It stops working at once.";
$lang["rpos_phones_unlinked"] = "Unlinked. That phone can't do anything for this shop now.";
$lang["rpos_phones_refused"] = "Phones are approved by the shop's owner or admin (the Employees permission). Link your own phone in your Profile (your name at the top) > My phone.";
$lang["rpos_phones_alerts_on"] = "gets alerts";
$lang["rpos_phones_alerts_off"] = "no alerts yet (open the app once)";
$lang["rpos_phones_test"] = "Send a test alert";
$lang["rpos_phones_test_sent"] = "Test alert sent. It should be on the phone in a few seconds.";
$lang["rpos_phones_test_failed"] = "This phone doesn't take alerts yet: open the app on it once.";
$lang["rpos_phones_notice_title"] = "Phone waiting for approval: %1";
$lang["rpos_phones_notice_message"] = "%1 linked a phone (%2). Approve or reject it in Office > Phones.";
$lang["rpos_phones_mine"] = "My phone";
$lang["rpos_phones_mine_none"] = "No phone linked yet. Link yours to scan for your PC, check prices, count stock and use the time clock on it.";
$lang["rpos_phones_mine_none_no_clock"] = "No phone linked yet. Link yours to scan for your PC, check prices and count stock.";
$lang["rpos_phones_mine_waiting"] = "Waiting for an owner or admin to approve it.";
$lang["rpos_phones_mine_how"] = "Install Radiance Kasama, tap Link my phone, then in the app tap Link this phone and scan the QR.";
$lang["rpos_phones_mine_link"] = "Link my phone";
$lang["rpos_phones_mine_link_new"] = "Link a new phone";
$lang["rpos_phones_mine_unlink"] = "Unlink my phone";
$lang["rpos_phones_mine_unlink_confirm"] = "Unlink your phone? It stops working for this shop at once.";
$lang["rpos_phones_mine_unlinked"] = "Unlinked. Your phone can't do anything for this shop now.";
$lang["rpos_phones_mine_failed"] = "Your phone couldn't be linked just now. Try again.";
$lang["rpos_phones_qr_label"] = "QR to link your phone";
$lang["rpos_phones_qr_title"] = "Scan this with your phone";
$lang["rpos_phones_qr_help"] = "In Radiance Kasama: Link this phone. The QR works for %1 minutes.";
$lang["rpos_phones_qr_approval"] = "Then an owner or admin approves it on the Phones page.";
$lang["rpos_phones_qr_alone"] = "No one else here can approve it, so it works as soon as it's linked.";
$lang["rpos_phones_qr_once"] = "It links one phone, once. Don't send it to anyone: show it on this screen only.";
// Radiance Kasama retired (#344, core/Phones::RETIRED): Office > Phones, Profile's My phone and their refusals
$lang["rpos_phones_retired_lead"] = "The phones your people linked with Radiance Kasama. Unlink any you no longer need.";
$lang["rpos_phones_retired_note"] = "Radiance Kasama is being replaced by the Radiance POS app for Android. No new phone can be linked, and the phones linked already can't scan, check prices, count stock or time in for now.";
$lang["rpos_phones_retired_kept"] = "Nothing is deleted: the phones, everyone's hours, fixes and branch spots are kept.";
$lang["rpos_phones_retired_refused"] = "Phones can't be approved now: Radiance Kasama is being replaced by the Radiance POS app for Android.";
$lang["rpos_phones_mine_retired"] = "Radiance Kasama is being replaced by the Radiance POS app for Android, so no new phone can be linked for now.";
