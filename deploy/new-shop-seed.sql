-- deploy/new-shop-seed.sql: the rows a new shop starts with (tools/new-shop.php), OSPOS's own install
-- (RadOSPOS database/master.sql + 3.4.3.sql + 3.5.1.sql through tools/import-ospos.php). Made by
-- tools/new-shop-seed.php from seed.sqlite; do not edit by hand, make it again (see that tool).

-- app_config: 128 row(s)
INSERT INTO "app_config" ("key", "value") VALUES ('address', 'Company Address');
INSERT INTO "app_config" ("key", "value") VALUES ('allow_duplicate_barcodes', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('application_name', 'Radiance POS');
INSERT INTO "app_config" ("key", "value") VALUES ('application_status', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('application_version', '3.5.1');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_content', 'id');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_first_row', 'category');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_font', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_font_size', '10');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_formats', 'null');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_generate_if_empty', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_height', '50');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_num_in_row', '2');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_page_cellspacing', '20');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_page_width', '100');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_second_row', 'item_code');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_third_row', 'unit_price');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_type', 'Code128');
INSERT INTO "app_config" ("key", "value") VALUES ('barcode_width', '250');
INSERT INTO "app_config" ("key", "value") VALUES ('cash_decimals', '2');
INSERT INTO "app_config" ("key", "value") VALUES ('cash_rounding_code', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('category_dropdown', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('company', 'Company Name');
INSERT INTO "app_config" ("key", "value") VALUES ('company_logo', '');
INSERT INTO "app_config" ("key", "value") VALUES ('country_codes', 'us');
INSERT INTO "app_config" ("key", "value") VALUES ('currency_code', 'PHP');
INSERT INTO "app_config" ("key", "value") VALUES ('currency_decimals', '2');
INSERT INTO "app_config" ("key", "value") VALUES ('currency_symbol', '₱');
INSERT INTO "app_config" ("key", "value") VALUES ('customer_reward_enable', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('dateformat', 'm/d/Y');
INSERT INTO "app_config" ("key", "value") VALUES ('date_or_time_format', '');
INSERT INTO "app_config" ("key", "value") VALUES ('default_receivings_discount', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('default_receivings_discount_type', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('default_register_mode', 'sale');
INSERT INTO "app_config" ("key", "value") VALUES ('default_sales_discount', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('default_sales_discount_type', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('default_tax_1_name', '');
INSERT INTO "app_config" ("key", "value") VALUES ('default_tax_1_rate', '');
INSERT INTO "app_config" ("key", "value") VALUES ('default_tax_2_name', '');
INSERT INTO "app_config" ("key", "value") VALUES ('default_tax_2_rate', '');
INSERT INTO "app_config" ("key", "value") VALUES ('default_tax_category', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('default_tax_code', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('default_tax_jurisdiction', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('default_tax_rate', '8');
INSERT INTO "app_config" ("key", "value") VALUES ('derive_sale_quantity', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('dinner_table_enable', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('email', '');
INSERT INTO "app_config" ("key", "value") VALUES ('email_receipt_check_behaviour', 'last');
INSERT INTO "app_config" ("key", "value") VALUES ('enforce_privacy', '');
INSERT INTO "app_config" ("key", "value") VALUES ('fax', '');
INSERT INTO "app_config" ("key", "value") VALUES ('financial_year', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('gcaptcha_enable', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('gcaptcha_secret_key', '6LfOX2MqAAAAAIFaVy76lj7-iOcTYc3fHkB_JCBu');
INSERT INTO "app_config" ("key", "value") VALUES ('gcaptcha_site_key', '6LfOX2MqAAAAAE-hkicLHB-jVhA6cMkXAbTIqKGM');
INSERT INTO "app_config" ("key", "value") VALUES ('giftcard_number', 'series');
INSERT INTO "app_config" ("key", "value") VALUES ('image_allowed_types', 'jpg|gif|png');
INSERT INTO "app_config" ("key", "value") VALUES ('image_max_height', '480');
INSERT INTO "app_config" ("key", "value") VALUES ('image_max_size', '128');
INSERT INTO "app_config" ("key", "value") VALUES ('image_max_width', '640');
INSERT INTO "app_config" ("key", "value") VALUES ('include_hsn', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('invoice_default_comments', 'This is a default comment');
INSERT INTO "app_config" ("key", "value") VALUES ('invoice_email_message', 'Dear {CU}, In attachment the receipt for sale {ISEQ}');
INSERT INTO "app_config" ("key", "value") VALUES ('invoice_enable', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('invoice_type', '');
INSERT INTO "app_config" ("key", "value") VALUES ('language', 'english');
INSERT INTO "app_config" ("key", "value") VALUES ('language_code', 'en-US');
INSERT INTO "app_config" ("key", "value") VALUES ('last_used_invoice_number', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('last_used_quote_number', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('last_used_work_order_number', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('lines_per_page', '25');
INSERT INTO "app_config" ("key", "value") VALUES ('line_sequence', '');
INSERT INTO "app_config" ("key", "value") VALUES ('login_form', 'floating_labels');
INSERT INTO "app_config" ("key", "value") VALUES ('mailpath', '/usr/sbin/sendmail');
INSERT INTO "app_config" ("key", "value") VALUES ('msg_msg', '');
INSERT INTO "app_config" ("key", "value") VALUES ('msg_pwd', '');
INSERT INTO "app_config" ("key", "value") VALUES ('msg_src', '');
INSERT INTO "app_config" ("key", "value") VALUES ('msg_uid', '');
INSERT INTO "app_config" ("key", "value") VALUES ('multi_pack_enabled', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('notify_horizontal_position', 'center');
INSERT INTO "app_config" ("key", "value") VALUES ('notify_vertical_position', 'bottom');
INSERT INTO "app_config" ("key", "value") VALUES ('number_locale', 'en_PH');
INSERT INTO "app_config" ("key", "value") VALUES ('payment_options_order', 'cashdebitcredit');
INSERT INTO "app_config" ("key", "value") VALUES ('phone', 'N/A');
INSERT INTO "app_config" ("key", "value") VALUES ('print_bottom_margin', '');
INSERT INTO "app_config" ("key", "value") VALUES ('print_delay_autoreturn', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('print_footer', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('print_header', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('print_left_margin', '');
INSERT INTO "app_config" ("key", "value") VALUES ('print_receipt_check_behaviour', 'always');
INSERT INTO "app_config" ("key", "value") VALUES ('print_right_margin', '');
INSERT INTO "app_config" ("key", "value") VALUES ('print_silently', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('print_top_margin', '');
INSERT INTO "app_config" ("key", "value") VALUES ('protocol', 'mail');
INSERT INTO "app_config" ("key", "value") VALUES ('quantity_decimals', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('quote_default_comments', 'This is a default quote comment');
INSERT INTO "app_config" ("key", "value") VALUES ('receipt_font_size', '16');
INSERT INTO "app_config" ("key", "value") VALUES ('receipt_show_company_name', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('receipt_show_description', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('receipt_show_serialnumber', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('receipt_show_taxes', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('receipt_show_tax_ind', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('receipt_show_total_discount', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('receipt_template', 'receipt_default');
INSERT INTO "app_config" ("key", "value") VALUES ('receiving_calculate_average_price', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('recv_invoice_format', '{CO}');
INSERT INTO "app_config" ("key", "value") VALUES ('return_policy', 'Thank you for choosing us!');
INSERT INTO "app_config" ("key", "value") VALUES ('sales_invoice_format', '{CO}');
INSERT INTO "app_config" ("key", "value") VALUES ('sales_quote_format', 'Q%y{QSEQ:6}');
INSERT INTO "app_config" ("key", "value") VALUES ('smtp_crypto', 'ssl');
INSERT INTO "app_config" ("key", "value") VALUES ('smtp_host', '');
INSERT INTO "app_config" ("key", "value") VALUES ('smtp_pass', '');
INSERT INTO "app_config" ("key", "value") VALUES ('smtp_port', '465');
INSERT INTO "app_config" ("key", "value") VALUES ('smtp_timeout', '5');
INSERT INTO "app_config" ("key", "value") VALUES ('smtp_user', '');
INSERT INTO "app_config" ("key", "value") VALUES ('suggestions_first_column', 'name');
INSERT INTO "app_config" ("key", "value") VALUES ('suggestions_second_column', 'unit_price');
INSERT INTO "app_config" ("key", "value") VALUES ('suggestions_third_column', '');
INSERT INTO "app_config" ("key", "value") VALUES ('tax_decimals', '2');
INSERT INTO "app_config" ("key", "value") VALUES ('tax_id', '');
INSERT INTO "app_config" ("key", "value") VALUES ('tax_included', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('theme', 'paper');
INSERT INTO "app_config" ("key", "value") VALUES ('thousands_separator', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('timeformat', 'h:i:s A');
INSERT INTO "app_config" ("key", "value") VALUES ('timezone', 'Asia/Hong_Kong');
INSERT INTO "app_config" ("key", "value") VALUES ('use_destination_based_tax', '1');
INSERT INTO "app_config" ("key", "value") VALUES ('website', '');
INSERT INTO "app_config" ("key", "value") VALUES ('work_order_enable', '0');
INSERT INTO "app_config" ("key", "value") VALUES ('work_order_format', 'W%y{WSEQ:6}');

-- attribute_definitions: 4 row(s)
INSERT INTO "attribute_definitions" ("definition_id", "definition_name", "definition_type", "definition_unit", "definition_flags", "definition_fk", "deleted") VALUES (1, 'Order Attributes', 'GROUP', NULL, 7, NULL, 0);
INSERT INTO "attribute_definitions" ("definition_id", "definition_name", "definition_type", "definition_unit", "definition_flags", "definition_fk", "deleted") VALUES (2, 'Type', 'DROPDOWN', NULL, 1, 1, 0);
INSERT INTO "attribute_definitions" ("definition_id", "definition_name", "definition_type", "definition_unit", "definition_flags", "definition_fk", "deleted") VALUES (3, 'Brand Name', 'TEXT', NULL, 1, 1, 0);
INSERT INTO "attribute_definitions" ("definition_id", "definition_name", "definition_type", "definition_unit", "definition_flags", "definition_fk", "deleted") VALUES (4, 'Bundle Value', 'DECIMAL', 'Box', 1, 1, 0);

-- attribute_links: 3 row(s)
INSERT INTO "attribute_links" ("attribute_id", "definition_id", "item_id", "sale_id", "receiving_id") VALUES (1, 2, NULL, NULL, NULL);
INSERT INTO "attribute_links" ("attribute_id", "definition_id", "item_id", "sale_id", "receiving_id") VALUES (2, 2, NULL, NULL, NULL);
INSERT INTO "attribute_links" ("attribute_id", "definition_id", "item_id", "sale_id", "receiving_id") VALUES (3, 2, NULL, NULL, NULL);

-- attribute_values: 3 row(s)
INSERT INTO "attribute_values" ("attribute_id", "attribute_value", "attribute_date", "attribute_decimal") VALUES (1, 'Non-Med', NULL, NULL);
INSERT INTO "attribute_values" ("attribute_id", "attribute_value", "attribute_date", "attribute_decimal") VALUES (2, 'Branded', NULL, NULL);
INSERT INTO "attribute_values" ("attribute_id", "attribute_value", "attribute_date", "attribute_decimal") VALUES (3, 'Generic', NULL, NULL);

-- customers_packages: 5 row(s)
INSERT INTO "customers_packages" ("package_id", "package_name", "points_percent", "deleted") VALUES (1, 'Default', '0', 0);
INSERT INTO "customers_packages" ("package_id", "package_name", "points_percent", "deleted") VALUES (2, 'Bronze', '10', 0);
INSERT INTO "customers_packages" ("package_id", "package_name", "points_percent", "deleted") VALUES (3, 'Silver', '20', 0);
INSERT INTO "customers_packages" ("package_id", "package_name", "points_percent", "deleted") VALUES (4, 'Gold', '30', 0);
INSERT INTO "customers_packages" ("package_id", "package_name", "points_percent", "deleted") VALUES (5, 'Premium', '50', 0);

-- dinner_tables: 2 row(s)
INSERT INTO "dinner_tables" ("dinner_table_id", "name", "status", "deleted") VALUES (1, 'Delivery', 0, 0);
INSERT INTO "dinner_tables" ("dinner_table_id", "name", "status", "deleted") VALUES (2, 'Take Away', 0, 0);

-- employees: 2 row(s)
INSERT INTO "employees" ("username", "password", "person_id", "deleted", "hash_version", "language", "language_code") VALUES ('super', '$2y$10$PsqNFfb9EpC2GfkdzHEk/uKOTZGi7JFdiPhJPBvHG1vnoZMWoL/.O', 1, 0, 2, '', '');
INSERT INTO "employees" ("username", "password", "person_id", "deleted", "hash_version", "language", "language_code") VALUES ('admin', '$2y$10$CwLO8M/nrZDq6y6brmc57un06MjVLQMrohJvMT.dCWprjx0binY5a', 2, 0, 2, '', '');

-- grants: 78 row(s)
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('attributes', 1, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('attributes', 2, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('cashups', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('cashups', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('config', 1, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('config', 2, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('customers', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('customers', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('employees', 1, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('employees', 2, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('expenses', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('expenses', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('expenses_categories', 1, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('expenses_categories', 2, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('giftcards', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('giftcards', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('home', 1, 'both');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('home', 2, 'both');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('items', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('items', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('items_stock', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('items_stock', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('item_kits', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('item_kits', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('messages', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('messages', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('notices', 1, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('notices', 2, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('office', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('office', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('receivings', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('receivings', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('receivings_change_price', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('receivings_change_price', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('receivings_stock', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('receivings_stock', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_categories', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_categories', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_customers', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_customers', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_dashboards', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_dashboards', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_discounts', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_discounts', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_employees', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_employees', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_expenses_categories', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_expenses_categories', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_inventory', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_inventory', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_items', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_items', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_payments', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_payments', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_receivings', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_receivings', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_sales', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_sales', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_sales_taxes', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_sales_taxes', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_suppliers', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_suppliers', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_taxes', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('reports_taxes', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('sales', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('sales', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('sales_change_price', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('sales_change_price', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('sales_delete', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('sales_delete', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('sales_stock', 1, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('sales_stock', 2, '--');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('suppliers', 1, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('suppliers', 2, 'home');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('taxes', 1, 'office');
INSERT INTO "grants" ("permission_id", "person_id", "menu_group") VALUES ('taxes', 2, 'office');

-- migrations: 1 row(s)
INSERT INTO "migrations" ("version") VALUES (20210714140000);

-- modules: 19 row(s)
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_attributes', 'module_attributes_desc', 107, 'attributes');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_cashups', 'module_cashups_desc', 110, 'cashups');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_config', 'module_config_desc', 900, 'config');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_customers', 'module_customers_desc', 10, 'customers');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_employees', 'module_employees_desc', 80, 'employees');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_expenses', 'module_expenses_desc', 108, 'expenses');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_expenses_categories', 'module_expenses_categories_desc', 109, 'expenses_categories');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_giftcards', 'module_giftcards_desc', 90, 'giftcards');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_home', 'module_home_desc', 1, 'home');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_items', 'module_items_desc', 20, 'items');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_item_kits', 'module_item_kits_desc', 30, 'item_kits');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_messages', 'module_messages_desc', 98, 'messages');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_notices', 'module_notices_desc', 99, 'notices');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_office', 'module_office_desc', 999, 'office');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_receivings', 'module_receivings_desc', 60, 'receivings');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_reports', 'module_reports_desc', 50, 'reports');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_sales', 'module_sales_desc', 70, 'sales');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_suppliers', 'module_suppliers_desc', 40, 'suppliers');
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id") VALUES ('module_taxes', 'module_taxes_desc', 105, 'taxes');

-- notice_persons: 2 row(s)
INSERT INTO "notice_persons" ("id", "notice_id", "person_id") VALUES (1, 1, 1);
INSERT INTO "notice_persons" ("id", "notice_id", "person_id") VALUES (2, 1, 2);

-- notices: 1 row(s)
INSERT INTO "notices" ("notice_id", "category", "title", "message", "stock_location", "author_id", "acknowledgeable", "isAcknowledged", "acknowledgement_type", "acknowledged_by", "acknowledged_at", "created_at", "updated_at") VALUES (1, 'SYSTEM', '<b>Radiance POS:</b> Update Version 3.4.3', '<h3>&#128240; What''s New?</h3>
<h4>&#128203; Notice Board </h4>
<p>You can now notify employees about various updates, such as changes in item prices, inventory updates, or memos regarding new Standard Operating Procedures for branches. The choice is yours!</p>
<strong>Automatic Notifications</strong>: A notice is automatically created whenever:
1. A receiving is completed—All employees under the branch will be notified about item stock updates.</li>
2. An item''s SRP (Suggested Retail Price) is updated, or inventory is changed via the Item Edit Form.</li>
<br>
<h4>&#128229;Receiving</h4>
<p>Update the cost and unit price of each item while performing stock-in operations. This feature eliminates the overhead of switching between modules. Updating prices during stocking has never been easier!</p>
<blockquote>
    <strong>Note</strong>: To enable this feature, an employee must have the "Change Price" permission under the Receivings module.

     <strong>Employee Acknowledgment</strong>: Once a stock-in is completed, an employee can acknowledge whether the stocks received from the supplier were correct or need correction.
</blockquote>
<h4>&#128228;Item Rating Report</h4>
<p>A new inventory report has been added to identify slow and fast-moving items by comparing the sales of an item over the past 7 days versus the past 30 days, expressed as a percentage.</p>
<h3>&#128206;Improvements</h3>
1. <strong>UI Changes</strong>: Updated the login and home screens, including possible changes for mobile displays.
2. <strong>UI/UX Changes in the Sales Register Screen</strong>: Changed the color of the price adjustment to red for better readability. The tender amount will no longer auto-populate to ensure that employees manually enter the amount received.
3. <strong>Security Enhancements</strong>: Added security measures on the backend.
4. <strong>Google reCAPTCHA</strong>: Implemented to prevent brute-force attacks.
<br>
<h3>&#128027;Bug Fixes</h3>
<strong>Dashboard Report</strong>: Fixed an issue where the totals from the table and the summary did not match.
<br>
<h3>&#128187; Bug Reporting</h3>
<p>If you encounter any issues or bugs, please feel free to contact us anytime. You can submit your screenshots of the issue as attachments to <a href="mailto:support@radianceph.com">support@radianceph.com</a> to address your concerns.</p>', -1, 1, 0, 0, 'NONE', NULL, NULL, '2024-10-31 19:23:28', '2024-10-31 20:23:46');

-- people: 2 row(s)
INSERT INTO "people" ("first_name", "last_name", "gender", "phone_number", "email", "address_1", "address_2", "city", "state", "zip", "country", "comments", "person_id") VALUES ('Bassan Jr.', 'Saba', 1, '+639533643823', 'admin@radianceph.com', '', '', '', '', '', '', '', 1);
INSERT INTO "people" ("first_name", "last_name", "gender", "phone_number", "email", "address_1", "address_2", "city", "state", "zip", "country", "comments", "person_id") VALUES ('Company', 'Admin', NULL, '', '', '', '', '', '', '', '', '', 2);

-- permissions: 39 row(s)
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('attributes', 'attributes', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('cashups', 'cashups', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('config', 'config', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('customers', 'customers', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('employees', 'employees', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('expenses', 'expenses', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('expenses_categories', 'expenses_categories', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('giftcards', 'giftcards', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('home', 'home', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('items', 'items', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('items_stock', 'items', 1);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('item_kits', 'item_kits', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('messages', 'messages', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('notices', 'notices', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('office', 'office', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('receivings', 'receivings', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('receivings_change_price', 'receivings', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('receivings_stock', 'receivings', 1);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_categories', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_customers', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_dashboards', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_discounts', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_employees', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_expenses_categories', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_inventory', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_items', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_payments', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_receivings', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_sales', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_sales_taxes', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_suppliers', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('reports_taxes', 'reports', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('sales', 'sales', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('sales_change_price', 'sales', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('sales_delete', 'sales', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('sales_stock', 'sales', 1);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('suppliers', 'suppliers', NULL);
INSERT INTO "permissions" ("permission_id", "module_id", "location_id") VALUES ('taxes', 'taxes', NULL);

-- stock_locations: 1 row(s)
INSERT INTO "stock_locations" ("location_id", "location_name", "deleted") VALUES (1, 'stock', 0);

-- tax_categories: 1 row(s)
INSERT INTO "tax_categories" ("tax_category_id", "tax_category", "tax_group_sequence", "deleted") VALUES (1, 'VAT', 10, 0);

-- tax_codes: 1 row(s)
INSERT INTO "tax_codes" ("tax_code_id", "tax_code", "tax_code_name", "city", "state", "deleted") VALUES (1, 'DEFAULT', 'default', '', '', 0);

-- tax_jurisdictions: 1 row(s)
INSERT INTO "tax_jurisdictions" ("jurisdiction_id", "jurisdiction_name", "tax_group", "tax_type", "reporting_authority", "tax_group_sequence", "cascade_sequence", "deleted") VALUES (1, 'Philippines', 'VAT', 0, 'BIR', 10, 1, 0);

-- tax_rates: 1 row(s)
INSERT INTO "tax_rates" ("tax_rate_id", "rate_tax_code_id", "rate_tax_category_id", "rate_jurisdiction_id", "tax_rate", "tax_rounding_code") VALUES (1, 1, 1, 1, 120000, 1);

-- the AUTOINCREMENT counters, as OSPOS's AUTO_INCREMENT left them
DELETE FROM sqlite_sequence;
INSERT INTO sqlite_sequence (name, seq) VALUES ('attribute_definitions', 4);
INSERT INTO sqlite_sequence (name, seq) VALUES ('attribute_values', 3);
INSERT INTO sqlite_sequence (name, seq) VALUES ('customers_packages', 5);
INSERT INTO sqlite_sequence (name, seq) VALUES ('dinner_tables', 2);
INSERT INTO sqlite_sequence (name, seq) VALUES ('notice_persons', 3);
INSERT INTO sqlite_sequence (name, seq) VALUES ('notices', 1);
INSERT INTO sqlite_sequence (name, seq) VALUES ('people', 2);
INSERT INTO sqlite_sequence (name, seq) VALUES ('stock_locations', 1);
INSERT INTO sqlite_sequence (name, seq) VALUES ('tax_categories', 1);
INSERT INTO sqlite_sequence (name, seq) VALUES ('tax_codes', 1);
INSERT INTO sqlite_sequence (name, seq) VALUES ('tax_jurisdictions', 1);
INSERT INTO sqlite_sequence (name, seq) VALUES ('tax_rates', 1);
