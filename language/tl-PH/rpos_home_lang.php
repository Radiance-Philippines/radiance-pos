<?php
/* radiance-pos's own wording for modules/home (the top bar's Profile, My Remittance and Notice board), modules/notices
 * (the base lines are in radiance_lang.php, notices_lang.php, employees_lang.php and common_lang.php). The first
 * two are lines that employees_lang.php and radiance_lang.php do not have yet. Same keys, same order in en-US. */

$lang["rpos_home_mismatch_error"] = "Ang sarili mong account lang ang mapapalitan mo.";
$lang["rpos_home_notice_show_more"] = "Ipakita pa (%1 pa)";
$lang["rpos_home_too_long"] = "Masyadong mahaba ang %s (hanggang %s character lang).";
$lang["rpos_home_text_too_long"] = "Masyadong mahaba ang %s.";
$lang["rpos_home_notice_all"] = "Lahat";
$lang["rpos_home_notice_target_employees"] = "Mga piniling tauhan";
$lang["rpos_home_nothing_selected"] = "Walang napili";
$lang["rpos_home_notice_not_employee"] = "Pumili ng tauhan mula sa listahan.";
$lang["rpos_home_notice_not_your_location"] = "Pumili ng lokasyon mula sa listahan.";
$lang["rpos_home_notices_successful_adding"] = "Naidagdag na ang";
$lang["rpos_home_notices_error_adding_updating"] = "Hindi na-save ang anunsyo:";
$lang["rpos_home_notices_none_selected"] = "Wala kang napiling anunsyong buburahin.";
$lang["rpos_home_notices_cannot_be_deleted"] = "Hindi nabura ang mga napiling anunsyo.";
$lang["rpos_home_notice_acknowledged"] = "Nakumpirma na ang anunsyo.";
$lang["rpos_home_notice_acknowledge_failed"] = "Hindi nakumpirma ang anunsyo.";
$lang["rpos_home_notice_acknowledge_not_possible"] = "Hindi maaaring kumpirmahin ang anunsyong ito.";
$lang["rpos_home_notice_not_yours"] = "Hindi para sa iyo ang anunsyong ito.";

// the Home page's "Today" panels (owner, 2026-10-24)
$lang["rpos_home_today"] = "Ngayong araw";
$lang["rpos_home_my_sales"] = "Benta ko ngayong araw";
$lang["rpos_home_sales_count"] = "%1 na transaksyon";
$lang["rpos_home_sales_count_one"] = "1 transaksyon";
$lang["rpos_home_no_sales"] = "Wala pang benta ngayong araw.";
$lang["rpos_home_open_remittance"] = "Buksan ang Remittance ko";
$lang["rpos_home_notices"] = "Mga anunsyo";
$lang["rpos_home_open_board"] = "Buksan ang lahat ng anunsyo";
$lang["rpos_home_low_stock"] = "Paubos na stock";
$lang["rpos_home_low_stock_none"] = "Walang item na nasa reorder level o mas mababa pa.";
$lang["rpos_home_more_items"] = "at %1 pa";
$lang["rpos_home_see_report"] = "Tingnan ang report";
$lang["rpos_home_start_order"] = "Gumawa ng order";
$lang["rpos_home_expiring"] = "Malapit nang mag-expire";
$lang["rpos_home_expiring_none"] = "Walang stock na mag-e-expire sa susunod na 60 araw.";
$lang["rpos_home_expired"] = "Expired na";
$lang["rpos_home_panel_failed"] = "Hindi ito ma-load.";
$lang["rpos_home_sales_week"] = "Benta ng tindahan, huling 7 araw";
$lang["rpos_home_week_none"] = "Walang benta sa huling 7 araw.";
$lang["rpos_home_weekdays"] = "Lin,Lun,Mar,Miy,Huw,Biy,Sab";
$lang["rpos_home_top_items"] = "Pinakamabenta, huling 7 araw";
$lang["rpos_home_top_none"] = "Walang naibentang item sa huling 7 araw.";
$lang["rpos_home_sold"] = "%1 naibenta";
$lang["rpos_home_shop_today"] = "Benta ng tindahan ngayong araw";
$lang["rpos_home_shop_no_sales"] = "Wala pang benta ang tindahan ngayong araw.";
// the own week of a person who sees only their own sales (#96)
$lang["rpos_home_my_week"] = "Benta ko, huling 7 araw";
$lang["rpos_home_my_week_none"] = "Wala kang benta sa huling 7 araw.";

// the notice board's inventory, SRP and receiving cards (owner, 2026-10-24, #61)
$lang["rpos_home_notice_before"] = "Dati";
$lang["rpos_home_notice_after"] = "Ngayon";
$lang["rpos_home_notice_comment"] = "Komento";
$lang["rpos_home_notice_show_all"] = "Ipakita lahat (%1 item)";
$lang["rpos_home_notice_stock"] = "stock %1";
$lang["rpos_home_notice_acknowledged_by"] = "Kinumpirma ni %1";
$lang["rpos_home_notice_by"] = "Ginawa ni %1";
$lang["rpos_home_notice_change"] = "Binago";
$lang["rpos_home_notice_location"] = "Lokasyon";
$lang["rpos_home_notice_received_label"] = "Natanggap";
$lang["rpos_home_notice_item_gone"] = "Wala na sa Mga item";

// Update notices are kept for the months set in Settings > General; a notice to picked people is a chat message now
// (owner, 2026-10-25, #107)
$lang["rpos_home_notice_update_keep"] = "Itinatago ang mga Update na anunsyo nang %1 buwan, saka binubura. Nananatili ang mga memo, babala at System na anunsyo.";
$lang["rpos_home_notice_chat_hint"] = "Para sa iilang tao lang, padalhan sila ng mensahe sa Chat.";
$lang["rpos_home_notice_use_chat"] = "Hindi na rito ginagawa ang anunsyo para sa mga piniling tauhan. Padalhan sila ng mensahe sa Chat.";

// the Home tile of the Operations heatmap (#112)
$lang["rpos_home_operations"] = "Kailan nagbebenta ang tindahan";
$lang["rpos_home_operations_period"] = "huling 90 araw";
$lang["rpos_home_operations_suggest"] = "Mungkahing oras";
$lang["rpos_home_operations_none"] = "Walang benta sa huling 90 araw.";
$lang["rpos_home_operations_few"] = "Kulang pa ang kasaysayan para sa mungkahing oras.";
$lang["rpos_home_operations_busiest"] = "Pinakaabala: %1, %2 transaksyon kada araw sa karaniwan";
$lang["rpos_home_operations_fewer"] = "Kaunti";
$lang["rpos_home_operations_more"] = "Marami";
$lang["rpos_home_operations_grid"] = "Mga transaksyon ayon sa araw ng linggo at oras, huling 90 araw: binubuksan ang Heatmap ng operasyon";
$lang["rpos_home_operations_cell"] = "%1 %2: %3 transaksyon kada araw sa karaniwan";
$lang["rpos_home_operations_open"] = "Tingnan ang heatmap";
// the owner's setup checklist on Home (#158, Home_checklist)
$lang["rpos_home_check_title"] = "Listahan ni Sinag sa pag-setup";
$lang["rpos_home_check_lead"] = "Ilang bagay na kailangan pa ng shop. Mawawala ang bawat isa kapag tapos na.";
$lang["rpos_home_check_items_supplier"] = "Mga item na walang supplier: %1. Kailangan ito ng mga order sa supplier at ng pagsuri sa huling pag-stock-in.";
$lang["rpos_home_check_items_supplier_go"] = "Buksan ang Mga item";
$lang["rpos_home_check_suppliers_email"] = "Mga supplier na walang email: %1. Hindi maipapadala sa kanila ang order sa email.";
$lang["rpos_home_check_suppliers_email_go"] = "Buksan ang Mga supplier";
$lang["rpos_home_check_bir_device"] = "Hindi BIR machine ng shop ang PC na ito: walang BIR invoice number ang mga benta rito.";
$lang["rpos_home_check_bir_device_go"] = "Itakda ang PC na ito";
$lang["rpos_home_check_special_discounts"] = "Suriin kung aling kategorya ang sakop ng SC, PWD, NAAC at Solo Parent na discount: hanggang doon, sakop ang lahat.";
$lang["rpos_home_check_special_discounts_go"] = "Buksan ang Special discounts";
$lang["rpos_home_check_expense_category"] = "Wala pang kategorya ng gastos: kailangan ito ng bawat gastos.";
$lang["rpos_home_check_expense_category_go"] = "Magdagdag ng kategorya";
$lang["rpos_home_check_expenses_due"] = "May mga paulit-ulit na gastos na dapat bayaran: i-record ang bawat isa sa totoong halaga, o laktawan.";
$lang["rpos_home_check_expenses_due_go"] = "Buksan ang Mga gastos";
$lang["rpos_home_check_no_branch"] = "Mga taong may pahintulot magbenta pero walang branch: %1. Hindi magbubukas ang Kahera para sa kanila.";
$lang["rpos_home_check_no_branch_go"] = "Buksan ang Mga tauhan";
// Home's "For you" band (#179): Sinag's setup list as a small card, the promos one may put away for a while
$lang["rpos_home_for_you"] = "Para sa iyo";
$lang["rpos_home_check_left_one"] = "1 na lang ang kulang";
$lang["rpos_home_check_left"] = "%1 pa ang kulang";
$lang["rpos_home_check_show"] = "Tingnan ang kulang";
$lang["rpos_home_check_close"] = "Isara";
$lang["rpos_home_hide"] = "Itago muna";
$lang["rpos_home_hide_title"] = "Itago ito ng 30 araw, sa iyo lang";
$lang["rpos_home_hidden_training"] = "Itinago ng 30 araw. Nasa Opisina pa rin ang Libreng training.";
$lang["rpos_home_hidden_refer"] = "Itinago ng 30 araw. Nasa profile mo (ang pangalan mo sa itaas) at sa Tulong pa rin ang Refer & earn.";
$lang["rpos_home_hide_failed"] = "Hindi ito naitago. Subukan ulit.";
// a person's own Sales register view, in their Profile (#188; owner: "the list / tiles is on the user profile")
$lang["rpos_home_register_view"] = "Itsura ng Kahera";
$lang["rpos_home_register_shop"] = "Default ng shop (%1)";
$lang["rpos_home_register_list"] = "Listahan";
$lang["rpos_home_register_tiles"] = "Mga tile";
$lang["rpos_home_register_hint"] = "Para sa iyo lang. Mga tile: pindutin ang mga item. Listahan: hanapin o i-scan sila. Sa Mga setting itinatakda ang default ng shop.";
$lang["rpos_home_register_saved"] = "Na-save. Itsura ng Kahera mo: %1.";
$lang["rpos_home_register_failed"] = "Hindi na-save ang itsura mo. Subukan ulit.";
$lang["rpos_home_notice_go"] = "Buksan ang %1";
$lang["rpos_home_notice_go_draft"] = "Buksan ang DR";
$lang["rpos_home_notice_go_receiving"] = "Buksan ang receiving";
$lang["rpos_home_notice_go_item"] = "Buksan ang item";
$lang["rpos_home_notice_go_owner_only"] = "Ang may-ari o admin lang (ang permission sa Mga tauhan) ang makakabukas ng %1.";
