<?php
/**
 * The notice board's inventory, SRP and receiving notices, read from the text OSPOS (and radiance-pos, as OSPOS words
 * it: Item_rules::inventory_notice / srp_notice, Receivings_rules::notices) stores, so the board can show them as
 * cards (owner, 2026-10-24: "can we display the inventory updates much beatifully", "add the product preview / link.
 * just like in the chat", #61). Nothing stored is changed; a message with any part that is not one of these shapes
 * is not parsed at all, and the board shows it as before.
 *
 *   <id> | <b>NAME</b> | Current quantity [3.000] | Update quantity [1] | New total quantity [4] on [Lipa]
 *   (a blank line) Comments: Manual Edit of Quantity
 *   <id> | <b>NAME</b> | Updated SRP from ₱10.00 to ₱12.00
 *   <id> | <b>NAME</b> | Received quantity [5] on [Lipa]
 *   <id> | <b>NAME</b> | Updated SRP from ₱10.00 to ₱12.00 | Received quantity [5] on [Lipa]
 *   <b>Acknowledged by:</b> <span class='badge'>Last, First</span>   (a receiving acknowledged: Notice_store::acknowledge)
 */
final class Notice_entries
{
    private const HEAD = '(\d+)\s*\|\s*<b>(.*?)<\/b>\s*\|\s*';

    /**
     * @return array{entries: list<array{kind: string, item_id: int, name: string, before?: string, change?: string, after?: string, from?: string, to?: string, received?: string, location?: ?string}>, comment: ?string, acknowledged_by: ?string}|null
     */
    public static function parse(string $message): ?array
    {
        $message = str_replace("\r\n", "\n", $message);
        $comment = null;
        $at = strpos($message, "Comments:");
        if ($at !== false) {
            $comment = trim(self::text(substr($message, $at + 9)));
            $message = substr($message, 0, $at);
            $comment = $comment === '' ? null : $comment;
        }
        $entries = [];
        $acknowledged_by = null;
        foreach (explode("\n", $message) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($acknowledged_by === null && preg_match('/^<b>\s*Acknowledged by:?\s*<\/b>\s*<span class=[\'"]badge[\'"]>(.*?)<\/span>$/su', $line, $m) === 1) {
                $acknowledged_by = self::text($m[1]);
                continue;
            }
            $entry = self::entry($line);
            if ($entry === null) {
                return null;
            }
            $entries[] = $entry;
        }
        if ($entries === []) {
            return null;
        }
        // a comment belongs to the inventory change it was typed with, never to a receiving's lines
        if ($comment !== null && ($entries[0]['kind'] !== 'stock' || count($entries) > 1)) {
            return null;
        }

        return ['entries' => $entries, 'comment' => $comment, 'acknowledged_by' => $acknowledged_by];
    }

    /** One line of a notice, or null when it is not one of the shapes above */
    public static function entry(string $line): ?array
    {
        $h = self::HEAD;
        if (preg_match('/^' . $h . 'Current quantity \[([^\]]*)\]\s*\|\s*Update quantity \[([^\]]*)\]\s*\|\s*New total quantity \[([^\]]*)\](?:\s*on \[([^\]]*)\])?$/su', $line, $m) === 1) {
            return ['kind' => 'stock', 'item_id' => (int) $m[1], 'name' => self::text($m[2]), 'before' => self::quantity($m[3]), 'change' => self::quantity($m[4]), 'after' => self::quantity($m[5]),
                'location' => isset($m[6]) && trim($m[6]) !== '' ? self::text($m[6]) : null];
        }
        if (preg_match('/^' . $h . 'Updated SRP from (.+?) to (.+?)\s*\|\s*Received quantity \[([^\]]*)\] on \[([^\]]*)\]$/su', $line, $m) === 1) {
            return ['kind' => 'received', 'item_id' => (int) $m[1], 'name' => self::text($m[2]), 'from' => self::text($m[3]), 'to' => self::text($m[4]), 'received' => self::quantity($m[5]),
                'location' => trim($m[6]) !== '' ? self::text($m[6]) : null];
        }
        if (preg_match('/^' . $h . 'Updated SRP from (.+?) to (.+?)$/su', $line, $m) === 1) {
            return ['kind' => 'srp', 'item_id' => (int) $m[1], 'name' => self::text($m[2]), 'from' => self::text($m[3]), 'to' => self::text($m[4])];
        }
        if (preg_match('/^' . $h . 'Received quantity \[([^\]]*)\] on \[([^\]]*)\]$/su', $line, $m) === 1) {
            return ['kind' => 'received', 'item_id' => (int) $m[1], 'name' => self::text($m[2]), 'received' => self::quantity($m[3]),
                'location' => trim($m[4]) !== '' ? self::text($m[4]) : null];
        }

        return null;
    }

    /**
     * A receiving notice's title: its words and receiving, read from OSPOS's link (data-receiving-id; the link itself
     * may point at an OSPOS that is gone, so the board makes its own)
     * @return array{text: string, receiving_id: int}|null
     */
    public static function receiving_title(string $title): ?array
    {
        if (preg_match('/^\s*<a\b[^>]*\bdata-receiving-id="(\d+)"[^>]*>(.*?)<\/a>\s*$/su', $title, $m) !== 1) {
            return null;
        }

        return ['text' => self::text($m[2]), 'receiving_id' => (int) $m[1]];
    }

    /**
     * The items the cards show, as they are now (the chat's card: name, number, price, stock), in one query
     * @param list<int> $ids
     * @return array<int, array{name: string, item_number: string, unit_price: int, stock: int}>
     */
    public static function items(object $db, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $params = [];
        foreach ($ids as $i => $id) {
            $params['i' . $i] = $id;
        }
        $rows = $db->select('SELECT i.item_id, i.name, i.item_number, i.unit_price, (SELECT SUM(q.quantity) FROM {item_quantities} q JOIN {stock_locations} l ON l.location_id = q.location_id'
            . ' WHERE q.item_id = i.item_id AND l.deleted = 0) AS stock FROM {items} i WHERE i.deleted = 0 AND i.item_id IN (:' . implode(', :', array_keys($params)) . ')', $params);
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['item_id']] = ['name' => (string) $r['name'], 'item_number' => (string) ($r['item_number'] ?? ''), 'unit_price' => (int) $r['unit_price'], 'stock' => (int) ($r['stock'] ?? 0)];
        }

        return $out;
    }

    /** A quantity as OSPOS wrote it ("3.000", "-2", "1.5") without its trailing zeros; anything else as it is */
    public static function quantity(string $text): string
    {
        $text = trim(self::text($text));
        if (preg_match('/^-?\d+(\.\d+)?$/', $text) !== 1) {
            return $text;
        }
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '-0' || $text === '' ? '0' : $text;
    }

    /** Words as plain text: OSPOS's markup and escapes out (the view escapes them again) */
    private static function text(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
