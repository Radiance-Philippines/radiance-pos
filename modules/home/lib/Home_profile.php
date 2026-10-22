<?php
/**
 * The Profile dialog's rules (RadOSPOS Home::language and Home::save at release 8281262), as plain PHP so they are
 * unit-tested (tests/HomeProfileTest.php):
 *
 * The quick language switch: only a language of get_languages() whose folder exists; the shop's own language is
 * stored as "System Language" (both columns blank), so the person keeps following the shop (owner, 2026-10-21:
 * "default language for employees is system"); English is shown as "English", Tagalog as "Taglish".
 *
 * Changing the password: only the signed-in person's own account (the handler never takes a person from the
 * request), checked in RadOSPOS's order: the current password must be the account's (bcrypt, hash_version 2, as
 * Employee::check_password); the new one 8 to 72 bytes (strlen, as RadOSPOS; bcrypt reads only 72); the repeat, when
 * it is sent, the same; the new one different from the current one. Stored with password_hash (hash_version 2).
 */
final class Home_profile
{
    /** get_languages() (locale_helper.php): the value saved is "<code>:<CodeIgniter folder>" */
    public const LANGUAGES = ['en-US:english' => 'English (United States)', 'tl-PH:talong' => 'Tagalog (Philippines)'];

    public const PASSWORD_MIN_BYTES = 8;
    public const PASSWORD_MAX_BYTES = 72;

    /**
     * The switch's choices: value => the name shown (English, Taglish), only for languages this install has
     * @param callable(string): bool $has_folder
     * @return array<string, string>
     */
    public static function languages(callable $has_folder): array
    {
        $shown = [];
        foreach (self::LANGUAGES as $value => $name) {
            $code = strtok($value, ':');
            if ($has_folder($code)) {
                $shown[$value] = $code === 'tl-PH' ? 'Taglish' : ($code === 'en-US' ? 'English' : $name);
            }
        }

        return $shown;
    }

    /**
     * The columns to save for a chosen language, or null when the choice is not one of the switch's
     * @param callable(string): bool $has_folder
     * @return array{language_code: string, language: string}|null
     */
    public static function language_columns(string $choice, string $shop_code, callable $has_folder): ?array
    {
        $parts = explode(':', $choice);
        if (!isset(self::LANGUAGES[$choice]) || count($parts) !== 2 || !$has_folder($parts[0])) {
            return null;
        }
        // the shop's own language is "System Language" (blank): the person follows the shop again
        if ($parts[0] === ($shop_code !== '' ? $shop_code : 'en-US')) {
            return ['language_code' => '', 'language' => ''];
        }

        return ['language_code' => $parts[0], 'language' => $parts[1]];
    }

    /**
     * The first problem with a password change, as [field, language key, arguments], or null when it may be saved
     * @param array<string, mixed> $post current_password, password, repeat_password
     * @param callable(string): bool $current_is_right whether the typed current password is the account's
     * @return array{0: string, 1: string, 2: list<string>}|null
     */
    public static function password_problem(array $post, callable $current_is_right): ?array
    {
        $current = self::text($post, 'current_password');
        $password = self::text($post, 'password');
        if ($current === '' || !$current_is_right($current)) {
            return ['current_password', 'employees_current_password_invalid', []];
        }
        if (strlen($password) < self::PASSWORD_MIN_BYTES) {
            return ['password', 'employees_password_minlength', []];
        }
        if (strlen($password) > self::PASSWORD_MAX_BYTES) {
            return ['password', 'rpos_people_password_too_long', [(string) self::PASSWORD_MAX_BYTES]];
        }
        if (array_key_exists('repeat_password', $post) && self::text($post, 'repeat_password') !== $password) {
            return ['repeat_password', 'employees_password_must_match', []];
        }
        if ($password === $current) {
            return ['password', 'employees_password_not_must_match', []];
        }

        return null;
    }

    /** The columns a good password change writes */
    public static function password_columns(string $password): array
    {
        return ['password' => password_hash($password, PASSWORD_DEFAULT), 'hash_version' => 2];
    }

    /** A posted text field as typed (an array or a missing field is ''), never trimmed: a password keeps its spaces */
    private static function text(array $post, string $field): string
    {
        return is_string($post[$field] ?? null) ? $post[$field] : '';
    }
}
