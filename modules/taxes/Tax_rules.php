<?php
/**
 * The rules of RadOSPOS's Taxes screen (controllers/Taxes.php, models/Tax*.php, views/taxes/*), as plain PHP (no
 * framework, no connection) so they are unit-tested: what the four tabs post, what is refused, and how a tax rate is
 * read. Errors are language keys with their arguments ("lang:<key>" a label, "text:<value>" what was typed);
 * message() puts them into words.
 *
 * Every check runs on the server (DECISIONS.md "fixed outright"). OSPOS checked only in the browser, only for the rows
 * that were on the page when it loaded, and then posted the raw text to MySQL (strict mode), so:
 * - a blank or non-number sequence failed the whole save with "changes not saved" (here: the field is named);
 * - a code, name or group longer than its column was refused by MySQL (here: refused with its length, never cut);
 * - a tax rate that was not a number (or above 10^14) was saved as 0 (parse_decimals returned false); more decimals
 *   than DECIMAL(15,4) were rounded by MySQL. Here both are refused, so a rate saved is always the rate typed.
 * Text is kept as typed (OSPOS ran xss_clean on it); the pages escape it.
 */
final class Tax_rules
{
    /** Tax_lib::TAX_TYPE_EXCLUDED / TAX_TYPE_INCLUDED */
    public const TAX_TYPE_EXCLUDED = 1;
    public const TAX_TYPE_INCLUDED = 0;

    /** Rounding_mode: code => enum_lang key, in OSPOS's order (ReflectionClass constants) */
    public const ROUNDING = [
        1 => 'enum_half_up',
        2 => 'enum_half_down',
        3 => 'enum_half_even',
        4 => 'enum_half_odd',
        5 => 'enum_round_up',
        6 => 'enum_round_down',
        7 => 'enum_half_five',
    ];
    public const HALF_UP = 1;

    /** The OSPOS columns (core/schema_map.php): varchar lengths, and tinyint(1) for the sequences */
    public const CODE_MAX = 32;
    public const CATEGORY_MAX = 32;
    public const GROUP_MAX = 32;
    public const TEXT_MAX = 255;
    public const SEQUENCE_MIN = -128;
    public const SEQUENCE_MAX = 127;

    /** DECIMAL(15,4): 11 whole digits, 4 decimals */
    public const RATE_SCALE = 4;
    public const RATE_LIMIT = 1000000000000000;

    /**
     * Text as the shop's MySQL collation compared it (utf8 *_ci, PAD SPACE): letter case and trailing spaces do not
     * count. Used for duplicates and for finding a removed tax code again.
     */
    public static function key(string $text): string
    {
        return mb_strtolower(rtrim($text, ' '));
    }

    /**
     * Tax Codes tab (save_tax_codes): tax_code[], tax_code_name[], city[], state[], tax_code_id[] posted side by side.
     * A row with tax_code_id -1 was added on the page; OSPOS's browser check then also required its name.
     * @return array{rows: list<array{id: int|null, tax_code: string, tax_code_name: string, city: string, state: string}>, errors: list<array{row: int, field: string, key: string, args: list<string>}>}
     */
    public static function code_rows(array $post): array
    {
        $codes = self::column($post, 'tax_code');
        $names = self::column($post, 'tax_code_name');
        $cities = self::column($post, 'city');
        $states = self::column($post, 'state');
        $rows = [];
        $errors = [];
        $seen = [];
        foreach ($codes as $i => $code) {
            $row = [
                'id' => self::posted_id($post, 'tax_code_id', $i),
                'tax_code' => $code,
                'tax_code_name' => $names[$i] ?? '',
                'city' => $cities[$i] ?? '',
                'state' => $states[$i] ?? '',
            ];
            if (trim($code) === '') {
                $errors[] = self::error($i, 'tax_code', 'taxes_tax_code_required');
            } elseif (str_contains($code, '_')) {
                $errors[] = self::error($i, 'tax_code', 'taxes_tax_code_invalid_chars');
            } elseif (isset($seen[self::key($code)])) {
                $errors[] = self::error($i, 'tax_code', 'taxes_tax_code_duplicate');
            } elseif (mb_strlen($code) > self::CODE_MAX) {
                $errors[] = self::error($i, 'tax_code', 'rpos_catalogue_too_long', 'lang:taxes_tax_code', 'text:' . self::CODE_MAX);
            }
            $seen[self::key($code)] = true;
            if ($row['id'] === null && trim($row['tax_code_name']) === '') {
                $errors[] = self::error($i, 'tax_code_name', 'rpos_catalogue_required', 'lang:taxes_tax_code_name');
            }
            foreach (['tax_code_name' => 'taxes_tax_code_name', 'city' => 'taxes_city', 'state' => 'taxes_state'] as $field => $label) {
                if (mb_strlen($row[$field]) > self::TEXT_MAX) {
                    $errors[] = self::error($i, $field, 'rpos_catalogue_too_long', 'lang:' . $label, 'text:' . self::TEXT_MAX);
                }
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            // the page always posts at least one row (its − is hidden on the last one); none at all would remove every code
            $errors[] = self::error(0, 'tax_code', 'taxes_tax_code_required');
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * Tax Categories tab (save_tax_categories): tax_category[], tax_group_sequence[], tax_category_id[]
     * @return array{rows: list<array{id: int|null, tax_category: string, tax_group_sequence: int, sequence_text: string}>, errors: list<array{row: int, field: string, key: string, args: list<string>}>}
     */
    public static function category_rows(array $post): array
    {
        $names = self::column($post, 'tax_category');
        $sequences = self::column($post, 'tax_group_sequence');
        $rows = [];
        $errors = [];
        $seen = [];
        foreach ($names as $i => $name) {
            if (trim($name) === '') {
                $errors[] = self::error($i, 'tax_category', 'taxes_tax_category_required');
            } elseif (str_contains($name, '_')) {
                $errors[] = self::error($i, 'tax_category', 'taxes_tax_category_invalid_chars');
            } elseif (isset($seen[self::key($name)])) {
                $errors[] = self::error($i, 'tax_category', 'taxes_tax_category_duplicate');
            } elseif (mb_strlen($name) > self::CATEGORY_MAX) {
                $errors[] = self::error($i, 'tax_category', 'rpos_catalogue_too_long', 'lang:taxes_tax_category', 'text:' . self::CATEGORY_MAX);
            }
            $seen[self::key($name)] = true;
            $sequence = self::sequence($sequences[$i] ?? '');
            if ($sequence === null) {
                $errors[] = self::error($i, 'tax_group_sequence', 'rpos_catalogue_sequence_number', 'lang:taxes_tax_group_sequence');
            }
            $rows[] = ['id' => self::posted_id($post, 'tax_category_id', $i), 'tax_category' => $name, 'tax_group_sequence' => (int) $sequence, 'sequence_text' => $sequences[$i] ?? ''];
        }
        if ($rows === []) {
            $errors[] = self::error(0, 'tax_category', 'taxes_tax_category_required');
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * Tax Jurisdictions tab (save_tax_jurisdictions): jurisdiction_name[], tax_group[], tax_type[],
     * reporting_authority[], tax_group_sequence[], cascade_sequence[], jurisdiction_id[]. A tax group must be unique
     * among the posted rows (Taxes::save_tax_jurisdictions) and against every stored row, removed ones too (the table's
     * unique key, which made OSPOS fail with "changes not saved"); $groups: stored tax group key => jurisdiction id.
     * @param array<string, int> $groups
     * @return array{rows: list<array{id: int|null, jurisdiction_name: string, tax_group: string, tax_type: int, type_text: string, reporting_authority: string, tax_group_sequence: int, cascade_sequence: int, sequence_text: string, cascade_text: string}>, errors: list<array{row: int, field: string, key: string, args: list<string>}>}
     */
    public static function jurisdiction_rows(array $post, array $groups): array
    {
        $names = self::column($post, 'jurisdiction_name');
        $tax_groups = self::column($post, 'tax_group');
        $types = self::column($post, 'tax_type');
        $authorities = self::column($post, 'reporting_authority');
        $sequences = self::column($post, 'tax_group_sequence');
        $cascades = self::column($post, 'cascade_sequence');
        $rows = [];
        $errors = [];
        $seen = [];
        $seen_groups = [];
        foreach ($names as $i => $name) {
            $id = self::posted_id($post, 'jurisdiction_id', $i);
            if (trim($name) === '') {
                $errors[] = self::error($i, 'jurisdiction_name', 'taxes_tax_jurisdiction_required');
            } elseif (str_contains($name, '_')) {
                $errors[] = self::error($i, 'jurisdiction_name', 'taxes_tax_jurisdiction_invalid_chars');
            } elseif (isset($seen[self::key($name)])) {
                $errors[] = self::error($i, 'jurisdiction_name', 'taxes_tax_jurisdiction_duplicate');
            } elseif (mb_strlen($name) > self::TEXT_MAX) {
                $errors[] = self::error($i, 'jurisdiction_name', 'rpos_catalogue_too_long', 'lang:taxes_jurisdiction_name', 'text:' . self::TEXT_MAX);
            }
            $seen[self::key($name)] = true;

            $group = $tax_groups[$i] ?? '';
            $group_key = self::key($group);
            if (trim($group) === '') {
                $errors[] = self::error($i, 'tax_group', 'rpos_catalogue_required', 'lang:taxes_tax_group');
            } elseif (mb_strlen($group) > self::GROUP_MAX) {
                $errors[] = self::error($i, 'tax_group', 'rpos_catalogue_too_long', 'lang:taxes_tax_group', 'text:' . self::GROUP_MAX);
            } elseif (isset($seen_groups[$group_key]) || (isset($groups[$group_key]) && $groups[$group_key] !== $id)) {
                $errors[] = self::error($i, 'tax_group', 'taxes_tax_group_not_unique', 'text:' . $group);
            }
            $seen_groups[$group_key] = true;

            $type = $types[$i] ?? '';
            if ($type !== (string) self::TAX_TYPE_EXCLUDED && $type !== (string) self::TAX_TYPE_INCLUDED) {
                $errors[] = self::error($i, 'tax_type', 'rpos_catalogue_choose', 'lang:taxes_tax_type');
            }
            $authority = $authorities[$i] ?? '';
            if (mb_strlen($authority) > self::TEXT_MAX) {
                $errors[] = self::error($i, 'reporting_authority', 'rpos_catalogue_too_long', 'lang:taxes_reporting_authority', 'text:' . self::TEXT_MAX);
            }
            $sequence = self::sequence($sequences[$i] ?? '');
            if ($sequence === null) {
                $errors[] = self::error($i, 'tax_group_sequence', 'rpos_catalogue_sequence_number', 'lang:taxes_tax_group_sequence');
            }
            $cascade = self::sequence($cascades[$i] ?? '');
            if ($cascade === null) {
                $errors[] = self::error($i, 'cascade_sequence', 'rpos_catalogue_sequence_number', 'lang:taxes_cascade_sequence');
            }
            $rows[] = [
                'id' => $id,
                'jurisdiction_name' => $name,
                'tax_group' => $group,
                'tax_type' => (int) $type,
                'type_text' => $type,
                'reporting_authority' => $authority,
                'tax_group_sequence' => (int) $sequence,
                'cascade_sequence' => (int) $cascade,
                'sequence_text' => $sequences[$i] ?? '',
                'cascade_text' => $cascades[$i] ?? '',
            ];
        }
        if ($rows === []) {
            $errors[] = self::error(0, 'jurisdiction_name', 'taxes_tax_jurisdiction_required');
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * The tax rate form (Taxes::save): a tax code, category and jurisdiction the page offers (not removed), the rate
     * as parse_tax() reads it in the shop's number format, and a rounding code.
     * @param array{codes: array<int, string>, categories: array<int, string>, jurisdictions: array<int, string>, locale: string, grouping: bool} $context
     * @return array{rate: array{rate_tax_code_id: int, rate_tax_category_id: int, rate_jurisdiction_id: int, tax_rate: int, tax_rounding_code: int}, errors: array<string, array{key: string, args: list<string>}>}
     */
    public static function rate(array $post, array $context): array
    {
        $errors = [];
        $pick = static function (string $field, array $options, string $label) use ($post, &$errors): int {
            $value = is_string($post[$field] ?? null) ? $post[$field] : '';
            if (!ctype_digit($value) || !isset($options[(int) $value])) {
                $errors[$field] = ['key' => 'rpos_catalogue_choose', 'args' => ['lang:' . $label]];

                return 0;
            }

            return (int) $value;
        };
        $code = $pick('rate_tax_code_id', $context['codes'], 'taxes_tax_code');
        $category = $pick('rate_tax_category_id', $context['categories'], 'taxes_tax_category');
        $jurisdiction = $pick('rate_jurisdiction_id', $context['jurisdictions'], 'taxes_tax_jurisdiction');

        $text = is_string($post['tax_rate'] ?? null) ? $post['tax_rate'] : '';
        $rate = self::parse_rate($text, $context['locale'], $context['grouping']);
        if (is_string($rate)) {
            $errors['tax_rate'] = ['key' => $rate, 'args' => []];
            $rate = 0;
        }

        $rounding = is_string($post['tax_rounding_code'] ?? null) ? $post['tax_rounding_code'] : '';
        if (!ctype_digit($rounding) || !isset(self::ROUNDING[(int) $rounding])) {
            $errors['tax_rounding_code'] = ['key' => 'rpos_catalogue_choose', 'args' => ['lang:taxes_tax_rounding']];
            $rounding = (string) self::HALF_UP;
        }

        return [
            'rate' => [
                'rate_tax_code_id' => $code,
                'rate_tax_category_id' => $category,
                'rate_jurisdiction_id' => $jurisdiction,
                'tax_rate' => $rate,
                'tax_rounding_code' => (int) $rounding,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * parse_tax(): a typed rate in the shop's number format -> ten-thousandths (DECIMAL(15,4)), or the language key of
     * what is wrong. A "%" after the number is allowed (ICU stopped there too, and the field shows one); thousands
     * separators only where they belong, and only when the shop groups thousands.
     */
    public static function parse_rate(string $text, string $locale, bool $grouping): int|string
    {
        $text = trim($text);
        if (str_ends_with($text, '%')) {
            $text = rtrim(substr($text, 0, -1));
        }
        if ($text === '') {
            return 'taxes_tax_rate_required';
        }
        [$decimal, $group] = \RposConfig\NumberLocale::symbols($locale);
        $group = str_replace(["\u{00A0}", "\u{202F}"], ' ', $group);
        $plain = str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);
        $whole = '[0-9]+';
        if ($grouping && $group !== '') {
            $whole = '(?:[0-9]{1,3}(?:' . preg_quote($group, '/') . '[0-9]{3})+|[0-9]+)';
        }
        if (!preg_match('/^([+-]?)(' . $whole . ')?(?:' . preg_quote($decimal, '/') . '([0-9]*))?$/u', $plain, $m) || (($m[2] ?? '') === '' && ($m[3] ?? '') === '')) {
            return 'taxes_tax_rate_numeric';
        }
        $digits = $group === '' ? ($m[2] ?? '') : str_replace($group, '', $m[2] ?? '');
        $fraction = $m[3] ?? '';
        if (strlen(rtrim($fraction, '0')) > self::RATE_SCALE) {
            return 'rpos_catalogue_tax_rate_decimals';
        }
        $digits = ltrim($digits, '0');
        if (strlen($digits) > 11) {
            return 'taxes_tax_rate_numeric';
        }
        $value = \Radiance\Money::parse(($m[1] === '-' ? '-' : '') . ($digits === '' ? '0' : $digits) . ($fraction !== '' ? '.' . $fraction : ''), self::RATE_SCALE);

        return abs($value) >= self::RATE_LIMIT ? 'taxes_tax_rate_numeric' : $value;
    }

    /** A rate as the list and the form show it: the stored DECIMAL(15,4) as MySQL prints it ("12.0000") */
    public static function rate_text(int $ten_thousandths): string
    {
        return \Radiance\Money::to_decimal($ten_thousandths, self::RATE_SCALE);
    }

    /** Rounding_mode::get_rounding_code_name(): the mode's name, "Unknown" for 0 (empty) */
    public static function rounding_name(int $code): string
    {
        return isset(self::ROUNDING[$code]) ? \Radiance\Lang::line(self::ROUNDING[$code]) : \Radiance\Lang::line('common_unknown');
    }

    /** A tinyint(1) sequence: a whole number from -128 to 127, or null */
    public static function sequence(string $text): ?int
    {
        $text = trim($text);
        if (!preg_match('/^[+-]?[0-9]{1,3}$/', $text)) {
            return null;
        }
        $value = (int) $text;

        return $value >= self::SEQUENCE_MIN && $value <= self::SEQUENCE_MAX ? $value : null;
    }

    /** One posted column as a list of strings (anything else becomes '') */
    public static function column(array $post, string $name): array
    {
        $values = is_array($post[$name] ?? null) ? array_values($post[$name]) : [];

        return array_map(static fn ($v): string => is_string($v) ? $v : '', $values);
    }

    /**
     * An error in words: its language key filled with its arguments, each "lang:<key>" (a label, in the person's
     * language) or "text:<value>" (what was typed)
     * @param array{key: string, args: list<string>} $error
     */
    public static function message(array $error): string
    {
        $line = \Radiance\Lang::line($error['key']);
        $args = [];
        foreach ($error['args'] as $i => $arg) {
            $args[] = str_starts_with($arg, 'lang:') ? self::label(substr($arg, 5), !str_starts_with($line, '%' . ($i + 1))) : (string) substr($arg, 5);
        }

        return \Radiance\Lang::line($error['key'], ...$args);
    }

    /**
     * A label for a sentence: inside one it starts small ("Kailangang ilagay ang pangalan ng tax code"), unless it is
     * written in title case ("Choose the Tax Code.") or in capitals (VAT)
     */
    private static function label(string $key, bool $inside): string
    {
        $label = \Radiance\Lang::line($key);
        if ($inside && preg_match('/^\p{Lu}\p{Ll}/u', $label) && !preg_match('/^\S+\s+\p{Lu}/u', $label)) {
            $label = mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1);
        }

        return $label;
    }

    /** The row's hidden id: a stored id, or null for a row added on the page (-1) */
    private static function posted_id(array $post, string $name, int $i): ?int
    {
        $id = self::column($post, $name)[$i] ?? '';

        return ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
    }

    /** @return array{row: int, field: string, key: string, args: list<string>} */
    private static function error(int $row, string $field, string $key, string ...$args): array
    {
        return ['row' => $row, 'field' => $field, 'key' => $key, 'args' => $args];
    }
}
