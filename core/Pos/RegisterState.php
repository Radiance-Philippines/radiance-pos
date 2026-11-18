<?php
namespace Radiance\Pos;

/**
 * The register's sale between two requests: the cart lines, the payments with their cash rounding flags, the
 * customer, mode, document numbers and remainders, the special-discount buyer typed, a return's receipt and reason
 * typed (#350). Saved as text for $_SESSION (the session starts before the autoloader, so objects are never stored as
 * such) and read back with only the engine's own value classes allowed; anything else, or a damaged value, starts a
 * fresh sale.
 *
 * The prices in it come from the engine (the item, or an edit the controller allowed), never from the browser.
 */
final class RegisterState
{
    private const VERSION = 1;

    /** Register's scalar fields kept between requests */
    private const FIELDS = ['customer_id', 'mode', 'sale_type', 'sale_id', 'invoice_number', 'quote_number', 'work_order_number', 'comment', 'selected_payment_type', 'price_work_orders', 'suspended_id', 'location', 'employee'];

    /**
     * The special-discount buyer's fields (#85), text or null: a sale saved before they existed has none, so a cart in
     * progress across the release that brought them is kept (they start empty)
     */
    private const BUYER_FIELDS = ['buyer_code', 'buyer_id', 'buyer_name', 'buyer_tin', 'buyer_child', 'buyer_child_birth'];

    /** A return's receipt and reason as typed (#350), text; a sale saved before they existed has none ('') */
    private const RETURN_FIELDS = ['return_receipt', 'return_code', 'return_text'];

    public static function save(Register $register): string
    {
        $state = ['v' => self::VERSION, 'lines' => $register->cart->lines, 'payments' => $register->payments->list,
            'cash_rounding' => $register->payments->cash_rounding, 'cash_mode' => $register->payments->cash_mode,
            'giftcard_remainder' => $register->giftcard_remainder, 'rewards_remainder' => $register->rewards_remainder];
        foreach (array_merge(self::FIELDS, self::BUYER_FIELDS) as $field) {
            $state[$field] = $register->$field;
        }
        // added later (#86): a sale saved before it has none, so it is read on its own and never makes a sale invalid
        $state['return_of'] = $register->return_of;
        // #392, the same way: the table this sale is the order of
        $state['table_id'] = $register->table_id;
        // #350, the same way: a return's receipt and reason as typed
        foreach (self::RETURN_FIELDS as $field) {
            $state[$field] = $register->$field;
        }

        return serialize($state);
    }

    /** Puts a saved sale back into a new Register; returns false (the register stays empty) when none or damaged */
    public static function load(Register $register, ?string $saved): bool
    {
        if ($saved === null || $saved === '') {
            return false;
        }
        $state = @unserialize($saved, ['allowed_classes' => [Line::class, Payment::class, Num::class]]);
        if (!is_array($state) || ($state['v'] ?? null) !== self::VERSION || !self::valid($state)) {
            return false;
        }
        $register->cart->lines = $state['lines'];
        $register->payments->list = $state['payments'];
        $register->payments->cash_rounding = $state['cash_rounding'];
        $register->payments->cash_mode = $state['cash_mode'];
        $register->giftcard_remainder = $state['giftcard_remainder'];
        $register->rewards_remainder = $state['rewards_remainder'];
        foreach (self::FIELDS as $field) {
            $register->$field = $state[$field];
        }
        $register->return_of = is_int($state['return_of'] ?? null) ? $state['return_of'] : null;
        $register->table_id = is_int($state['table_id'] ?? null) ? $state['table_id'] : null;
        foreach (self::RETURN_FIELDS as $field) {
            $register->$field = is_string($state[$field] ?? null) ? $state[$field] : '';
        }
        foreach (self::BUYER_FIELDS as $field) {
            $register->$field = $state[$field] ?? null;
        }

        return true;
    }

    private static function valid(array $state): bool
    {
        if (!is_array($state['lines'] ?? null) || !is_array($state['payments'] ?? null)) {
            return false;
        }
        foreach ($state['lines'] as $key => $line) {
            if (!is_int($key) || !$line instanceof Line) {
                return false;
            }
        }
        foreach ($state['payments'] as $key => $payment) {
            if (!is_string($key) || !$payment instanceof Payment) {
                return false;
            }
        }
        foreach (['giftcard_remainder', 'rewards_remainder'] as $field) {
            if (!array_key_exists($field, $state) || ($state[$field] !== null && !$state[$field] instanceof Num)) {
                return false;
            }
        }
        $types = ['customer_id' => 'int', 'mode' => '?string', 'sale_type' => '?int', 'sale_id' => 'int', 'invoice_number' => '?string',
            'quote_number' => '?string', 'work_order_number' => '?string', 'comment' => 'string', 'selected_payment_type' => '?string',
            'price_work_orders' => '?string', 'suspended_id' => '?int', 'location' => 'int', 'employee' => 'int'];
        foreach ($types as $field => $type) {
            if (!array_key_exists($field, $state)) {
                return false;
            }
            $value = $state[$field];
            $ok = match (ltrim($type, '?')) {
                'int' => is_int($value),
                default => is_string($value),
            };
            if (!$ok && !($type[0] === '?' && $value === null)) {
                return false;
            }
        }
        foreach (self::BUYER_FIELDS as $field) {
            if (isset($state[$field]) && !is_string($state[$field])) {
                return false;
            }
        }
        foreach (['cash_rounding', 'cash_mode'] as $flag) {
            if (!array_key_exists($flag, $state) || ($state[$flag] !== null && !is_int($state[$flag]))) {
                return false;
            }
        }

        return true;
    }
}
