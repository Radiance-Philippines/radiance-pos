<?php
namespace RposConfig;

use Radiance\Lang;

/**
 * The fixed choices on the Settings tabs, as RadOSPOS offers them (helpers/locale_helper.php, libraries/Sale_lib.php,
 * libraries/Barcode_lib.php, models/enums/Rounding_mode.php, views/configs/*.php). Saving checks a posted choice
 * against these lists, so a value no option has is never stored.
 */
final class Options
{
    /** get_languages(): "code:CodeIgniter language" => name */
    public const LANGUAGES = [
        'en-US:english' => 'English (United States)',
        'tl-PH:talong' => 'Tagalog (Philippines)',
    ];

    /** get_dateformats() */
    public const DATEFORMATS = [
        'd/m/Y' => 'dd/mm/yyyy',
        'd.m.Y' => 'dd.mm.yyyy',
        'm/d/Y' => 'mm/dd/yyyy',
        'Y/m/d' => 'yyyy/mm/dd',
        'd/m/y' => 'dd/mm/yy',
        'm/d/y' => 'mm/dd/yy',
        'y/m/d' => 'yy/mm/dd',
    ];

    /** get_timeformats(): every shop shows AM/PM (owner, 2026-10-21; RadOSPOS register C-054) */
    public const TIMEFORMATS = [
        'h:i:s a' => 'hh:mm:ss am/pm',
        'h:i:s A' => 'hh:mm:ss AM/PM',
    ];

    /** Rounding_mode constants, in declaration order => enum_ language key */
    public const ROUNDING = [
        1 => 'enum_half_up',
        2 => 'enum_half_down',
        3 => 'enum_half_even',
        4 => 'enum_half_odd',
        5 => 'enum_round_up',
        6 => 'enum_round_down',
        7 => 'enum_half_five',
    ];

    /** Barcode_lib::$supported_barcodes */
    public const BARCODES = ['Code39' => 'Code 39', 'Code128' => 'Code 128', 'Ean8' => 'EAN 8', 'Ean13' => 'EAN 13'];

    /** The fonts in RadOSPOS public/fonts (Barcode_lib::listfonts reads that folder; radiance-pos has none yet) */
    public const BARCODE_FONTS = ['Arial.ttf', 'SansationLight.ttf', 'b-de-bonita-shadow.ttf', 'fontawesome-webfont.ttf'];

    /** Config::index image_allowed_types */
    public const IMAGE_TYPES = ['jpg', 'jpeg', 'gif', 'svg', 'webp', 'bmp', 'png', 'tif', 'tiff'];

    public const RECEIPT_TEMPLATES = [
        'receipt_bir' => 'config_receipt_bir',
        'receipt_default' => 'config_receipt_default',
        'receipt_short' => 'config_receipt_short',
        'receipt_tablet_long' => 'config_receipt_tablet_long',
        'receipt_tablet_short' => 'config_receipt_tablet_short',
    ];

    public const CHECK_BEHAVIOURS = ['always', 'never', 'last'];

    public const PROTOCOLS = ['mail' => 'mail', 'sendmail' => 'sendmail', 'smtp' => 'smtp'];

    public const SMTP_CRYPTO = ['' => 'None', 'tls' => 'TLS', 'ssl' => 'SSL'];

    public const LOGIN_FORMS = ['floating_labels' => 'config_floating_labels', 'input_groups' => 'config_input_groups'];

    public const GIFTCARD_NUMBERS = ['series' => 'config_giftcard_series', 'random' => 'config_giftcard_random'];

    public const BARCODE_CONTENT = ['id' => 'config_barcode_id', 'number' => 'config_barcode_number'];

    /** "value => label" for a select whose labels are language keys */
    public static function translated(array $keys): array
    {
        return array_map(static fn (string $key): string => Lang::line($key), $keys);
    }

    public static function rounding(): array
    {
        return self::translated(self::ROUNDING);
    }

    public static function receipt_templates(): array
    {
        return self::translated(self::RECEIPT_TEMPLATES);
    }

    /** Sale_lib::get_line_sequence_options */
    public static function line_sequences(): array
    {
        return ['0' => Lang::line('sales_entry'), '1' => Lang::line('sales_group_by_type'), '2' => Lang::line('sales_group_by_category')];
    }

    /** Sale_lib::get_invoice_type_options */
    public static function invoice_types(): array
    {
        return [
            'invoice' => Lang::line('sales_invoice_type_invoice'),
            'tax_invoice' => Lang::line('sales_invoice_type_tax_invoice'),
            'custom_invoice' => Lang::line('sales_invoice_type_custom_invoice'),
            'custom_tax_invoice' => Lang::line('sales_invoice_type_custom_tax_invoice'),
        ];
    }

    /** views/configs/locale_config.php payment_options_order (cashgcash: RadOSPOS register C-001) */
    public static function payment_orders(): array
    {
        $cash = Lang::line('sales_cash');
        $debit = Lang::line('sales_debit');
        $credit = Lang::line('sales_credit');

        return [
            'cashdebitcredit' => $cash . ' / ' . $debit . ' / ' . $credit,
            'debitcreditcash' => $debit . ' / ' . $credit . ' / ' . $cash,
            'debitcashcredit' => $debit . ' / ' . $cash . ' / ' . $credit,
            'creditdebitcash' => $credit . ' / ' . $debit . ' / ' . $cash,
            'creditcashdebit' => $credit . ' / ' . $cash . ' / ' . $debit,
            'cashgcash' => $cash . ' / ' . Lang::line('sales_gcash'),
        ];
    }

    public static function financial_years(): array
    {
        $months = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
        $years = [];
        foreach ($months as $i => $month) {
            $years[(string) ($i + 1)] = Lang::line('config_financial_year_' . $month);
        }

        return $years;
    }

    /** views/configs/general_config.php search suggestion columns ($with_none: columns 2 and 3) */
    public static function suggestion_columns(bool $with_none): array
    {
        $columns = $with_none ? ['' => Lang::line('config_none')] : [];

        return $columns + [
            'name' => Lang::line('items_name'),
            'item_number' => Lang::line('items_number_information'),
            'unit_price' => Lang::line('items_unit_price'),
            'cost_price' => Lang::line('items_cost_price'),
        ];
    }

    /** views/configs/barcode_config.php label rows (rows 2 and 3 also offer the item number) */
    public static function barcode_rows(bool $with_item_code): array
    {
        $rows = [
            'not_show' => Lang::line('config_none'),
            'name' => Lang::line('items_name'),
            'category' => Lang::line('items_category'),
            'cost_price' => Lang::line('items_cost_price'),
            'unit_price' => Lang::line('items_unit_price'),
        ];
        if ($with_item_code) {
            $rows['item_code'] = Lang::line('items_item_number');
        }
        $rows['company_name'] = Lang::line('suppliers_company_name');

        return $rows;
    }

    /** Barcode_lib::listfonts: key 0 is "none" (array_unshift), then the .ttf files by name */
    public static function barcode_fonts(?string $folder = null): array
    {
        $fonts = [];
        if ($folder !== null && is_dir($folder)) {
            foreach (scandir($folder) ?: [] as $file) {
                if (substr($file, -4) === '.ttf') {
                    $fonts[$file] = $file;
                }
            }
        }
        if ($fonts === []) {
            $fonts = array_combine(self::BARCODE_FONTS, self::BARCODE_FONTS);
        }
        // Arial.ttf is not shipped (Monotype's licence does not allow it) but stays a choice, as on RadOSPOS: the barcode
        // sheet draws it with the device's own Arial
        $fonts += ['Arial.ttf' => 'Arial.ttf'];
        ksort($fonts, SORT_FLAG_CASE | SORT_STRING);

        return ['0' => Lang::line('config_none')] + $fonts;
    }

    /** get_timezones() (Asia/Manila is Radiance's: register C-055) */
    public static function timezones(): array
    {
        return [
            'Pacific/Midway' => '(GMT-11:00) Midway Island, Samoa',
            'America/Adak' => '(GMT-10:00) Hawaii-Aleutian',
            'Etc/GMT+10' => '(GMT-10:00) Hawaii',
            'Pacific/Marquesas' => '(GMT-09:30) Marquesas Islands',
            'Pacific/Gambier' => '(GMT-09:00) Gambier Islands',
            'America/Anchorage' => '(GMT-09:00) Alaska',
            'America/Ensenada' => '(GMT-08:00) Tijuana, Baja California',
            'Etc/GMT+8' => '(GMT-08:00) Pitcairn Islands',
            'America/Los_Angeles' => '(GMT-08:00) Pacific Time (US & Canada)',
            'America/Denver' => '(GMT-07:00) Mountain Time (US & Canada)',
            'America/Chihuahua' => '(GMT-07:00) Chihuahua, La Paz, Mazatlan',
            'America/Dawson_Creek' => '(GMT-07:00) Arizona',
            'America/Belize' => '(GMT-06:00) Saskatchewan, Central America',
            'America/Mexico_City' => '(GMT-06:00) Guadalajara, Mexico City, Monterrey',
            'Chile/EasterIsland' => '(GMT-06:00) Easter Island',
            'America/Chicago' => '(GMT-06:00) Central Time (US & Canada)',
            'America/New_York' => '(GMT-05:00) Eastern Time (US & Canada)',
            'America/Cancun' => '(GMT-05:00) Cancun',
            'America/Havana' => '(GMT-05:00) Cuba',
            'America/Bogota' => '(GMT-05:00) Bogota, Lima, Quito, Rio Branco',
            'America/Caracas' => '(GMT-04:30) Caracas',
            'America/Santiago' => '(GMT-04:00) Santiago',
            'America/La_Paz' => '(GMT-04:00) La Paz',
            'Atlantic/Stanley' => '(GMT-04:00) Falkland Islands',
            'America/Campo_Grande' => '(GMT-04:00) Brazil',
            'America/Goose_Bay' => '(GMT-04:00) Atlantic Time (Goose Bay)',
            'America/Glace_Bay' => '(GMT-04:00) Atlantic Time (Canada)',
            'America/St_Johns' => '(GMT-03:30) Newfoundland',
            'America/Araguaina' => '(GMT-03:00) UTC-3',
            'America/Montevideo' => '(GMT-03:00) Montevideo',
            'America/Miquelon' => '(GMT-03:00) Miquelon, St. Pierre',
            'America/Godthab' => '(GMT-03:00) Greenland',
            'America/Argentina/Buenos_Aires' => '(GMT-03:00) Buenos Aires',
            'America/Sao_Paulo' => '(GMT-03:00) Brasilia',
            'America/Noronha' => '(GMT-02:00) Mid-Atlantic',
            'Atlantic/Cape_Verde' => '(GMT-01:00) Cape Verde Is.',
            'Atlantic/Azores' => '(GMT-01:00) Azores',
            'Europe/Belfast' => '(GMT) Greenwich Mean Time : Belfast',
            'Europe/Dublin' => '(GMT) Greenwich Mean Time : Dublin',
            'Europe/Lisbon' => '(GMT) Greenwich Mean Time : Lisbon',
            'Europe/London' => '(GMT) Greenwich Mean Time : London',
            'Africa/Abidjan' => '(GMT) Monrovia, Reykjavik',
            'Europe/Amsterdam' => '(GMT+01:00) Amsterdam, Berlin, Bern, Rome, Stockholm, Vienna',
            'Europe/Belgrade' => '(GMT+01:00) Belgrade, Bratislava, Budapest, Ljubljana, Prague',
            'Europe/Brussels' => '(GMT+01:00) Brussels, Copenhagen, Madrid, Paris',
            'Africa/Algiers' => '(GMT+01:00) West Central Africa',
            'Africa/Windhoek' => '(GMT+01:00) Windhoek',
            'Asia/Beirut' => '(GMT+02:00) Beirut',
            'Africa/Cairo' => '(GMT+02:00) Cairo',
            'Asia/Gaza' => '(GMT+02:00) Gaza',
            'Africa/Blantyre' => '(GMT+02:00) Harare, Pretoria',
            'Asia/Jerusalem' => '(GMT+02:00) Jerusalem',
            'Europe/Minsk' => '(GMT+02:00) Minsk',
            'Asia/Damascus' => '(GMT+02:00) Syria',
            'Europe/Moscow' => '(GMT+03:00) Moscow, St. Petersburg, Volgograd',
            'Africa/Addis_Ababa' => '(GMT+03:00) Nairobi',
            'Asia/Tehran' => '(GMT+03:30) Tehran',
            'Asia/Dubai' => '(GMT+04:00) Abu Dhabi, Muscat',
            'Asia/Yerevan' => '(GMT+04:00) Yerevan',
            'Asia/Kabul' => '(GMT+04:30) Kabul',
            'Asia/Baku' => '(GMT+04:00) Baku',
            'Asia/Yekaterinburg' => '(GMT+05:00) Ekaterinburg',
            'Asia/Tashkent' => '(GMT+05:00) Tashkent',
            'Asia/Kolkata' => '(GMT+05:30) Chennai, Kolkata, Mumbai, New Delhi',
            'Asia/Katmandu' => '(GMT+05:45) Kathmandu',
            'Asia/Dhaka' => '(GMT+06:00) Astana, Dhaka',
            'Asia/Novosibirsk' => '(GMT+06:00) Novosibirsk',
            'Asia/Rangoon' => '(GMT+06:30) Yangon (Rangoon)',
            'Asia/Bangkok' => '(GMT+07:00) Bangkok, Hanoi, Jakarta',
            'Asia/Krasnoyarsk' => '(GMT+07:00) Krasnoyarsk',
            'Asia/Manila' => '(GMT+08:00) Manila',
            'Asia/Hong_Kong' => '(GMT+08:00) Beijing, Chongqing, Hong Kong, Urumqi',
            'Asia/Irkutsk' => '(GMT+08:00) Irkutsk, Ulaan Bataar',
            'Australia/Perth' => '(GMT+08:00) Perth',
            'Australia/Eucla' => '(GMT+08:45) Eucla',
            'Asia/Tokyo' => '(GMT+09:00) Osaka, Sapporo, Tokyo',
            'Asia/Seoul' => '(GMT+09:00) Seoul',
            'Asia/Yakutsk' => '(GMT+09:00) Yakutsk',
            'Australia/Adelaide' => '(GMT+09:30) Adelaide',
            'Australia/Darwin' => '(GMT+09:30) Darwin',
            'Australia/Brisbane' => '(GMT+10:00) Brisbane',
            'Australia/Hobart' => '(GMT+10:00) Hobart',
            'Asia/Vladivostok' => '(GMT+10:00) Vladivostok',
            'Australia/Lord_Howe' => '(GMT+10:30) Lord Howe Island',
            'Etc/GMT-11' => '(GMT+11:00) Solomon Is., New Caledonia',
            'Asia/Magadan' => '(GMT+11:00) Magadan',
            'Pacific/Norfolk' => '(GMT+11:30) Norfolk Island',
            'Asia/Anadyr' => '(GMT+12:00) Anadyr, Kamchatka',
            'Pacific/Auckland' => '(GMT+12:00) Auckland, Wellington',
            'Etc/GMT-12' => '(GMT+12:00) Fiji, Kamchatka, Marshall Is.',
            'Pacific/Chatham' => '(GMT+12:45) Chatham Islands',
            'Pacific/Tongatapu' => '(GMT+13:00) Nuku\'alofa',
            'Pacific/Kiritimati' => '(GMT+14:00) Kiritimati'
        ];
    }

    /**
     * The Locale tab's language choice for the stored setting (RadOSPOS register C-057): the option whose code is the
     * shop's language_code, so a Taglish shop shows Tagalog even when an old save left "tl-PH:english"
     */
    public static function language_choice(string $language_code, string $language): string
    {
        $exact = $language_code . ':' . $language;
        if (isset(self::LANGUAGES[$exact])) {
            return $exact;
        }
        foreach (array_keys(self::LANGUAGES) as $choice) {
            if (strcasecmp(explode(':', $choice)[0], $language_code) === 0) {
                return $choice;
            }
        }

        return 'en-US:english';
    }
}
