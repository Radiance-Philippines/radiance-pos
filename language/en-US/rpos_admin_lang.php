<?php
// What radiance-pos tells admin.radianceph.com about a shop's Settings and server file (#98: tools/shop-config.php,
// modules/config/lib/Fields.php, core/ServerFile.php). The admin is in English; tl-PH has the same keys in the same order.
$lang["rpos_admin_box_value"] = "%s takes Yes (1) or No (0).";
$lang["rpos_admin_changed_since"] = "%1\$s was changed in the shop after this page was made: it is now “%2\$s”. Open the page again, then make your change.";
$lang["rpos_admin_empty"] = "(empty)";
$lang["rpos_admin_env_about_base_url"] = "The shop's address. Every link, page and sign-in of the shop is made from it: https://, a radianceph.com website, then /the shop's address/.";
$lang["rpos_admin_env_about_db"] = "Where the shop's database is. A wrong value stops the shop, so it is changed only on the server.";
$lang["rpos_admin_env_about_env"] = "live for every shop. dev would sign anyone in without a password and local is only for a copy on a computer, so it is never set to anything but live.";
$lang["rpos_admin_env_about_live_hub"] = "on: the shop's screens get their notices, chat and live lines from Radiance's live hub. off: from the shop itself (slower; nothing is lost).";
$lang["rpos_admin_env_about_live_streams"] = "How many live screens are open at once for every shop on the account. It is the whole account's limit, so it is changed only on the server.";
$lang["rpos_admin_env_about_mail_capture"] = "A folder that receives the shop's emails as files instead of sending them: for a copy on a computer only. Never changed from the admin.";
$lang["rpos_admin_env_about_other"] = "Read by the shop or by Radiance's tools; changed only on the server.";
$lang["rpos_admin_env_about_radiance_linked"] = "true while Radiance Store manages the shop's items: receivings and item changes are done in Store, selling goes on here. false: the shop manages its own items.";
$lang["rpos_admin_env_about_radiance_sync_allow_ips"] = "The addresses allowed to call the Radiance Store bridge, separated by commas. Empty: any address with the bridge's signature.";
$lang["rpos_admin_env_about_radiance_sync_enabled"] = "true opens the Radiance Store bridge (a signed, read-only copy of the shop for Store). It stays closed without its secret, which is set only on the server.";
$lang["rpos_admin_env_about_secret"] = "A secret (a key, a password or a token): never shown or changed from the admin.";
$lang["rpos_admin_env_bad_value"] = "%s: the value has a space, a quote or a character the server file cannot hold.";
$lang["rpos_admin_env_base_url"] = "BASE_URL must be the shop's address: https://, a radianceph.com website, then /%1\$s/ (for example https://posv3.radianceph.com/%1\$s/). Anything else breaks every link of the shop.";
$lang["rpos_admin_env_base_url_host"] = "%1\$s has no folder for /%2\$s/: the shop is served from %3\$s. Pointing it elsewhere would break it.";
$lang["rpos_admin_env_choice"] = "%1\$s takes %2\$s.";
$lang["rpos_admin_env_confirm"] = "Type the shop's address, %s, to change its server file.";
$lang["rpos_admin_env_ips"] = "RADIANCE_SYNC_ALLOW_IPS takes IP addresses separated by commas, or nothing.";
$lang["rpos_admin_env_live_only"] = "ENV stays live: dev would sign anyone in, and local is only for a copy on a computer.";
$lang["rpos_admin_env_missing"] = "not in the file";
$lang["rpos_admin_env_not_editable"] = "%s is not changed from the admin: a wrong value stops the shop. It is changed only on the server.";
$lang["rpos_admin_env_secret"] = "%s is a secret: it is never shown or changed from the admin.";
$lang["rpos_admin_env_write_failed"] = "The server file could not be written (%s). Nothing was changed.";
$lang["rpos_admin_log_failed"] = "Saved, but the change could not be added to %s.";
$lang["rpos_admin_no"] = "No";
$lang["rpos_admin_not_editable"] = "%s is not changed from the admin: change it in the shop's own Settings.";
$lang["rpos_admin_not_text"] = "%s: the value must be text.";
$lang["rpos_admin_nothing"] = "Nothing to change: the shop already has these values.";
$lang["rpos_admin_request_bad"] = "The request could not be read: %s.";
$lang["rpos_admin_save_failed"] = "The change could not be saved (%s). Nothing was changed.";
$lang["rpos_admin_tab_other"] = "Other";
$lang["rpos_admin_yes"] = "Yes";
