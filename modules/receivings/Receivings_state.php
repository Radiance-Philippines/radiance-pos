<?php
use Radiance\Pos\Num;
use Radiance\Pos\Receiving;

/**
 * The receiving in progress between two requests (RadOSPOS kept recv_cart, recv_mode, recv_supplier, recv_comment,
 * recv_reference, recv_stock_source and recv_stock_destination in the session): saved as text for $_SESSION and read
 * back with only the engine's Num allowed; anything else, or a damaged value, starts an empty receiving. The prices
 * in it come from the engine (the item, or an edit the controller allowed), never from the browser.
 */
final class Receivings_state
{
    private const VERSION = 1;

    /** a cart line's keys and what each holds */
    private const LINE = [
        'line' => 'int', 'item_id' => 'int', 'item_location' => 'int', 'description' => 'string', 'serialnumber' => 'string',
        'expiration' => 'string', 'quantity' => 'num', 'discount' => '?num', 'discount_type' => 'int', 'in_stock' => 'num',
        'cost' => 'num', 'srp' => 'num', 'receiving_quantity' => 'num', 'total' => 'num',
    ];

    public static function save(Receiving $receiving): string
    {
        return serialize([
            'v' => self::VERSION, 'cart' => $receiving->cart, 'mode' => $receiving->mode, 'supplier_id' => $receiving->supplier_id,
            'comment' => $receiving->comment, 'reference' => $receiving->reference, 'location' => $receiving->location,
            'destination' => $receiving->destination,
        ]);
    }

    /** Puts a saved receiving back into the engine; false (it stays empty) when there is none or it is damaged */
    public static function load(Receiving $receiving, ?string $saved): bool
    {
        if ($saved === null || $saved === '') {
            return false;
        }
        $state = @unserialize($saved, ['allowed_classes' => [Num::class]]);
        if (!is_array($state) || ($state['v'] ?? null) !== self::VERSION || !self::valid($state)) {
            return false;
        }
        $receiving->cart = $state['cart'];
        $receiving->mode = $state['mode'];
        $receiving->supplier_id = $state['supplier_id'];
        $receiving->comment = $state['comment'];
        $receiving->reference = $state['reference'];
        $receiving->location = $state['location'];
        $receiving->destination = $state['destination'];

        return true;
    }

    /** Whether a saved receiving has lines (the orders' page asks before filling the screen over it) */
    public static function has_lines(?string $saved): bool
    {
        if ($saved === null || $saved === '') {
            return false;
        }
        $state = @unserialize($saved, ['allowed_classes' => [Num::class]]);

        return is_array($state) && ($state['v'] ?? null) === self::VERSION && is_array($state['cart'] ?? null) && $state['cart'] !== [];
    }

    private static function valid(array $state): bool
    {
        if (!is_array($state['cart'] ?? null)) {
            return false;
        }
        foreach ($state['cart'] as $key => $line) {
            if (!is_int($key) || !is_array($line) || ($line['line'] ?? null) !== $key) {
                return false;
            }
            foreach (self::LINE as $field => $type) {
                if (!array_key_exists($field, $line)) {
                    return false;
                }
                $value = $line[$field];
                $ok = match ($type) {
                    'int' => is_int($value),
                    'string' => is_string($value),
                    'num' => $value instanceof Num,
                    default => $value === null || $value instanceof Num,
                };
                if (!$ok) {
                    return false;
                }
            }
        }

        foreach (['mode', 'reference'] as $nullable) {
            if (!array_key_exists($nullable, $state) || ($state[$nullable] !== null && !is_string($state[$nullable]))) {
                return false;
            }
        }

        return is_int($state['supplier_id'] ?? null)
            && is_string($state['comment'] ?? null)
            && is_int($state['location'] ?? null)
            && is_int($state['destination'] ?? null);
    }
}
