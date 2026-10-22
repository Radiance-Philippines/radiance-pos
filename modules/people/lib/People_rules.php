<?php
require_once __DIR__ . '/People_namecase.php';

/**
 * The person fields every people form posts (RadOSPOS views/people/form_basic_info.php, saved by Customers::save,
 * Suppliers::save and Employees::save into {people}), as plain PHP so the rules are unit-tested:
 * - first and last name are required and written the OSPOS way (Persons::nameize: "juan dela cruz" -> "Juan Dela Cruz");
 * - the email is lowercased; suppliers and employees check its format (jQuery validate's "email" rule), customers do not;
 * - gender is 1 (M), 0 (F) or nothing;
 * - every other field is kept exactly as typed (escaped on output, never cleaned or cut).
 * Fixed on purpose: the required fields and the email format are checked on the server too (OSPOS only in the
 * browser), and a value longer than its column is refused with a message (MySQL would have cut it).
 */
final class People_rules
{
    /** varchar(255), the people columns */
    public const TEXT_MAX = 255;

    /** people.comments is a MySQL TEXT column: 65,535 bytes */
    public const COMMENTS_MAX_BYTES = 65535;

    /** The text fields in the form's order, with their label keys */
    public const FIELDS = [
        'first_name' => 'common_first_name',
        'last_name' => 'common_last_name',
        'email' => 'common_email',
        'phone_number' => 'common_phone_number',
        'address_1' => 'common_address_1',
        'address_2' => 'common_address_2',
        'city' => 'common_city',
        'state' => 'common_state',
        'zip' => 'common_zip',
        'country' => 'common_country',
        'comments' => 'common_comments',
    ];

    /** jQuery Validation's email rule (the one OSPOS's forms use) */
    public const EMAIL_PATTERN = "/^[a-zA-Z0-9.!#$%&'*+\\/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*$/";

    /**
     * @param array<string, mixed> $post $_POST
     * @param bool $check_email the email format rule (suppliers, employees)
     * @return array{person: array<string, string|int|null>, errors: array<string, array{0: string, 1: list<string>}>}
     *   errors: field => [language key, arguments]
     */
    public static function parse(array $post, bool $check_email): array
    {
        $person = [];
        $errors = [];
        foreach (self::FIELDS as $field => $label) {
            $person[$field] = self::text($post, $field);
        }
        $person['email'] = strtolower($person['email']);
        foreach (['first_name' => 'common_first_name_required', 'last_name' => 'common_last_name_required'] as $field => $message) {
            if (trim($person[$field]) === '') {
                $errors[$field] = [$message, []];
            }
            $person[$field] = People_namecase::name_case($person[$field]);
        }
        if ($check_email && $person['email'] !== '' && !preg_match(self::EMAIL_PATTERN, $person['email'])) {
            $errors['email'] = ['common_email_invalid_format', []];
        }
        foreach (self::FIELDS as $field => $label) {
            if (!isset($errors[$field]) && self::too_long($field, $person[$field])) {
                $errors[$field] = self::too_long_error($label, $field === 'comments' ? null : self::TEXT_MAX);
            }
        }
        $gender = $post['gender'] ?? null;
        $person['gender'] = $gender === '1' ? 1 : ($gender === '0' ? 0 : null);

        return ['person' => $person, 'errors' => $errors];
    }

    /** A posted text field ('' when it is missing or not text) */
    public static function text(array $post, string $field): string
    {
        $value = $post[$field] ?? '';

        return is_string($value) ? $value : '';
    }

    public static function too_long(string $field, string $value, int $max = self::TEXT_MAX): bool
    {
        return $field === 'comments' ? strlen($value) > self::COMMENTS_MAX_BYTES : mb_strlen($value) > $max;
    }

    /** @return array{0: string, 1: list<string>} */
    public static function too_long_error(string $label_key, ?int $max): array
    {
        return $max === null ? ['rpos_people_text_too_long', [$label_key]] : ['rpos_people_too_long', [$label_key, (string) $max]];
    }

    /** A message for the error box: [key, args] where args that are language keys are translated */
    public static function message(array $error): string
    {
        [$key, $args] = $error;

        return \Radiance\Lang::line($key, ...array_map(static fn (string $a): string => str_contains($a, '_') ? \Radiance\Lang::line($a) : $a, $args));
    }
}
