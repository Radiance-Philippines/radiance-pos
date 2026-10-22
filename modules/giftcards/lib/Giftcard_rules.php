<?php
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';

/**
 * The gift card form (RadOSPOS views/giftcards/form.php + Giftcards::save), checked on the server. Plain PHP, unit-tested.
 * - Customer: optional; the customer picked from the suggestions (Customers::suggest). The box emptied unlinks the
 *   card (RadOSPOS left the hidden person_id in place, so an emptied box still saved the old customer: fixed).
 * - Gift Card Number, by Settings > Pangkalahatan > giftcard_number:
 *     series: required and a number (jQuery validate's rules there, now checked on the server too);
 *     random: blank on a NEW card makes one (Giftcard::generate_unique_giftcard_name: 6 hex digits, "-", the value
 *     with "." written "DE", in capitals); blank on a saved card is refused (RadOSPOS saved the card without a
 *     number, so it could no longer be used).
 *   A number another card already has (deleted cards too: the unique key covers them) is refused with a message
 *   (RadOSPOS failed on the key: "Gift Card add or update failed.").
 * - Value: required, an amount in the shop's number format (Gift Card Value must be a number.).
 */
final class Giftcard_rules
{
    public const SERIES = 'series';
    public const RANDOM = 'random';

    /**
     * @param array<string, mixed> $post $_POST
     * @param array{existing: ?array, numbering: string, customer: callable(int): ?array, number_taken: callable(string): bool} $ctx
     * @return array{card: array{giftcard_number: ?string, value: int, person_id: ?int}, generate: bool, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse(array $post, array $ctx): array
    {
        $errors = [];
        $existing = $ctx['existing'];
        $series = $ctx['numbering'] !== self::RANDOM;

        // the customer: the id the suggestions put in the hidden field, only while the box shows a name
        $person_id = null;
        $posted_id = Office_rules::text($post, 'person_id');
        if (trim(Office_rules::text($post, 'person_name')) !== '' && $posted_id !== '') {
            $kept = $existing !== null && $existing['person_id'] !== null && (string) (int) $existing['person_id'] === $posted_id;
            if (ctype_digit($posted_id) && ($kept || ($ctx['customer'])((int) $posted_id) !== null)) {
                $person_id = (int) $posted_id;
            } else {
                $errors['person_name'] = ['rpos_office_choose', [\Radiance\Lang::line('giftcards_person_id')]];
            }
        }

        $number = Office_rules::text($post, 'giftcard_number');
        $generate = false;
        if ($series) {
            if (trim($number) === '') {
                $errors['giftcard_number'] = ['giftcards_number_required', []];
            } elseif (!Office_rules::jquery_number($number)) {
                $errors['giftcard_number'] = ['giftcards_number', []];
            }
        } elseif (trim($number) === '') {
            if ($existing === null) {
                $generate = true;
            } else {
                $errors['giftcard_number'] = ['giftcards_number_required', []];
            }
        }
        if (!isset($errors['giftcard_number']) && !$generate) {
            if (Office_rules::too_long($number)) {
                $errors['giftcard_number'] = Office_rules::too_long_error('giftcards_giftcard_number');
            } elseif (($ctx['number_taken'])($number)) {
                $errors['giftcard_number'] = ['rpos_office_giftcard_number_taken', [$number]];
            }
        }

        $value = Office_rules::amount(Office_rules::text($post, 'giftcard_amount'), true);
        $value_error = Office_rules::amount_error($value, 'giftcards_card_value', 'giftcards_value_required', 'giftcards_value');
        if ($value_error !== null) {
            $errors['giftcard_amount'] = $value_error;
        }

        return [
            'card' => ['giftcard_number' => $generate ? null : $number, 'value' => is_int($value) ? $value : 0, 'person_id' => $person_id],
            'generate' => $generate,
            'errors' => $errors,
        ];
    }

    /**
     * Giftcard::generate_unique_giftcard_name($value): "A1B2C3-100DE00" for 100.00; $value is the amount as the form
     * showed it. Tries again while the number is taken (RadOSPOS's retry dropped its own result and returned the
     * taken number).
     * @param callable(string): bool $taken
     * @param callable(): string $random 6 hex digits
     */
    public static function random_number(string $value, callable $taken, ?callable $random = null): string
    {
        $random ??= static fn (): string => bin2hex(random_bytes(3));
        $value = str_replace('.', 'DE', $value);
        for ($try = 0; $try < 100; $try++) {
            $number = strtoupper($random() . '-' . $value);
            if (!$taken($number)) {
                return $number;
            }
        }
        throw new RuntimeException('radiance-pos: no free gift card number');
    }
}
