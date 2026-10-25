<?php
/**
 * The orders' plain rules (no database, no session; tests/OrdersStoreTest.php, OrdersSuggestTest.php): the number, what
 * each status allows, the status an order's received quantities give it, how a receiving's quantities are shared over
 * the order's lines, how what is still to come goes back into the receiving screen, the two ordering settings, and who
 * may open the orders at all.
 *
 * Statuses (owner, 2026-10-25: "open / sent / partly received / received / cancelled", #77):
 *   open      saved, not emailed yet: it can be changed in the Receivings screen, emailed, received, cancelled
 *   sent      emailed to the supplier at least once: emailed again, received, cancelled
 *   partial   some of it received: the rest received, a reminder emailed, the rest cancelled
 *   received  all of it received; cancelled: not coming (what came before stays received). Both are final.
 * Radiance Store has no supplier orders (store-loco, store-react, store / fila: none): this is radiance-pos's own,
 * DECISIONS.md 2026-10-25.
 */
final class Order_rules
{
    public const STATUSES = ['open', 'sent', 'partial', 'received', 'cancelled'];

    /** The sales history windows offered (owner's brief: 30, 60 or 90 days); Radiance Store's moving average is 30 */
    public const WINDOWS = [30, 60, 90];
    public const WINDOW_DAYS = 30;

    /**
     * The two settings (Settings > General) and their defaults: lead time as Radiance Store's ordering_lead_time_days
     * (7), days of cover as store-loco's replenishment REVIEW_DAYS (14); 0 to 365 each
     */
    public const LEAD_DAYS = 7;
    public const COVER_DAYS = 14;
    public const MAX_DAYS = 365;

    /** The session key of the message a save leaves for the order's page (the Receivings screen's Save order too) */
    public const FLASH = 'rpos_order_flash';

    /** The most packs one line may order (a typing slip, not an order: refused, so no total can overflow) */
    public const MAX_PACKS = 1000000;

    /** The most Low stock lines one "Create the orders" takes (every page's ticks, #119) */
    public const MAX_TICKED = 20000;

    /** The note to the supplier: as long as a receiving's comment may be in practice (OSPOS text column) */
    public const MAX_COMMENT = 1000;

    /** "PO 12", as a receiving is "RECV 12" and a sale "POS 12" */
    public static function number(int $order_id): string
    {
        return 'PO ' . $order_id;
    }

    /**
     * The order's lines from the Receivings screen's cart (Order mode): each line's packs and pack size (x 1000, no pack
     * = 1) and the cost of one rounded to the centavo (x 100), as the order tables keep them; the cart's order
     * @param array<int, array> $cart core/Pos Receiving's cart
     * @return list<array{item_id: int, quantity: int, receiving_quantity: int, cost_price: int}>
     */
    public static function lines_from_cart(array $cart): array
    {
        $lines = [];
        foreach ($cart as $line) {
            $lines[] = ['item_id' => (int) $line['item_id'], 'quantity' => $line['quantity']->to_scaled(3),
                'receiving_quantity' => $line['receiving_quantity']->is_zero() ? 1000 : $line['receiving_quantity']->to_scaled(3),
                'cost_price' => $line['cost']->round(2)->to_scaled(2)];
        }

        return $lines;
    }

    /** An order still coming can be received, emailed and cancelled */
    public static function is_live(string $status): bool
    {
        return in_array($status, ['open', 'sent', 'partial'], true);
    }

    /** Only an order not sent yet goes back into the Receivings screen to be changed (the supplier has not seen it) */
    public static function can_edit(string $status): bool
    {
        return $status === 'open';
    }

    /** Units ordered on a line, x 1000: packs x pack size (both x 1000), rounded half up to a thousandth */
    public static function ordered_units(int $quantity, int $pack): int
    {
        $pack = $pack > 0 ? $pack : 1000;
        $product = $quantity * $pack;

        return intdiv($product + ($product >= 0 ? 500 : -500), 1000);
    }

    /**
     * A quantity (x 1000) as the orders show it: every decimal it has and no more, with the thousands grouped ("30",
     * "1.5", "1,250"); the shop's quantity decimals would show 1.5 packs as "2" (the receiving screen's fix, too)
     */
    public static function quantity_text(int $thousandths): string
    {
        $text = number_format(abs($thousandths) / 1000, 3, '.', ',');
        $text = rtrim(rtrim($text, '0'), '.');

        return ($thousandths < 0 ? '-' : '') . $text;
    }

    /**
     * The status the order's lines give it: all of it received, some of it, or none yet (then sent when it was
     * emailed, else open). A cancelled order stays cancelled.
     * @param list<array{ordered: int, received: int}> $lines units x 1000
     */
    public static function status_after(array $lines, string $current, bool $sent): string
    {
        if ($current === 'cancelled') {
            return 'cancelled';
        }
        $all = $lines !== [];
        $any = false;
        foreach ($lines as $line) {
            if ($line['received'] > 0) {
                $any = true;
            }
            if ($line['received'] < $line['ordered']) {
                $all = false;
            }
        }
        if ($all) {
            return 'received';
        }

        return $any ? 'partial' : ($sent ? 'sent' : 'open');
    }

    /**
     * What a receiving brought in for one item, shared over the order's lines of that item in line order: each line
     * is filled up to what it still waits for, and anything more goes on the last of them (a supplier who sends more
     * than ordered: it is received, and counted)
     * @param list<array{line: int, item_id: int, ordered: int, received: int}> $lines
     * @return array<int, int> line => units x 1000
     */
    public static function allocate(array $lines, int $item_id, int $units): array
    {
        $mine = array_values(array_filter($lines, static fn (array $l): bool => $l['item_id'] === $item_id));
        if ($mine === [] || $units <= 0) {
            return [];
        }
        $out = [];
        foreach ($mine as $i => $line) {
            $last = $i === count($mine) - 1;
            $take = $last ? $units : min($units, max(0, $line['ordered'] - $line['received']));
            if ($take > 0) {
                $out[$line['line']] = $take;
                $units -= $take;
            }
            if ($units <= 0) {
                break;
            }
        }

        return $out;
    }

    /**
     * What is still to come of an item as the receiving screen's line takes it: whole packs of the order's pack when it
     * divides, else single pieces (x1)
     * @return array{0: int, 1: int} quantity (packs, x 1000), pack (x 1000)
     */
    public static function remaining_cart(int $units, int $pack): array
    {
        $pack = $pack > 0 ? $pack : 1000;
        if ($pack !== 1000 && $units % $pack === 0) {
            return [intdiv($units * 1000, $pack), $pack];
        }

        return [$units, 1000];
    }

    /** A setting in days (Settings > General), 0..365, or its default when unset or not a whole number */
    public static function days(string $stored, int $default): int
    {
        $stored = trim($stored);

        return ctype_digit($stored) && (int) $stored <= self::MAX_DAYS ? (int) $stored : $default;
    }

    /** A number of days typed on the Low stock screen, else the setting */
    public static function typed_days(mixed $typed, int $setting): int
    {
        return is_string($typed) ? self::days($typed, $setting) : $setting;
    }

    /** One of the windows offered, else 30 */
    public static function window(mixed $typed): int
    {
        $days = is_string($typed) && ctype_digit($typed) ? (int) $typed : 0;

        return in_array($days, self::WINDOWS, true) ? $days : self::WINDOW_DAYS;
    }

    /**
     * Why the orders are refused to this person, as a language key, or null: linked mode (Radiance Store then manages
     * the receivings, so their orders too: modules/guard refuses first, this is the same rule kept where it is used),
     * then the Receivings module grant (Secure_Controller('receivings'), checked on every request)
     */
    public static function refusal(object $db, int $person_id, bool $linked): ?string
    {
        if ($linked) {
            return 'rpos_radiance_linked_receivings';
        }
        if ($person_id <= 0 || !\Radiance\Grants::has_module($db, $person_id, 'receivings')) {
            return 'error_no_permission_module';
        }

        return null;
    }

    /**
     * The ticked lines of every Low stock page as the screen posts them (#119, one field "ticked": {"lines": {item id:
     * quantity typed}, "none": the supplier chosen for the items without one}), or null when it is not that (no field,
     * no script: the page's own pick[] / packs[] count). Item ids are whole numbers, quantities text (checked as typed
     * ones are), "none" a supplier id or null; at most MAX_TICKED lines. What a line may be is checked by the caller.
     * @return array{lines: array<int, string>, none: ?int}|null
     */
    public static function ticked(string $json): ?array
    {
        if ($json === '' || strlen($json) > 2000000) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['lines'] ?? null) || count($data['lines']) > self::MAX_TICKED) {
            return null;
        }
        $lines = [];
        foreach ($data['lines'] as $id => $packs) {
            if (!ctype_digit((string) $id) || (int) $id <= 0 || !(is_string($packs) || is_int($packs))) {
                return null;
            }
            $lines[(int) $id] = (string) $packs;
        }
        $none = $data['none'] ?? null;
        $none = is_string($none) && ctype_digit($none) ? (int) $none : (is_int($none) && $none > 0 ? $none : null);

        return ['lines' => $lines, 'none' => $none];
    }
}
