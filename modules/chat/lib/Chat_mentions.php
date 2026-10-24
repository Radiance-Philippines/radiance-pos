<?php
use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Money;

/**
 * Mentions in staff chat (owner, 2026-10-24: "allow mentions", "mention of items / sales /receivcing."; #52): a
 * message can carry up to MAX records (# then a few letters in the box): an item (by name, item number / barcode), a
 * sale (its POS number) or a receiving (its RECV number), each shown as a card under the message.
 *
 * - Searching and sending: only the kinds the writer may open (the Items, Sales, Receivings module; Receivings not
 *   while Radiance Store manages it, linked mode); the record must exist (a deleted item cannot be mentioned).
 * - The card keeps the label as it was when sent (an item's name and price then, a sale's date and total).
 * - Opening it (a new tab, so a cashier never leaves the register): only for people who may open that kind; for
 *   the others the card is text. The record's own page checks its permissions again.
 * Unit-tested: tests/ChatMentionsTest.php.
 */
final class Chat_mentions
{
    public const MAX = 5;
    public const KINDS = ['item' => 'items', 'sale' => 'sales', 'receiving' => 'receivings'];

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /**
     * The kinds a person may mention and open
     * @return array{item: bool, sale: bool, receiving: bool}
     */
    public function can(int $person_id, bool $linked = false): array
    {
        $out = [];
        foreach (self::KINDS as $kind => $module) {
            $out[$kind] = Radiance\Grants::has_module($this->db, $person_id, $module) && !($kind === 'receiving' && $linked);
        }

        return $out;
    }

    /**
     * What "#<q>" finds, items first, then sales, then receivings
     * @param array<string, bool> $can
     * @return list<array{key: string, kind: string, group: string, title: string, sub: string}>
     */
    public function search(string $q, array $can): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        $out = [];
        $number = preg_match('/^(?:pos|recv|sale|rcv)?\s*#?\s*(\d{1,10})$/i', $q, $m) ? $m[1] : null;
        if (!empty($can['item'])) {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
            foreach ($this->db->select("SELECT item_id FROM {items} WHERE deleted = 0 AND (name LIKE :q ESCAPE '!' OR item_number LIKE :q ESCAPE '!')"
                . ' ORDER BY CASE WHEN item_number = :exact THEN 0 WHEN name LIKE :start ESCAPE \'!\' THEN 1 ELSE 2 END, name, item_id LIMIT 8',
                ['q' => $like, 'exact' => $q, 'start' => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%']) as $row) {
                $out[] = $this->card('item', (int) $row['item_id']);
            }
        }
        if ($number !== null && !empty($can['sale'])) {
            foreach ($this->db->select('SELECT sale_id FROM {sales} WHERE CAST(sale_id AS TEXT) LIKE :n ORDER BY sale_id = :id DESC, sale_id DESC LIMIT 5', ['n' => $number . '%', 'id' => (int) $number]) as $row) {
                $out[] = $this->card('sale', (int) $row['sale_id']);
            }
        }
        if ($number !== null && !empty($can['receiving'])) {
            foreach ($this->db->select('SELECT receiving_id FROM {receivings} WHERE CAST(receiving_id AS TEXT) LIKE :n ORDER BY receiving_id = :id DESC, receiving_id DESC LIMIT 5', ['n' => $number . '%', 'id' => (int) $number]) as $row) {
                $out[] = $this->card('receiving', (int) $row['receiving_id']);
            }
        }

        return array_values(array_filter($out));
    }

    /**
     * The mentions a message is sent with ("item:12", "sale:1088", ...), each checked: a known kind the writer may
     * open, a record that is there; at most MAX, each once
     * @param list<string> $keys
     * @param array<string, bool> $can
     * @return list<array{kind: string, ref_id: int, label: string, sub: string}>|string the cards, or 'rpos_chat_mention_refused'
     */
    public function resolve(array $keys, array $can): array|string
    {
        $keys = array_values(array_unique(array_filter($keys, 'is_string')));
        if (count($keys) > self::MAX) {
            return 'rpos_chat_mention_refused';
        }
        $out = [];
        foreach ($keys as $key) {
            if (!preg_match('/^(item|sale|receiving):(\d{1,10})$/', $key, $m) || empty($can[$m[1]])) {
                return 'rpos_chat_mention_refused';
            }
            $card = $this->card($m[1], (int) $m[2]);
            if ($card === null) {
                return 'rpos_chat_mention_refused';
            }
            $out[] = ['kind' => $m[1], 'ref_id' => (int) $m[2], 'label' => $card['title'], 'sub' => $card['sub']];
        }

        return $out;
    }

    /**
     * One record as a card: an item's name with its price and stock, a sale's POS number with its date, customer and
     * total, a receiving's RECV number with its date and supplier; null when it is not there (an item deleted)
     * @return array{key: string, kind: string, group: string, title: string, sub: string}|null
     */
    public function card(string $kind, int $id): ?array
    {
        $date = static function (string $at): string {
            $t = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at);

            return $t ? $t->format(AppConfig::get('dateformat', 'm/d/Y')) : substr($at, 0, 10);
        };
        if ($kind === 'item') {
            $r = $this->db->row('SELECT i.name, i.item_number, i.unit_price, (SELECT SUM(q.quantity) FROM {item_quantities} q JOIN {stock_locations} l ON l.location_id = q.location_id WHERE q.item_id = i.item_id AND l.deleted = 0) AS stock'
                . ' FROM {items} i WHERE i.item_id = :id AND i.deleted = 0', ['id' => $id]);
            if ($r === null) {
                return null;
            }
            $sub = Money::format((int) $r['unit_price']) . ' · ' . Lang::line('rpos_chat_mention_stock', Money::format_quantity((int) ($r['stock'] ?? 0)));
            if ((string) ($r['item_number'] ?? '') !== '') {
                $sub = $r['item_number'] . ' · ' . $sub;
            }

            return ['key' => 'item:' . $id, 'kind' => 'item', 'group' => Lang::line('module_items'), 'title' => (string) $r['name'], 'sub' => $sub];
        }
        if ($kind === 'sale') {
            $r = $this->db->row('SELECT s.sale_time, p.first_name, p.last_name, (SELECT SUM(sp.payment_amount - sp.cash_refund) FROM {sales_payments} sp WHERE sp.sale_id = s.sale_id) AS paid'
                . ' FROM {sales} s LEFT JOIN {people} p ON p.person_id = s.customer_id WHERE s.sale_id = :id', ['id' => $id]);
            if ($r === null) {
                return null;
            }
            $who = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));

            return ['key' => 'sale:' . $id, 'kind' => 'sale', 'group' => Lang::line('module_sales'), 'title' => 'POS ' . $id,
                'sub' => $date((string) $r['sale_time']) . ($who !== '' ? ' · ' . $who : '') . ' · ' . Money::format((int) ($r['paid'] ?? 0))];
        }
        if ($kind === 'receiving') {
            $r = $this->db->row('SELECT r.receiving_time, s.company_name FROM {receivings} r LEFT JOIN {suppliers} s ON s.person_id = r.supplier_id WHERE r.receiving_id = :id', ['id' => $id]);
            if ($r === null) {
                return null;
            }

            return ['key' => 'receiving:' . $id, 'kind' => 'receiving', 'group' => Lang::line('module_receivings'), 'title' => 'RECV ' . $id,
                'sub' => $date((string) $r['receiving_time']) . ((string) ($r['company_name'] ?? '') !== '' ? ' · ' . $r['company_name'] : '')];
        }

        return null;
    }

    /** Where a card opens: the item in the Items list, the sale's or the receiving's receipt */
    public static function url(string $kind, int $id, string $label): string
    {
        return match ($kind) {
            'item' => rpos_url('items') . '?search=' . rawurlencode($label),
            'sale' => rpos_url('sales/receipt/' . $id),
            'receiving' => rpos_url('receivings/receipt/' . $id),
            default => '',
        };
    }
}
