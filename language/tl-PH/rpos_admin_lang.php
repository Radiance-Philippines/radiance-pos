<?php
// Ang sinasabi ng radiance-pos sa admin.radianceph.com tungkol sa Settings at server file ng isang shop (#98:
// tools/shop-config.php, modules/config/lib/Fields.php, core/ServerFile.php). Pareho ang mga key at ayos sa en-US.
$lang["rpos_admin_box_value"] = "Ang %s ay Oo (1) o Hindi (0) lang.";
$lang["rpos_admin_changed_since"] = "Binago ang %1\$s sa shop matapos gawin ang page na ito: “%2\$s” na ito ngayon. Buksan ulit ang page, saka gawin ang pagbabago.";
$lang["rpos_admin_empty"] = "(walang laman)";
$lang["rpos_admin_env_about_base_url"] = "Ang address ng shop. Dito ginagawa ang bawat link, page at sign-in ng shop: https://, isang website ng radianceph.com, saka /ang address ng shop/.";
$lang["rpos_admin_env_about_db"] = "Kung nasaan ang database ng shop. Humihinto ang shop kapag mali ito, kaya sa server lang ito binabago.";
$lang["rpos_admin_env_about_env"] = "live para sa bawat shop. Sa dev, kahit sino ay makakapag-sign in nang walang password, at ang local ay para lang sa kopya sa isang computer, kaya live lang ang maaaring itakda rito.";
$lang["rpos_admin_env_about_live_hub"] = "on: mula sa live hub ng Radiance ang mga notice, chat at live na linya ng mga screen ng shop. off: mula sa shop mismo (mas mabagal; walang nawawala).";
$lang["rpos_admin_env_about_live_streams"] = "Ilang live na screen ang sabay na bukas para sa lahat ng shop ng account. Limit ito ng buong account, kaya sa server lang ito binabago.";
$lang["rpos_admin_env_about_mail_capture"] = "Isang folder na tumatanggap ng mga email ng shop bilang file sa halip na ipadala: para lang sa kopya sa isang computer. Hindi ito binabago mula sa admin.";
$lang["rpos_admin_env_about_other"] = "Binabasa ng shop o ng mga tool ng Radiance; sa server lang ito binabago.";
$lang["rpos_admin_env_about_radiance_linked"] = "true habang ang Radiance Store ang humahawak sa mga item ng shop: sa Store ginagawa ang receivings at pagbabago ng item, dito pa rin ang pagbebenta. false: ang shop ang humahawak sa sarili nitong mga item.";
$lang["rpos_admin_env_about_radiance_sync_allow_ips"] = "Ang mga address na pinapayagang tumawag sa Radiance Store bridge, hiwalay sa kuwit. Walang laman: kahit anong address na may pirma ng bridge.";
$lang["rpos_admin_env_about_radiance_sync_enabled"] = "Binubuksan ng true ang Radiance Store bridge (isang may-pirma at read-only na kopya ng shop para sa Store). Sarado ito hangga't wala ang secret nito, na sa server lang itinatakda.";
$lang["rpos_admin_env_about_secret"] = "Isang secret (key, password o token): hindi kailanman ipinapakita o binabago mula sa admin.";
$lang["rpos_admin_env_bad_value"] = "%s: may espasyo, quote o character ang value na hindi kaya ng server file.";
$lang["rpos_admin_env_base_url"] = "Ang BASE_URL ay dapat ang address ng shop: https://, isang website ng radianceph.com, saka /%1\$s/ (halimbawa https://posv3.radianceph.com/%1\$s/). Kapag iba, sira ang bawat link ng shop.";
$lang["rpos_admin_env_base_url_host"] = "Walang folder para sa /%2\$s/ ang %1\$s: sa %3\$s nakalagay ang shop. Masisira ito kapag itinuro sa iba.";
$lang["rpos_admin_env_choice"] = "Ang %1\$s ay %2\$s lang.";
$lang["rpos_admin_env_confirm"] = "I-type ang address ng shop, %s, para baguhin ang server file nito.";
$lang["rpos_admin_env_ips"] = "Ang RADIANCE_SYNC_ALLOW_IPS ay mga IP address na hiwalay sa kuwit, o wala.";
$lang["rpos_admin_env_live_only"] = "Live lang ang ENV: sa dev, kahit sino ay makakapag-sign in, at ang local ay para lang sa kopya sa isang computer.";
$lang["rpos_admin_env_missing"] = "wala sa file";
$lang["rpos_admin_env_not_editable"] = "Hindi binabago ang %s mula sa admin: humihinto ang shop kapag mali ito. Sa server lang ito binabago.";
$lang["rpos_admin_env_secret"] = "Secret ang %s: hindi kailanman ipinapakita o binabago mula sa admin.";
$lang["rpos_admin_env_write_failed"] = "Hindi naisulat ang server file (%s). Walang binago.";
$lang["rpos_admin_log_failed"] = "Na-save, pero hindi naidagdag ang pagbabago sa %s.";
$lang["rpos_admin_no"] = "Hindi";
$lang["rpos_admin_not_editable"] = "Hindi binabago ang %s mula sa admin: baguhin ito sa sariling Settings ng shop.";
$lang["rpos_admin_not_text"] = "%s: dapat text ang value.";
$lang["rpos_admin_nothing"] = "Walang babaguhin: ganito na ang mga value ng shop.";
$lang["rpos_admin_request_bad"] = "Hindi mabasa ang request: %s.";
$lang["rpos_admin_save_failed"] = "Hindi na-save ang pagbabago (%s). Walang binago.";
$lang["rpos_admin_tab_other"] = "Iba pa";
$lang["rpos_admin_yes"] = "Oo";
