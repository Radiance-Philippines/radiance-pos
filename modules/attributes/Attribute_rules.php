<?php
/**
 * The rules of RadOSPOS's Attributes screen (controllers/Attributes.php, models/Attribute.php, views/attributes/*), as
 * plain PHP (no framework, no connection) so they are unit-tested: what the definition form saves, which type changes
 * it allows (the choices views/attributes/form.php leaves in the list), dropdown values, and the list's visibility
 * column. Errors are language keys with their arguments ("lang:<key>" a label, "text:<value>" what was typed).
 *
 * Every check runs on the server (DECISIONS.md "fixed outright"); OSPOS checked only in the browser:
 * - the type changes only as the form offers it: DATE, DECIMAL and GROUP never change, DROPDOWN and CHECKBOX change
 *   to DROPDOWN, TEXT or CHECKBOX, TEXT to anything but GROUP; the category dropdown (definition -1, Settings >
 *   "Category dropdown") keeps its name and type (its fields are disabled there);
 * - the group is a group the form offers; the name, the unit and every value fit their columns (refused, never cut);
 * - a value never holds "_" or "|" (Attribute's separators in the items list), and the same value is not added twice
 *   to one dropdown (OSPOS added it again, and the item form then offered it twice).
 */
final class Attribute_rules
{
    /** constants.php DEFINITION_TYPES: the form posts the index */
    public const TYPES = ['GROUP', 'DROPDOWN', 'DECIMAL', 'TEXT', 'DATE', 'CHECKBOX'];

    /** Attribute::SHOW_IN_* (get_definition_flags(): in the class's order) => the visibility's language key */
    public const FLAGS = [
        1 => 'attributes_show_in_items_visibility',
        2 => 'attributes_show_in_sales_visibility',
        4 => 'attributes_show_in_receivings_visibility',
    ];
    public const SHOW_ALL = 7;

    /** constants.php */
    public const NO_DEFINITION_ID = 0;
    public const CATEGORY_DEFINITION_ID = -1;

    /** The columns (core/schema_map.php): definition_name and attribute_value varchar(255), definition_unit varchar(16) */
    public const NAME_MAX = 255;
    public const UNIT_MAX = 16;
    public const VALUE_MAX = 255;

    /**
     * The types a definition may become (views/attributes/form.php disable_definition_types): a new one any type (the
     * list starts on GROUP, its own option hidden); DATE, DECIMAL and a saved GROUP none (the list is disabled);
     * DROPDOWN and CHECKBOX hide GROUP, DATE and DECIMAL; TEXT hides GROUP.
     * @return list<string>
     */
    public static function allowed_types(?string $from, bool $category = false): array
    {
        if ($from === null) {
            return self::TYPES;
        }
        if ($category || in_array($from, ['DATE', 'DECIMAL', 'GROUP'], true)) {
            return [$from];
        }
        if ($from === 'DROPDOWN' || $from === 'CHECKBOX') {
            return ['DROPDOWN', 'TEXT', 'CHECKBOX'];
        }

        return ['DROPDOWN', 'DECIMAL', 'TEXT', 'DATE', 'CHECKBOX'];
    }

    /**
     * The posted definition form (Attributes::save_definition)
     * @param array{existing: array<string, mixed>|null, groups: array<int, string>} $context existing: the stored
     *   definition (null = new); groups: the groups the form offers (Attribute::get_definitions_by_type(GROUP))
     * @return array{definition: array{definition_name: string, definition_type: string, definition_unit: string|null, definition_flags: int, definition_fk: int|null}, values: list<string>, errors: array<string, array{key: string, args: list<string>}>}
     */
    public static function definition(array $post, array $context): array
    {
        $errors = [];
        $existing = $context['existing'];
        $category = $existing !== null && (int) $existing['definition_id'] === self::CATEGORY_DEFINITION_ID;
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';

        $name = $category ? (string) $existing['definition_name'] : $text('definition_name');
        if (trim($name) === '') {
            $errors['definition_name'] = self::error('attributes_definition_name_required');
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['definition_name'] = self::error('rpos_catalogue_too_long', 'lang:attributes_definition_name', 'text:' . self::NAME_MAX);
        }

        $from = $existing !== null ? strtoupper((string) $existing['definition_type']) : null;
        $posted_type = $text('definition_type');
        $type = ctype_digit($posted_type) ? (self::TYPES[(int) $posted_type] ?? null) : null;
        if ($category) {
            $type = $from; // its fields are disabled on the form: what is posted does not count
        } elseif ($type === null) {
            if ($from !== null && ($category || in_array($from, ['DATE', 'DECIMAL', 'GROUP'], true))) {
                $type = $from; // a disabled list posts nothing: the type stays
            } else {
                $errors['definition_type'] = self::error('attributes_definition_type_required');
                $type = $from ?? 'GROUP';
            }
        } elseif (!in_array($type, self::allowed_types($from, $category), true) || ($from === 'DROPDOWN' && $type === 'TEXT')) {
            // DROPDOWN -> TEXT is in OSPOS's list, but RadOSPOS refuses it (Attribute::convert_definition_data returns
            // false and nothing is saved): said here before anything is written
            $errors['definition_type'] = self::error('rpos_catalogue_attribute_type_fixed', 'text:' . $type);
        }

        $fk = null;
        if ($category) {
            $fk = $existing['definition_fk'] !== null ? (int) $existing['definition_fk'] : null;
        } elseif ($text('definition_group') !== '') {
            $group = $text('definition_group');
            if (ctype_digit($group) && isset($context['groups'][(int) $group])) {
                $fk = (int) $group;
            } else {
                $errors['definition_group'] = self::error('rpos_catalogue_choose', 'lang:attributes_definition_group');
            }
        }

        // the flags the multi-select posts, OR-ed (Attributes::save_definition); the category dropdown keeps its own
        $flags = 0;
        if ($category) {
            $flags = (int) $existing['definition_flags'];
        } else {
            foreach (is_array($post['definition_flags'] ?? null) ? $post['definition_flags'] : [] as $flag) {
                if (is_string($flag) && ctype_digit($flag) && isset(self::FLAGS[(int) $flag])) {
                    $flags |= (int) $flag;
                }
            }
        }

        $unit = $category ? ($existing['definition_unit'] !== null ? (string) $existing['definition_unit'] : '') : $text('definition_unit');
        if (mb_strlen($unit) > self::UNIT_MAX) {
            $errors['definition_unit'] = self::error('rpos_catalogue_too_long', 'lang:attributes_definition_unit', 'text:' . self::UNIT_MAX);
        }

        // a new dropdown's values, added on the page before the first save (OSPOS posted them as JSON)
        $values = [];
        if ($existing === null && $type === 'DROPDOWN') {
            $posted = is_array($post['definition_values'] ?? null) ? $post['definition_values'] : [];
            foreach ($posted as $value) {
                if (!is_string($value) || $value === '') {
                    continue;
                }
                $problem = self::value_problem($value);
                if ($problem !== null) {
                    $errors['definition_value'] = $problem;
                    continue;
                }
                $values[mb_strtolower(rtrim($value, ' '))] ??= $value;
            }
        }

        return [
            'definition' => [
                'definition_name' => $name,
                'definition_type' => $type,
                'definition_unit' => $unit !== '' ? $unit : null,
                'definition_flags' => $flags,
                'definition_fk' => $fk,
            ],
            'values' => array_values($values),
            'errors' => $errors,
        ];
    }

    /** What is wrong with a dropdown value (null: nothing): no "_" or "|", and it fits attribute_value */
    public static function value_problem(string $value): ?array
    {
        if (preg_match('/[_|]/', $value)) {
            return self::error('attributes_attribute_value_invalid_chars');
        }
        if (mb_strlen($value) > self::VALUE_MAX) {
            return self::error('rpos_catalogue_too_long', 'lang:attributes_definition_values', 'text:' . self::VALUE_MAX);
        }

        return null;
    }

    /**
     * The list's visibility column (get_attribute_definition_data_row): "[Select]" with none, "-" for a group, else
     * the flags' names joined with ", "
     */
    public static function visibility(string $type, int $flags): string
    {
        $names = [];
        foreach (self::FLAGS as $flag => $key) {
            if (($flags & $flag) !== 0) {
                $names[] = \Radiance\Lang::line($key);
            }
        }
        if ($names === []) {
            return \Radiance\Lang::line('common_none_selected_text');
        }

        return strtoupper($type) === 'GROUP' ? '-' : implode(', ', $names);
    }

    /**
     * valid_decimal() (locale_helper.php): digits with an optional fraction and no sign, here also held by
     * attribute_decimal DECIMAL(7,3), as thousandths; null when not
     */
    public static function decimal_value(string $value): ?int
    {
        if (preg_match('/^([0-9]*\.)?[0-9]+$/', $value) !== 1) {
            return null;
        }
        [$whole, $fraction] = str_contains($value, '.') ? explode('.', $value, 2) : [$value, ''];
        if (strlen(rtrim($fraction, '0')) > 3 || strlen(ltrim($whole, '0')) > 4) {
            return null;
        }

        return \Radiance\Money::parse($value, 3);
    }

    /** valid_date(): a date in the shop's date format (DateTime::createFromFormat), as YYYY-MM-DD; null when not */
    public static function date_value(string $value, string $date_format): ?string
    {
        $date = DateTime::createFromFormat($date_format, $value);

        return $date === false ? null : $date->format('Y-m-d');
    }

    /** @param array{key: string, args: list<string>} $error */
    public static function message(array $error): string
    {
        $line = \Radiance\Lang::line($error['key']);
        $args = [];
        foreach ($error['args'] as $i => $arg) {
            $args[] = str_starts_with($arg, 'lang:') ? self::label(substr($arg, 5), !str_starts_with($line, '%' . ($i + 1))) : (string) substr($arg, 5);
        }

        return \Radiance\Lang::line($error['key'], ...$args);
    }

    /** A label for a sentence: inside one it starts small, unless it is in title case or in capitals */
    private static function label(string $key, bool $inside): string
    {
        $label = \Radiance\Lang::line($key);
        if ($inside && preg_match('/^\p{Lu}\p{Ll}/u', $label) && !preg_match('/^\S+\s+\p{Lu}/u', $label)) {
            $label = mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1);
        }

        return $label;
    }

    /** @return array{key: string, args: list<string>} */
    private static function error(string $key, string ...$args): array
    {
        return ['key' => $key, 'args' => $args];
    }
}
