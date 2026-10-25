<?php
namespace RposConfig;

require_once dirname(__DIR__, 2) . '/reports/bir/Bir_shop.php';
require_once dirname(__DIR__, 2) . '/reports/bir/Bir_period.php';
require_once dirname(__DIR__, 2) . '/cashups/lib/Cashup_settings.php';

use Radiance\Lang;

/**
 * What each Settings tab saves, from what was posted: the same app_config keys, values and checks as RadOSPOS
 * (controllers/Config.php save_* and the jQuery validate rules of views/configs/*.php), with its bugs fixed
 * (RadOSPOS register C-052, C-056, C-057, C-058):
 *
 * - a key that was not posted at all is not written: the stored value stays. That is how a field the page disabled
 *   (destination-based tax, jsPrintSetup's margins, a disabled invoice type) keeps its value; OSPOS saved it empty.
 * - a checkbox posts a hidden '' first and its own value when ticked (a disabled checkbox posts neither), so an
 *   unticked box saves its "off" value: '0' where OSPOS saved a boolean, '' where it saved the raw post (never NULL);
 * - Application status and its notice are written only for person 1 (C-052: everyone else kept switching the shop off);
 * - every choice must be one the tab offers; text is stored exactly as typed (escaped only when shown), up to the 500
 *   characters OSPOS's column holds: a longer value is refused with a message (OSPOS cut it silently).
 *
 * Each method returns ['values' => key => text to write, 'errors' => field => message, 'warnings' => [message]].
 */
final class Rules
{
    /** Settings > Impormasyon (save_info; the logo is handled by Logo / the controller) */
    public static function info(array $post): array
    {
        $r = new Batch($post);
        foreach (['company' => 'config_company_required', 'address' => 'config_address_required', 'phone' => 'config_phone_required', 'return_policy' => 'config_return_policy_required'] as $key => $message) {
            $r->text($key, $message);
        }
        $r->text('website');
        $r->text('fax');
        $email = $r->text('email');
        if ($email !== null && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $r->error('email', Lang::line('common_email_invalid_format'));
        }

        return $r->result();
    }

    /**
     * Settings > Pangkalahatan (save_general). Also returns 'office_group' (Show office icon: modules.sort of
     * "office") and 'category_dropdown' (the ospos_category attribute), each null when not posted.
     */
    public static function general(array $post, int $person_id, string $number_locale = 'en_PH', bool $grouping = true): array
    {
        $r = new Batch($post, $number_locale, $grouping);
        if ($person_id === 1) {
            $r->flag('application_status');
            $notice = $r->raw('application_notice');
            if ($notice !== null) {
                $r->set('application_notice', htmlspecialchars($notice, ENT_QUOTES, 'UTF-8'));
            }
        }
        $r->choice('login_form', Options::LOGIN_FORMS, 'config_login_form');
        $r->flag('default_sales_discount_type');
        $r->number('default_sales_discount', 'config_default_sales_discount', true, 0, 100, 'config_default_sales_discount_required', 'config_default_sales_discount_number');
        $r->flag('default_receivings_discount_type');
        $r->number('default_receivings_discount', 'config_default_receivings_discount', true, 0, 100, 'config_default_receivings_discount_required', 'config_default_receivings_discount_number');
        $r->flag('enforce_privacy');
        $r->flag('receiving_calculate_average_price');
        // live notices and staff chat (radiance-pos, #27): on unless turned off here
        $r->flag('rpos_live');
        $r->number('rpos_chat_retention_months', 'rpos_config_chat_retention', true, 1, 24);
        // orders to suppliers (#78): the lead time and the days of cover Start from Low stock orders for, whole days
        foreach (['rpos_order_lead_days' => 'rpos_config_order_lead_days', 'rpos_order_cover_days' => 'rpos_config_order_cover_days'] as $key => $label) {
            $days = $r->number($key, $label, true, 0, 365);
            if ($days !== null && $days !== '' && !ctype_digit($days)) {
                $r->error($key, Lang::line('rpos_config_number_range', Lang::line($label), '0', '365'));
            }
        }
        $r->number('lines_per_page', 'config_lines_per_page', true, 10, 1000, 'config_lines_per_page_required', 'config_lines_per_page_number');
        $r->number('image_max_width', 'config_image_max_width_tooltip', true, 128, 3840);
        $r->number('image_max_height', 'config_image_max_height_tooltip', true, 128, 3840);
        $r->number('image_max_size', 'config_image_max_size_tooltip', true, 128, 2048);
        $r->set_of('image_allowed_types', Options::IMAGE_TYPES, static fn (array $types): string => implode('|', $types));
        $captcha = $r->flag('gcaptcha_enable');
        $r->text('gcaptcha_site_key', $captcha === '1' ? 'config_gcaptcha_site_key_required' : null);
        $r->text('gcaptcha_secret_key', $captcha === '1' ? 'config_gcaptcha_secret_key_required' : null);
        $r->choice('suggestions_first_column', Options::suggestion_columns(false), 'config_suggestions_first_column');
        $r->choice('suggestions_second_column', Options::suggestion_columns(true), 'config_suggestions_second_column');
        $r->choice('suggestions_third_column', Options::suggestion_columns(true), 'config_suggestions_third_column');
        $r->choice('giftcard_number', Options::GIFTCARD_NUMBERS, 'config_giftcard_number');
        $r->flag('derive_sale_quantity');
        $r->flag('multi_pack_enabled');
        $r->flag('include_hsn');
        $category = $r->flag('category_dropdown');
        $office = Batch::flag_value($post, 'show_office_group');
        $result = $r->result();
        // Cash count (#94): the opening cash before selling, checked as the new-shop setup wizard checks it
        $cash = \Cashup_settings::parse($post, $number_locale, $grouping);
        $result['values'] += $cash['values'];
        $result['errors'] += $cash['errors'];
        $result['office_group'] = $office === null ? null : $office === '1';
        $result['category_dropdown'] = $category === null ? null : $category === '1';

        return $result;
    }

    /** Settings > Buwis (save_tax), with the SC/PWD VAT exemption and the BIR accreditation fields */
    public static function tax(array $post, array $tax_codes, array $tax_categories, array $jurisdictions, string $number_locale = 'en_PH', bool $grouping = true): array
    {
        $r = new Batch($post, $number_locale, $grouping);
        $r->text('tax_id');
        $r->flag('tax_included');
        $r->flag('sc_pwd_vat_exempt');
        foreach (['1', '2'] as $n) {
            $r->text('default_tax_' . $n . '_name');
            $r->tax_rate('default_tax_' . $n . '_rate', 'config_default_tax_rate_' . $n);
        }
        $r->flag('use_destination_based_tax');
        $r->choice('default_tax_code', $tax_codes, 'config_default_tax_code');
        $r->choice('default_tax_category', $tax_categories, 'config_default_tax_category');
        $r->choice('default_tax_jurisdiction', $jurisdictions, 'config_default_tax_jurisdiction');
        foreach (['provider_name', 'provider_address', 'provider_tin', 'provider_accreditation', 'provider_issue_date', 'provider_expire_date', 'provider_ptu_no', 'business_tin', 'business_min', 'business_sn'] as $key) {
            $r->text($key);
        }
        // the BIR forms' own settings (#74, \Bir_shop): choices from their lists, codes in BIR's shapes (a branch code of
        // 3 or 5 digits, an RDO code of up to 4 letters or digits, a 4-digit ZIP), a real date; the rest as typed
        foreach (['bir_registered_name', 'bir_terminal_no', 'bir_ptu_date', 'bir_signatory_name', 'bir_signatory_title', 'bir_signatory_tin'] as $key) {
            $r->text($key);
        }
        $r->choice('bir_vat_status', \Bir_shop::VAT_STATUSES, 'rpos_bir_setting_vat_status');
        $r->choice('bir_taxpayer_class', \Bir_shop::CLASSES, 'rpos_bir_setting_taxpayer_class');
        $r->choice('bir_income_tax_option', \Bir_shop::INCOME_TAX, 'rpos_bir_setting_income_tax');
        $r->choice('bir_inventory_method', \Bir_shop::METHODS, 'rpos_bir_setting_inventory_method');
        $r->flag('bir_twa');
        foreach ([
            'bir_branch_code' => ['/^\d{3}(\d{2})?$/', 'rpos_bir_branch_invalid'],
            'bir_rdo_code' => ['/^[0-9A-Za-z]{1,4}$/', 'rpos_bir_rdo_invalid'],
            'bir_zip_code' => ['/^\d{4}$/', 'rpos_bir_zip_invalid'],
        ] as $key => [$pattern, $message]) {
            $value = $r->text($key);
            if ($value !== null && $value !== '' && !preg_match($pattern, $value)) {
                $r->error($key, Lang::line($message));
            }
        }
        $since = $r->text('bir_twa_since');
        if ($since !== null && $since !== '' && \Bir_period::day($since) === null) {
            $r->error('bir_twa_since', Lang::line('rpos_bir_bad_date'));
        }

        return $r->result();
    }

    /** Settings > Wika at rehiyon (save_locale) */
    public static function locale(array $post): array
    {
        $r = new Batch($post);
        $r->text('currency_symbol');
        $r->text('currency_code');
        $language = $r->raw('language');
        if ($language !== null) {
            if (!isset(Options::LANGUAGES[$language])) {
                $r->error('language', Lang::line('rpos_config_invalid_choice', Lang::line('config_language')));
            } else {
                [$code, $name] = explode(':', $language, 2);
                $r->set('language_code', $code);
                $r->set('language', $name);
            }
        }
        // the list's zones, or any zone PHP knows (a shop may have saved one the list lacks)
        $zone = $r->raw('timezone');
        if ($zone !== null && !isset(Options::timezones()[$zone]) && in_array($zone, timezone_identifiers_list(), true)) {
            $r->set('timezone', $zone);
        } else {
            $r->choice('timezone', Options::timezones(), 'config_timezone');
        }
        $r->choice('dateformat', Options::DATEFORMATS, 'config_datetimeformat');
        // OSPOS: anything but a listed format saves as 'h:i:s A' (register C-054)
        $time = $r->raw('timeformat');
        if ($time !== null) {
            $r->set('timeformat', isset(Options::TIMEFORMATS[$time]) ? $time : 'h:i:s A');
        }
        $r->flag('thousands_separator');
        $locale = $r->raw('number_locale');
        if ($locale !== null) {
            if (trim($locale) === '') {
                $r->error('number_locale', Lang::line('config_number_locale_required'));
            } elseif (!NumberLocale::valid($locale)) {
                $r->error('number_locale', Lang::line('config_number_locale_invalid'));
            } else {
                $r->set('number_locale', $locale);
            }
        }
        $r->choice('currency_decimals', ['0' => 0, '1' => 1, '2' => 2], 'config_currency_decimals');
        $r->choice('tax_decimals', ['0' => 0, '1' => 1, '2' => 2, '3' => 3, '4' => 4], 'config_tax_decimals');
        $r->choice('quantity_decimals', ['0' => 0, '1' => 1, '2' => 2, '3' => 3], 'config_quantity_decimals');
        $r->text('country_codes');
        $r->choice('payment_options_order', Options::payment_orders(), 'config_payment_options_order');
        // a raw checkbox: OSPOS saves the posted value, '' when unticked (C-056: never NULL)
        $r->raw_flag('date_or_time_format');
        $r->choice('cash_decimals', ['-1' => -1, '0' => 0, '1' => 1, '2' => 2], 'config_cash_decimals');
        $r->choice('cash_rounding_code', Options::ROUNDING, 'config_cash_rounding');
        $r->choice('financial_year', Options::financial_years(), 'config_financial_year');

        return $r->result();
    }

    /** Settings > Barcode (save_barcode) */
    public static function barcode(array $post, array $fonts): array
    {
        $r = new Batch($post);
        $r->choice('barcode_type', Options::BARCODES, 'config_barcode_type');
        $r->number('barcode_width', 'config_barcode_width', true, 60, 350, 'config_default_barcode_width_required', 'config_default_barcode_width_number');
        $r->number('barcode_height', 'config_barcode_height', true, 10, 120, 'config_default_barcode_height_required', 'config_default_barcode_height_number');
        $r->choice('barcode_font', $fonts, 'config_barcode_font');
        $r->number('barcode_font_size', 'config_barcode_font', true, 1, 30, 'config_default_barcode_font_size_required', 'config_default_barcode_font_size_number');
        $r->choice('barcode_first_row', Options::barcode_rows(false), 'config_barcode_first_row');
        $r->choice('barcode_second_row', Options::barcode_rows(true), 'config_barcode_second_row');
        $r->choice('barcode_third_row', Options::barcode_rows(true), 'config_barcode_third_row');
        $r->number('barcode_num_in_row', 'config_barcode_number_in_row', true, null, null, 'config_default_barcode_num_in_row_required', 'config_default_barcode_num_in_row_number');
        $r->number('barcode_page_width', 'config_barcode_page_width', true, null, null, 'config_default_barcode_page_width_required', 'config_default_barcode_page_width_number');
        $r->number('barcode_page_cellspacing', 'config_barcode_page_cellspacing', true, null, null, 'config_default_barcode_page_cellspacing_required', 'config_default_barcode_page_cellspacing_number');
        $r->flag('barcode_generate_if_empty');
        $r->flag('allow_duplicate_barcodes');
        $r->choice('barcode_content', Options::BARCODE_CONTENT, 'config_barcode_content');
        // json_encode of the posted list, as OSPOS (no formats: "null", json_encode(NULL))
        $r->list_of('barcode_formats', static fn (array $formats): string => json_encode($formats === [] ? null : array_values($formats)));

        return $r->result();
    }

    /** Settings > Resibo (save_receipt) */
    public static function receipt(array $post): array
    {
        $r = new Batch($post);
        $r->choice('receipt_template', Options::RECEIPT_TEMPLATES, 'config_receipt_template');
        $r->number('receipt_font_size', 'config_receipt_font_size', true, 0, 20, 'config_receipt_font_size_required', 'config_receipt_font_size_number');
        $r->number('print_delay_autoreturn', 'config_print_delay_autoreturn', true, 0, 30, 'config_print_delay_autoreturn_required', 'config_print_delay_autoreturn_number');
        $r->choice('email_receipt_check_behaviour', array_flip(Options::CHECK_BEHAVIOURS), 'config_email_receipt_check_behaviour');
        $r->choice('print_receipt_check_behaviour', array_flip(Options::CHECK_BEHAVIOURS), 'config_print_receipt_check_behaviour');
        foreach (['receipt_show_company_name', 'receipt_show_taxes', 'receipt_show_tax_ind', 'receipt_show_total_discount', 'receipt_show_description', 'receipt_show_serialnumber', 'print_silently', 'print_header', 'print_footer'] as $key) {
            $r->flag($key);
        }
        foreach (['top', 'left', 'bottom', 'right'] as $side) {
            $r->number('print_' . $side . '_margin', 'config_print_' . $side . '_margin', true, 0, 20, 'config_print_' . $side . '_margin_required', 'config_print_' . $side . '_margin_number');
        }

        return $r->result();
    }

    /** Settings > Invoice (save_invoice) */
    public static function invoice(array $post): array
    {
        $r = new Batch($post);
        $r->flag('invoice_enable');
        foreach (['sales_invoice_format', 'sales_quote_format', 'recv_invoice_format', 'invoice_default_comments', 'invoice_email_message', 'quote_default_comments', 'work_order_format'] as $key) {
            $r->text($key);
        }
        $r->choice('line_sequence', Options::line_sequences(), 'config_line_sequence');
        foreach (['last_used_invoice_number', 'last_used_quote_number', 'last_used_work_order_number'] as $key) {
            $r->number($key, 'config_' . $key, true, null, null);
        }
        $r->flag('work_order_enable');
        $r->choice('invoice_type', Options::invoice_types(), 'config_invoice_type');

        return $r->result();
    }

    /**
     * Settings > Setup at settings > Email (save_email). The SMTP password is never shown again: a blank one keeps the
     * stored password (OSPOS printed the stored, encrypted value in the field, so each save encrypted it once more).
     */
    public static function email(array $post, string $key): array
    {
        $r = new Batch($post);
        $r->choice('protocol', Options::PROTOCOLS, 'config_email_protocol');
        foreach (['mailpath', 'smtp_host', 'smtp_user', 'smtp_port', 'smtp_timeout'] as $field) {
            $r->text($field);
        }
        $r->choice('smtp_crypto', Options::SMTP_CRYPTO, 'config_email_smtp_crypto');
        $r->secret('smtp_pass', $key, true);

        return $r->result();
    }

    /** Settings > Setup at settings > Mga integration (save_mailchimp): both values stored encrypted, even empty */
    public static function mailchimp(array $post, string $key): array
    {
        $r = new Batch($post);
        $r->secret('mailchimp_api_key', $key, false);
        $r->secret('mailchimp_list_id', $key, false);

        return $r->result();
    }

    /**
     * Settings > Lokasyon (save_locations): stock_location[<id>] for a saved location, stock_location_new[] for an added
     * one. Every name is required, has no "_" (OSPOS builds the permission ids items_<name>, sales_<name>,
     * receivings_<name> from it) and differs from the others, case aside.
     * @param array<int, string> $existing location_id => name of the locations not deleted
     * @return array{rows: array<int, array{id: int|null, name: string}>, errors: array<string, string>}
     */
    public static function locations(array $post, array $existing): array
    {
        return self::named_rows($post, 'stock_location', $existing, 'config_stock_location_required', 'config_stock_location_duplicate', 'config_stock_location_invalid_chars', null);
    }

    /** Settings > Mesa (save_tables): dinner_table[<id>] / dinner_table_new[]; names fit OSPOS's varchar(30) */
    public static function tables(array $post, array $existing): array
    {
        return self::named_rows($post, 'dinner_table', $existing, 'config_dinner_table_required', 'config_dinner_table_duplicate', 'config_dinner_table_invalid_chars', 30);
    }

    /**
     * Settings > Reward (save_rewards): customer_reward[<id>] + reward_points[<id>], or the _new[] pairs; the points
     * percent is a number
     * @return array{rows: array<int, array{id: int|null, name: string, points: float}>, errors: array<string, string>}
     */
    public static function rewards(array $post, array $existing): array
    {
        $result = self::named_rows($post, 'customer_reward', $existing, 'config_customer_reward_required', 'config_customer_reward_duplicate', 'config_customer_reward_invalid_chars', null);
        $points = is_array($post['reward_points'] ?? null) ? $post['reward_points'] : [];
        $new_points = is_array($post['reward_points_new'] ?? null) ? array_values($post['reward_points_new']) : [];
        foreach ($result['rows'] as $i => $row) {
            $value = $row['id'] !== null ? ($points[$row['id']] ?? '') : ($new_points[$row['new_index']] ?? '');
            $value = is_string($value) ? trim($value) : '';
            $field = $row['field'];
            if ($value === '') {
                $result['errors'][$field . '_points'] = Lang::line('rpos_config_reward_points_required');
                $value = '0';
            } elseif (!is_numeric($value) || (float) $value < 0) {
                $result['errors'][$field . '_points'] = Lang::line('rpos_config_reward_points_number');
                $value = '0';
            }
            $result['rows'][$i]['points'] = (float) $value;
        }

        return $result;
    }

    /** The shared check of the repeating rows (locations, tables, rewards) */
    private static function named_rows(array $post, string $name, array $existing, string $required, string $duplicate, string $invalid, ?int $max_length): array
    {
        $rows = [];
        $errors = [];
        $seen = [];
        $posted = is_array($post[$name] ?? null) ? $post[$name] : [];
        $added = is_array($post[$name . '_new'] ?? null) ? array_values($post[$name . '_new']) : [];
        $candidates = [];
        foreach ($posted as $id => $value) {
            // only a location / table / reward that exists and is not deleted keeps its id; anything else is a new row
            $known = is_int($id) && isset($existing[$id]);
            $candidates[] = ['id' => $known ? $id : null, 'value' => $value, 'field' => $name . '_' . $id, 'new_index' => null];
        }
        foreach ($added as $i => $value) {
            $candidates[] = ['id' => null, 'value' => $value, 'field' => $name . '_new_' . $i, 'new_index' => $i];
        }
        foreach ($candidates as $candidate) {
            $value = is_string($candidate['value']) ? $candidate['value'] : '';
            $field = $candidate['field'];
            if (trim($value) === '') {
                // an added row left empty is simply not added; a saved one must keep a name
                if ($candidate['id'] === null && $candidate['new_index'] !== null) {
                    continue;
                }
                $errors[$field] = Lang::line($required);
                continue;
            }
            if (strpos($value, '_') !== false) {
                $errors[$field] = Lang::line($invalid);
                continue;
            }
            if ($max_length !== null && mb_strlen($value) > $max_length) {
                $errors[$field] = Lang::line('rpos_config_too_long', (string) $max_length);
                continue;
            }
            $folded = mb_strtolower($value, 'UTF-8');
            if (isset($seen[$folded])) {
                $errors[$field] = Lang::line($duplicate);
                continue;
            }
            $seen[$folded] = true;
            $rows[] = ['id' => $candidate['id'], 'name' => $value, 'field' => $field, 'new_index' => $candidate['new_index']];
        }

        return ['rows' => $rows, 'errors' => $errors];
    }
}

/**
 * One tab's posted values turned into app_config writes (see Rules). Not reached from outside this module.
 * @internal
 */
final class Batch
{
    private array $values = [];
    private array $errors = [];
    private array $warnings = [];

    public function __construct(private array $post, private string $number_locale = 'en_PH', private bool $grouping = true)
    {
    }

    /** app_config.value is varchar(500) in OSPOS: a longer value would be cut on the way back (tools/export-ospos.php) */
    public const MAX_VALUE = 500;

    public function result(): array
    {
        foreach ($this->values as $key => $value) {
            if (mb_strlen($value) > self::MAX_VALUE) {
                $this->error($key, Lang::line('rpos_config_too_long', (string) self::MAX_VALUE));
            }
        }

        return ['values' => $this->errors === [] ? $this->values : [], 'errors' => $this->errors, 'warnings' => $this->warnings];
    }

    public function set(string $key, string $value): void
    {
        $this->values[$key] = $value;
    }

    public function error(string $field, string $message): void
    {
        $this->errors[$field] ??= $message;
    }

    /** The posted text, or null when the key was not posted (or was posted as an array) */
    public function raw(string $key): ?string
    {
        $value = $this->post[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** A text field, stored as typed; required: its message key */
    public function text(string $key, ?string $required = null): ?string
    {
        $value = $this->raw($key);
        if ($value === null) {
            return null;
        }
        if ($required !== null && trim($value) === '') {
            $this->error($key, Lang::line($required));
        }
        $this->values[$key] = $value;

        return $value;
    }

    /** '1' (ticked), '0' (unticked: the hidden '' alone) or null (not posted) */
    public static function flag_value(array $post, string $key): ?string
    {
        $value = $post[$key] ?? null;
        if (!is_string($value)) {
            return null;
        }

        return $value !== '' ? '1' : '0';
    }

    /** A checkbox OSPOS saved as a boolean (post != null): '1' / '0' */
    public function flag(string $key): ?string
    {
        $value = self::flag_value($this->post, $key);
        if ($value !== null) {
            $this->values[$key] = $value;
        }

        return $value;
    }

    /** A checkbox OSPOS saved as the raw post: its value when ticked, '' when not (never NULL) */
    public function raw_flag(string $key): ?string
    {
        $value = $this->raw($key);
        if ($value === null) {
            return null;
        }
        $this->values[$key] = $value === '' ? '' : $key;

        return $this->values[$key];
    }

    /** A select or radio: the posted value must be one of $options' keys */
    public function choice(string $key, array $options, string $label_key): ?string
    {
        $value = $this->raw($key);
        if ($value === null) {
            return null;
        }
        if (!array_key_exists($value, $options)) {
            $this->error($key, Lang::line('rpos_config_invalid_choice', Lang::line($label_key)));

            return null;
        }
        $this->values[$key] = $value;

        return $value;
    }

    /**
     * A number (OSPOS check_numeric / jQuery validate's number, required, min and max), stored as typed
     */
    public function number(string $key, string $label_key, bool $required, int|float|null $min, int|float|null $max, ?string $required_key = null, ?string $number_key = null): ?string
    {
        $value = $this->raw($key);
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            if ($required) {
                $this->error($key, $required_key !== null ? Lang::line($required_key) : Lang::line('rpos_config_required', Lang::line($label_key)));
            }
            $this->values[$key] = '';

            return '';
        }
        // a number field posts plain digits with a "." (the browser's own format)
        $number = NumberLocale::parse($value, '', false);
        if ($number === null) {
            $this->error($key, $number_key !== null ? Lang::line($number_key) : Lang::line('rpos_config_number', Lang::line($label_key)));

            return null;
        }
        if (($min !== null && (float) $number < $min) || ($max !== null && (float) $number > $max)) {
            $this->error($key, Lang::line('rpos_config_number_range', rtrim(Lang::line($label_key), '.'), (string) $min, (string) $max));

            return null;
        }
        $this->values[$key] = $value;

        return $value;
    }

    /** parse_tax(): the rate in the shop's number format, stored as a plain number ('' stays '') */
    public function tax_rate(string $key, string $label_key): ?string
    {
        $value = $this->raw($key);
        if ($value === null) {
            return null;
        }
        if (trim($value) === '') {
            $this->values[$key] = '';

            return '';
        }
        $number = NumberLocale::parse($value, $this->number_locale, $this->grouping);
        if ($number === null) {
            $this->error($key, Lang::line('config_default_tax_rate_number'));

            return null;
        }
        $this->values[$key] = $number;

        return $number;
    }

    /**
     * A fixed set of checkboxes (name[] values) shown with a hidden "<name>_shown": the chosen ones, in the set's order
     */
    public function set_of(string $key, array $allowed, callable $encode): ?string
    {
        if (!isset($this->post[$key . '_shown'])) {
            return null;
        }
        $chosen = is_array($this->post[$key] ?? null) ? array_filter($this->post[$key], 'is_string') : [];
        $values = array_values(array_filter($allowed, static fn (string $type): bool => in_array($type, $chosen, true)));
        $this->values[$key] = $encode($values);

        return $this->values[$key];
    }

    /** A free list of texts (name[]) shown with a hidden "<name>_shown" */
    public function list_of(string $key, callable $encode): ?string
    {
        if (!isset($this->post[$key . '_shown'])) {
            return null;
        }
        $items = [];
        foreach (is_array($this->post[$key] ?? null) ? $this->post[$key] : [] as $item) {
            if (is_string($item) && trim($item) !== '' && !in_array($item, $items, true)) {
                $items[] = $item;
            }
        }
        $this->values[$key] = $encode($items);

        return $this->values[$key];
    }

    /**
     * A secret stored encrypted (Crypt). $blank_keeps: a blank field keeps the stored secret (passwords); otherwise a
     * blank value is stored encrypted like any other (Mailchimp, as OSPOS). Without the shop's key nothing can be
     * stored: a blank value is stored blank, anything else is left unsaved with a warning.
     */
    public function secret(string $key, string $encryption_key, bool $blank_keeps): void
    {
        $value = $this->raw($key);
        if ($value === null || ($value === '' && $blank_keeps)) {
            return;
        }
        if ($encryption_key === '') {
            if ($value === '') {
                $this->values[$key] = '';
            } else {
                $this->warnings[] = Lang::line('rpos_config_no_encryption_key');
            }

            return;
        }
        $this->values[$key] = Crypt::encrypt($value, $encryption_key);
    }
}
