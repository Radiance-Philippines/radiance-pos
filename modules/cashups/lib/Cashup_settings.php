<?php
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';

/**
 * The opening cash before selling (owner, 2026-10-25: "we should make the opening cash before operating.", "add in
 * wizard setup. but we need a way to reconcile"; #94): two app_config keys, shown in Settings > General > Cash count
 * and in the new-shop setup wizard, both through views/settings_section.php (render()) and saved through parse().
 *
 *   rpos_cash_open_required  '1': the register asks each cashier (not "super") for the opening cash (Cash count >
 *                            Open Cash, "Panimulang cash") before their first sale; '0' or missing: off, the register
 *                            works as it always has. Off unless a shop turns it on (no migration sets it).
 *   rpos_cash_open_default   the opening cash the register's card starts with, in centavos ('150000' = 1,500.00);
 *                            '' none: the cashier types it every time
 *
 * parse() follows Settings' rule: a key that was not posted is not written (the stored value stays). Plain PHP,
 * unit-tested (tests/CashupsTest.php).
 */
final class Cashup_settings
{
    public const REQUIRED = 'rpos_cash_open_required';
    public const DEFAULT = 'rpos_cash_open_default';

    /** Whether the register asks for the opening cash first */
    public static function required(): bool
    {
        return \Radiance\AppConfig::get(self::REQUIRED) === '1';
    }

    /** The default opening cash in centavos, or null when the shop has none */
    public static function default_amount(): ?int
    {
        return self::centavos(\Radiance\AppConfig::get(self::DEFAULT));
    }

    /** A stored default ('150000') as centavos; anything else (blank, not digits) is none */
    public static function centavos(string $stored): ?int
    {
        $stored = trim($stored);

        return $stored !== '' && ctype_digit($stored) ? (int) $stored : null;
    }

    /**
     * What a form posted for the two keys, checked: only the keys that were posted
     * @param array<string, mixed> $post
     * @return array{values: array<string, string>, errors: array<string, string>} the app_config values to write; the
     *         field => message of what to fix (nothing is written while there is one)
     */
    public static function parse(array $post, ?string $locale = null, ?bool $grouping = null): array
    {
        foreach (['rpos_office', 'rpos_cashups', 'cashups'] as $file) {
            \Radiance\Lang::load($file);
        }
        $values = [];
        $errors = [];
        if (array_key_exists(self::REQUIRED, $post)) {
            // Form::checkbox(): a hidden '' first, the box's own value when ticked
            $ticked = $post[self::REQUIRED];
            $values[self::REQUIRED] = is_string($ticked) && $ticked !== '' && $ticked !== '0' ? '1' : '0';
        }
        if (array_key_exists(self::DEFAULT, $post)) {
            $text = is_string($post[self::DEFAULT]) ? trim($post[self::DEFAULT]) : '';
            if ($text === '') {
                $values[self::DEFAULT] = '';
            } else {
                $amount = Office_rules::amount($text, false, $locale, $grouping);
                if (!is_int($amount)) {
                    $errors[self::DEFAULT] = Office_rules::message(Office_rules::amount_error($amount, 'rpos_cashups_setting_default', 'cashups_amount_required', 'rpos_cashups_setting_default_number') ?? ['rpos_cashups_setting_default_number', []]);
                } elseif ($amount < 0) {
                    $errors[self::DEFAULT] = \Radiance\Lang::line('rpos_cashups_open_negative');
                } else {
                    $values[self::DEFAULT] = (string) $amount;
                }
            }
        }

        return ['values' => $errors === [] ? $values : [], 'errors' => $errors];
    }

    /** The two stored values as render() takes them */
    public static function current(): array
    {
        return ['required' => \Radiance\AppConfig::get(self::REQUIRED), 'default' => \Radiance\AppConfig::get(self::DEFAULT)];
    }

    /**
     * The "Cash count" block (views/settings_section.php) for a settings form: the tick box and the default amount,
     * each with its help line. $values: the stored app_config values (or, after a refused save, what was posted, with
     * 'default_text' the amount as typed)
     * @param array{required?: string, default?: string, default_text?: string} $values
     * @param array<string, string> $errors field => message
     */
    public static function render(array $values, array $errors = []): string
    {
        foreach (['rpos_cashups', 'cashups'] as $file) {
            \Radiance\Lang::load($file);
        }
        $default = self::centavos((string) ($values['default'] ?? ''));
        $data = [
            'required' => ($values['required'] ?? '') === '1',
            'default_text' => (string) ($values['default_text'] ?? ($default !== null ? self::amount_text($default) : '')),
            'errors' => $errors,
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
        ];
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/views/settings_section.php';

        return (string) ob_get_clean();
    }

    /** The amount as a form field shows it in the shop's number format ("1,500.00") */
    public static function amount_text(int $centavos): string
    {
        return self::display()->currency_no_money(\Radiance\Pos\Num::scaled($centavos, 2));
    }

    /** The amount with the shop's currency ("₱1,500.00") */
    public static function currency(int $centavos): string
    {
        return self::display()->currency(\Radiance\Pos\Num::scaled($centavos, 2));
    }

    /** The money settings the display reads (Office_screen::display) */
    private static function display(): \Radiance\Pos\Display
    {
        $config = [];
        foreach (['currency_decimals', 'tax_decimals', 'cash_decimals', 'quantity_decimals', 'currency_symbol', 'thousands_separator', 'tax_included'] as $key) {
            $config[$key] = \Radiance\AppConfig::get($key, $key === 'currency_symbol' ? '₱' : ($key === 'thousands_separator' ? '1' : ''));
        }

        return new \Radiance\Pos\Display(new \Radiance\Pos\Shop($config));
    }
}
