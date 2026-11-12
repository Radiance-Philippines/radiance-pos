<?php

// The time clock (#173, modules/clock): the PC's QR and setting a PC up. Same keys, same order as tl-PH/rpos_clock_lang.php.
$lang["rpos_clock_title"] = "Time clock";
$lang["rpos_clock_lead"] = "The QR people scan with their own linked phone to time in and out. It changes every 30 seconds and shows only on the PC you set here, so no one can time in from home.";
$lang["rpos_clock_how_1"] = "On the PC at the branch's door or counter, choose the branch and tap Use this PC.";
$lang["rpos_clock_how_2"] = "With your phone at the branch, open the app's Time clock and set the branch's spot, once.";
$lang["rpos_clock_how_3"] = "Each person links their own phone in their Profile > My phone, and an owner or admin approves it in Office > Phones. They time in by scanning the QR on this PC.";
$lang["rpos_clock_no_key"] = "This shop can't have a time clock yet: its server file has no encryption key. Radiance sets it; ask us.";
$lang["rpos_clock_this_pc"] = "This PC is the time clock of %1";
$lang["rpos_clock_open"] = "Open the time clock";
$lang["rpos_clock_stop"] = "Stop using this PC";
$lang["rpos_clock_branch"] = "Branch";
$lang["rpos_clock_name"] = "Which PC (optional)";
$lang["rpos_clock_name_example"] = "Front counter";
$lang["rpos_clock_use"] = "Use this PC as the time clock";
$lang["rpos_clock_not_here"] = "This PC isn't a time clock. The shop's owner or an admin sets one up here.";
$lang["rpos_clock_sign_in"] = "Sign in to set it up";
$lang["rpos_clock_kiosk_title"] = "Time in · Time out";
$lang["rpos_clock_kiosk_how"] = "Open Radiance Kasama on your phone, tap Time clock, and scan this QR.";
$lang["rpos_clock_kiosk_off"] = "No connection to the shop. Trying again…";
$lang["rpos_clock_qr_label"] = "The time clock QR";
// on the POS itself (#202): the top bar's Time clock and its one-minute dialog
$lang["rpos_clock_button"] = "Time clock";
$lang["rpos_clock_dialog_left"] = "Closes by itself in %1 s";
$lang["rpos_clock_close"] = "Close";
// the shop's time clock off (#210, Settings > Time clock): what its pages say instead
$lang["rpos_clock_off_lead"] = "The time clock is off in this shop.";
$lang["rpos_clock_off_what"] = "While it's off, no one can time in or out, and the QR on the sign-in page, the top bar's Time clock and the timesheet are hidden. Past clock-ins are kept, and show again once it's turned back on.";
$lang["rpos_clock_off_owner"] = "You can turn it on in Settings > Time clock.";
$lang["rpos_clock_off_turn_on"] = "Turn it on in Settings";
$lang["rpos_clock_off_ask"] = "Ask the owner, or whoever has Settings, to turn it on in Settings > Time clock.";
$lang["rpos_clock_off_sign_in"] = "Sign in";
// Radiance Kasama retired (#344, core/Phones::RETIRED): phones can't time in until the Radiance POS app for Android has it
$lang["rpos_clock_paused_title"] = "Time clock paused";
$lang["rpos_clock_paused"] = "Radiance Kasama is being replaced, so phones can't time in for now. Time in with the Radiance POS app for Android when it's ready.";
$lang["rpos_clock_paused_kept"] = "Everyone's hours, fixes and branch spots are kept in Office > Time clock.";
