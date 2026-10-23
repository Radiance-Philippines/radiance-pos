<?php
/**
 * The Home page's "Today" panels (owner, 2026-10-24, of the module tiles: "the menu and home page is redundant ...
 * Remittance?? announcement? Radiance news???", then "ok i want that"):
 *
 * - low stock: stock items (not deleted) at or below their reorder level in a location that is not deleted, the
 *   rule of the Low Inventory report (reports/rpos-report inventory_low), the closest to running out first;
 * - expiring: the receivings' expiry dates (receivings_items.expiration, a Radiance column) of items still in stock at that
 *   location: what expires within the next EXPIRY_AHEAD_DAYS days and what already expired in the last
 *   EXPIRED_BACK_DAYS, one line per item, location and date, the soonest first.
 * Today's own sales come from Home_remittance (My Remittance's figures), the notices from Notice_store, the news from
 * core/News. Read only. Unit-tested: tests/HomeDashboardTest.php.
 */
final class Home_dashboard
{
    public const LIMIT = 5;
    public const EXPIRY_AHEAD_DAYS = 60;
    public const EXPIRED_BACK_DAYS = 30;

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /**
     * @return array{count: int, rows: list<array{item_id: int, name: string, quantity: int, reorder_level: int, location_name: string}>}
     *   quantities in thousandths (DECIMAL(15,3))
     */
    public function low_stock(): array
    {
        $from = ' FROM {items} i JOIN {item_quantities} q ON q.item_id = i.item_id JOIN {stock_locations} l ON l.location_id = q.location_id'
            . ' WHERE i.deleted = 0 AND i.stock_type = 0 AND q.quantity <= i.reorder_level AND l.deleted = 0';
        $rows = [];
        foreach ($this->db->select('SELECT i.item_id, i.name, q.quantity, i.reorder_level, l.location_name' . $from
            . ' ORDER BY q.quantity - i.reorder_level, i.name, i.item_id LIMIT ' . self::LIMIT) as $row) {
            $rows[] = ['item_id' => (int) $row['item_id'], 'name' => (string) $row['name'], 'quantity' => (int) $row['quantity'],
                'reorder_level' => (int) $row['reorder_level'], 'location_name' => (string) $row['location_name']];
        }

        return ['count' => (int) $this->db->value('SELECT COUNT(*)' . $from), 'rows' => $rows];
    }

    /**
     * @return array{count: int, rows: list<array{item_id: int, name: string, expiration: string, quantity: int, location_name: string, expired: bool}>}
     */
    public function expiring(string $today): array
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if ($day === false) {
            throw new InvalidArgumentException('radiance-pos: today is Y-m-d');
        }
        $params = [
            'from' => $day->modify('-' . self::EXPIRED_BACK_DAYS . ' days')->format('Y-m-d'),
            'to' => $day->modify('+' . self::EXPIRY_AHEAD_DAYS . ' days')->format('Y-m-d'),
        ];
        $from = ' FROM {receivings_items} r JOIN {items} i ON i.item_id = r.item_id'
            . ' JOIN {item_quantities} q ON q.item_id = r.item_id AND q.location_id = r.item_location'
            . ' JOIN {stock_locations} l ON l.location_id = r.item_location'
            . ' WHERE r.expiration IS NOT NULL AND r.expiration BETWEEN :from AND :to'
            . ' AND i.deleted = 0 AND l.deleted = 0 AND q.quantity > 0';
        $group = ' GROUP BY r.item_id, r.item_location, r.expiration';
        $rows = [];
        foreach ($this->db->select('SELECT r.item_id, i.name, r.expiration, q.quantity, l.location_name' . $from . $group
            . ' ORDER BY r.expiration, i.name, r.item_id LIMIT ' . self::LIMIT, $params) as $row) {
            $rows[] = ['item_id' => (int) $row['item_id'], 'name' => (string) $row['name'], 'expiration' => (string) $row['expiration'],
                'quantity' => (int) $row['quantity'], 'location_name' => (string) $row['location_name'], 'expired' => (string) $row['expiration'] < $today];
        }

        return ['count' => (int) $this->db->value('SELECT COUNT(*) FROM (SELECT 1' . $from . $group . ') x', $params), 'rows' => $rows];
    }
}
