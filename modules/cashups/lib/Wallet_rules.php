<?php
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';
require_once __DIR__ . '/Wallet_store.php';

/**
 * Settings > E-wallets' wallet form (#212; docs/study-212 screen 5), checked: three steps, the wallet (GCash, Maya or
 * another e-wallet; its branch or the whole shop; its name and the number's last 4 digits; whether it takes the
 * branch's sales paid with its payment type, one wallet per branch and type; whether it is a partner-outlet wallet),
 * its services and fees (Cash-in and Cash-out, each a percent with a minimum or a fee per step; how a cash-out's fee is
 * usually paid; whether a cashier may change a fee; the customer's slip) and, for a new wallet, the balance it starts
 * with. Every field is posted at every step (the form keeps the steps it is not on, hidden), so a step is checked with
 * the whole wallet in hand. Plain PHP, unit-tested (tests/WalletTest.php).
 */
final class Wallet_rules
{
    public const STEPS = ['wallet', 'services', 'start'];
    public const NAME_MAX = 60;

    /**
     * A wallet's form values for the screen (as stored, or a new one's defaults: GCash, the first branch, GCash's own
     * suggested fees)
     * @param array<int, string> $locations branch id => name
     * @return array<string, string>
     */
    public static function values(?array $wallet, array $locations): array
    {
        $services = $wallet['services'] ?? Wallet_store::default_services();
        $first = $locations !== [] ? (int) array_key_first($locations) : 0;
        $location = $wallet !== null ? (int) ($wallet['location_id'] ?? 0) : (count($locations) > 1 ? $first : 0);
        $values = [
            'provider' => (string) ($wallet['provider'] ?? 'gcash'),
            'payment_type' => (string) ($wallet['payment_type'] ?? 'GCash'),
            'location_id' => (string) $location,
            'name' => (string) ($wallet['name'] ?? ''),
            'number_last4' => (string) ($wallet['number_last4'] ?? ''),
            'takes_sales' => (string) (int) ($wallet['takes_sales'] ?? 1),
            'partner_outlet' => (string) (int) ($wallet['partner_outlet'] ?? 0),
            'fee_editable' => (string) (int) ($wallet['fee_editable'] ?? 1),
            'service_slip' => (string) (int) ($wallet['service_slip'] ?? 1),
            'start' => '',
        ];
        foreach (Wallet_store::SERVICES as $service) {
            $one = $services[$service];
            $values[$service . '_on'] = $one['on'] ? '1' : '0';
            $values[$service . '_mode'] = (string) $one['mode'];
            $values[$service . '_percent'] = self::percent_text((int) $one['percent']);
            $values[$service . '_minimum'] = self::pesos((int) $one['minimum']);
            $values[$service . '_step_fee'] = self::pesos((int) $one['step_fee']);
            $values[$service . '_step_per'] = self::pesos((int) $one['step_per']);
            $values[$service . '_fee_paid'] = (string) $one['fee_paid'];
        }

        return $values;
    }

    /** 100 (hundredths of a percent) as "1", 150 as "1.5" */
    public static function percent_text(int $hundredths): string
    {
        return rtrim(rtrim(number_format($hundredths / 100, 2, '.', ''), '0'), '.');
    }

    /** Centavos as whole pesos when they are ("10"), else with centavos ("10.50") */
    public static function pesos(int $centavos): string
    {
        return $centavos % 100 === 0 ? (string) intdiv($centavos, 100) : number_format($centavos / 100, 2, '.', '');
    }

    /**
     * What was posted, checked up to $step (wallet: the first step; services: the first two; start: all three)
     * @param array<string, mixed> $post
     * @param array<int, string> $locations branch id => name (not archived)
     * @param callable(int $location, string $type): bool $takes_taken another wallet already takes these sales
     * @return array{values: array<string, string>, errors: array<string, array{0: string, 1: list<string>}>, wallet: array<string, mixed>, start: ?int}
     */
    public static function parse(array $post, array $locations, ?array $existing, string $step, callable $takes_taken): array
    {
        $text = static fn (string $field): string => trim(Office_rules::text($post, $field));
        $tick = static fn (string $field): string => in_array(Office_rules::text($post, $field), ['1', 'on'], true) ? '1' : '0';
        $values = self::values($existing, $locations);
        foreach (['provider', 'payment_type', 'location_id', 'name', 'number_last4', 'start'] as $field) {
            if (array_key_exists($field, $post)) {
                $values[$field] = $text($field);
            }
        }
        foreach (['takes_sales', 'partner_outlet', 'fee_editable', 'service_slip'] as $field) {
            if (array_key_exists($field, $post)) {
                $values[$field] = $tick($field);
            }
        }
        foreach (Wallet_store::SERVICES as $service) {
            foreach (['on', 'mode', 'percent', 'minimum', 'step_fee', 'step_per', 'fee_paid'] as $part) {
                $field = $service . '_' . $part;
                if (array_key_exists($field, $post)) {
                    $values[$field] = $part === 'on' ? $tick($field) : $text($field);
                }
            }
        }
        $errors = [];
        $upto = (int) array_search($step, self::STEPS, true);

        // 1 the wallet
        $provider = in_array($values['provider'], Wallet_store::PROVIDERS, true) ? $values['provider'] : 'gcash';
        $values['provider'] = $provider;
        $type = $provider === 'other' ? mb_substr(trim($values['payment_type']), 0, 30) : Wallet_store::PAYMENT_TYPES[$provider];
        if ($provider === 'other' && ($type === '' || strcasecmp($type, \Radiance\Pos\Payment::CASH) === 0 || str_contains($type, ':'))) {
            $errors['payment_type'] = ['rpos_ewallet_set_type_required', []];
        }
        $values['payment_type'] = $type;
        $location = ctype_digit($values['location_id']) ? (int) $values['location_id'] : -1;
        if ($location !== 0 && !isset($locations[$location])) {
            $errors['location_id'] = ['rpos_ewallet_set_branch_required', []];
        }
        if ($values['name'] === '') {
            $branch = $locations[$location] ?? '';
            $values['name'] = trim($branch . ' ' . ($type !== '' ? $type : 'E-wallet'));
        }
        if (mb_strlen($values['name']) > self::NAME_MAX) {
            $errors['name'] = ['rpos_ewallet_set_name_long', [(string) self::NAME_MAX]];
        }
        if ($values['number_last4'] !== '' && preg_match('/^\d{4}$/', $values['number_last4']) !== 1) {
            $errors['number_last4'] = ['rpos_ewallet_last4_invalid', []];
        }
        if ($values['takes_sales'] === '1' && $type !== '' && $location >= 0 && $takes_taken($location, $type)) {
            $errors['takes_sales'] = ['rpos_ewallet_set_takes_taken', [$type]];
        }

        // 2 its services and fees
        $services = [];
        foreach (Wallet_store::SERVICES as $service) {
            $mode = $values[$service . '_mode'] === 'step' ? 'step' : 'percent';
            $values[$service . '_mode'] = $mode;
            $on = $values[$service . '_on'] === '1';
            $percent = self::number($values[$service . '_percent'], 2);
            $minimum = self::number($values[$service . '_minimum'], 2);
            $step_fee = self::number($values[$service . '_step_fee'], 2);
            $step_per = self::number($values[$service . '_step_per'], 2);
            if ($on && $upto >= 1) {
                if ($mode === 'percent') {
                    if ($percent === null || $percent > 10000) {
                        $errors[$service . '_percent'] = ['rpos_ewallet_set_percent_invalid', []];
                    }
                    if ($minimum === null) {
                        $errors[$service . '_minimum'] = ['rpos_ewallet_set_amount_invalid', []];
                    }
                } else {
                    if ($step_fee === null) {
                        $errors[$service . '_step_fee'] = ['rpos_ewallet_set_amount_invalid', []];
                    }
                    if ($step_per === null || $step_per < 100) {
                        $errors[$service . '_step_per'] = ['rpos_ewallet_set_step_invalid', []];
                    }
                }
            }
            $default = Wallet_store::default_services()[$service];
            $services[$service] = [
                'on' => $on, 'mode' => $mode,
                'percent' => $percent ?? $default['percent'],
                'minimum' => $minimum ?? $default['minimum'],
                'step_fee' => $step_fee ?? $default['step_fee'],
                'step_per' => $step_per !== null && $step_per >= 100 ? $step_per : $default['step_per'],
                'fee_paid' => $values[$service . '_fee_paid'] === Wallet_store::FEE_CASH ? Wallet_store::FEE_CASH : ($service === 'cash_out' ? Wallet_store::FEE_WALLET : Wallet_store::FEE_CASH),
            ];
        }
        $services = Wallet_store::services((string) json_encode($services));

        // 3 the balance it starts with (a new wallet)
        $start = null;
        if ($existing === null && $upto >= 2) {
            $amount = Office_rules::amount($values['start'], true);
            $error = Office_rules::amount_error($amount, 'rpos_ewallet_set_start', 'rpos_ewallet_set_start_required', 'cashups_amount_number');
            if ($error === null && $amount < 0) {
                $error = ['rpos_ewallet_counted_negative', []];
            }
            if ($error !== null) {
                $errors['start'] = $error;
            } else {
                $start = (int) $amount;
            }
        }

        $wallet = [
            'name' => $values['name'], 'provider' => $provider, 'payment_type' => $type, 'takes_sales' => (int) $values['takes_sales'],
            'location_id' => max(0, $location), 'number_last4' => $values['number_last4'], 'partner_outlet' => (int) $values['partner_outlet'],
            'services' => $services, 'fee_editable' => (int) $values['fee_editable'], 'service_slip' => (int) $values['service_slip'],
        ];

        return ['values' => $values, 'errors' => $errors, 'wallet' => $wallet, 'start' => $start];
    }

    /** The step an error belongs to (the form goes back to the first step with one) */
    public static function step_of(string $field): string
    {
        if ($field === 'start') {
            return 'start';
        }

        return str_starts_with($field, 'cash_in_') || str_starts_with($field, 'cash_out_') ? 'services' : 'wallet';
    }

    /**
     * A typed number with up to $decimals decimals as an integer scaled by 10^$decimals ("1.5" → 150 at 2), 0 or more;
     * null when it is not one
     */
    public static function number(string $text, int $decimals): ?int
    {
        $text = str_replace([',', ' '], '', trim($text));
        if ($text === '' || preg_match('/^\d+(?:\.(\d+))?$/', $text, $m) !== 1 || strlen($m[1] ?? '') > $decimals) {
            return null;
        }

        return \Radiance\Money::parse($text, $decimals);
    }
}
