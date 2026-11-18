<?php
namespace RposConfig;

/**
 * The Settings sections (#89, #90; coordinator 2026-10-25: each section its own reusable part, with its own explanations
 * and checks, so a section can move to another tab or into the setup wizard, #91, without being written again):
 *   id => [the view (modules/config/views/sections/<id>.php), the settings it shows]
 * A section's view draws its fields with their explanations; its saving rules are Rules::section($id); its checks are
 * Checks::about() of its settings. A tab is a list of sections (TABS); the wizard's steps name sections too.
 * Every setting key keeps its name and meaning (tools/export-mysql.php copies app_config back to MySQL).
 */
final class Sections
{
    public const ALL = [
        // the shop itself (Settings > Impormasyon's fields; the setup wizard's first and receipt steps, #91)
        'info_business' => ['company', 'company_logo', 'address', 'phone', 'email'],
        'receipt_basics' => ['receipt_template', 'return_policy_mode', 'return_policy_custom', 'return_policy'],
        // Settings > Buwis (#89): the shop's BIR registration, in BIR's terms
        'bir_business' => ['bir_registered_name', 'business_tin', 'bir_branch_code', 'tax_id', 'bir_rdo_code', 'bir_zip_code', 'bir_vat_status', 'bir_taxpayer_class', 'bir_twa', 'bir_twa_since'],
        'bir_vat' => ['tax_included', 'sc_pwd_vat_exempt'],
        'bir_machine' => ['business_min', 'business_sn', 'provider_ptu_no', 'bir_ptu_date', 'bir_terminal_no', 'machines'],
        'bir_provider' => ['provider_name', 'provider_address', 'provider_tin', 'provider_accreditation', 'provider_issue_date', 'provider_expire_date'],
        'bir_books' => ['bir_signatory_name', 'bir_signatory_title', 'bir_signatory_tin', 'bir_inventory_method', 'bir_income_tax_option'],
        'tax_advanced' => ['default_tax_1_name', 'default_tax_1_rate', 'default_tax_2_name', 'default_tax_2_rate', 'use_destination_based_tax', 'default_tax_code', 'default_tax_category', 'default_tax_jurisdiction'],
        // Settings > Wika at rehiyon (#90): the Philippine shop's
        'locale_language' => ['language', 'language_code'],
        'locale_money' => ['currency_decimals', 'cash_decimals', 'cash_rounding_code'],
        'locale_time' => ['timezone', 'dateformat', 'timeformat', 'date_or_time_format', 'financial_year'],
        'locale_payments' => ['payment_options_order'],
        'locale_advanced' => ['number_locale', 'thousands_separator', 'currency_symbol', 'currency_code', 'tax_decimals', 'quantity_decimals', 'country_codes'],
        // the cash drawer (owner, 2026-10-25: "we should make the opening cash before operating."; the keys are #94's)
        'cash_open' => ['rpos_cash_open_required', 'rpos_cash_open_default'],
    ];

    /** The tabs made of sections, in their order on the page */
    public const TABS = [
        'tax' => ['bir_business', 'bir_vat', 'bir_machine', 'bir_provider', 'bir_books', 'tax_advanced'],
        'locale' => ['locale_language', 'locale_money', 'locale_time', 'locale_payments', 'locale_advanced'],
    ];

    /** Where a check about something that is not one field points to: the BIR machines list (#86) */
    public const ANCHORS = ['machines' => 'rpos-machines'];

    /** The tabs' names (Config::TABS), for a check that links to another tab */
    public const TAB_NAMES = ['info' => 'config_info', 'general' => 'config_general', 'tax' => 'config_tax', 'locale' => 'config_locale', 'receipt' => 'config_receipt'];

    /** Settings the checks name that live on tabs not made of sections: setting => tab */
    public const ELSEWHERE = ['company' => 'info', 'address' => 'info', 'return_policy' => 'info', 'receipt_template' => 'receipt', 'receiving_calculate_average_price' => 'general', 'rpos_cash_open_required' => 'general'];

    /** The tab a setting is on ('tax', 'locale', 'info' …), null when none shows it */
    public static function tab_of(string $field): ?string
    {
        foreach (self::TABS as $tab => $sections) {
            if (in_array($field, self::fields($sections), true)) {
                return $tab;
            }
        }

        return self::ELSEWHERE[$field] ?? null;
    }

    /** The settings of $sections, in order */
    public static function fields(array $sections): array
    {
        $fields = [];
        foreach ($sections as $id) {
            array_push($fields, ...self::ALL[$id]);
        }

        return $fields;
    }

    /** Which check list a section's problems come from: 'tax' (Checks::tax), 'locale' (Checks::locale), 'shop' (Checks::shop) */
    public static function family(string $id): string
    {
        if ($id === 'cash_open') {
            return 'shop';
        }

        return in_array($id, self::TABS['locale'], true) ? 'locale' : 'tax';
    }

    /**
     * A section drawn: views/sections/<id>.php with $data (c: the settings, v: their reader, and what the section reads:
     * vat, problems, lists …)
     */
    public static function render(string $id, array $data): string
    {
        if (!isset(self::ALL[$id])) {
            throw new \InvalidArgumentException('radiance-pos: no Settings section ' . $id);
        }
        $c = $data['c'] ??= [];
        $data['v'] ??= static fn (string $key, string $default = ''): string => array_key_exists($key, $c) ? (string) $c[$key] : $default;
        $data['section'] = $id;

        return (static function (string $__file, array $__data): string {
            extract($__data, EXTR_SKIP);
            ob_start();
            require $__file;

            return (string) ob_get_clean();
        })(dirname(__DIR__) . '/views/sections/' . $id . '.php', $data);
    }
}
