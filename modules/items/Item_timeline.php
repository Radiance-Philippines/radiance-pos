<?php
/**
 * The stock card's moves as a timeline (owner, 2026-10-25: "make timeline and clickable links / previews??? i i dunno
 * u decide", #72): by day, newest first. Each move has its time, who made it, in or out, and its remark. A remark that
 * is the POS's own reference to a sale ("POS 7473") or a receiving ("RECV 117") becomes a link to that receipt, with a
 * one-line preview (the sale's date, customer and total; the receiving's date and supplier), for the people who may
 * open it. Any other remark stays as it is.
 */
final class Item_timeline
{
    /**
     * @param list<array<string, mixed>> $rows the stock moves (trans_date, trans_inventory, trans_comment, trans_user, first_name, last_name), newest first
     * @return list<array{day: string, moves: list<array{at: string, change: int, who: string, who_id: int, remark: string, ref: ?array{kind: string, id: int}}>}>
     */
    public static function days(array $rows): array
    {
        $days = [];
        foreach ($rows as $r) {
            $at = (string) $r['trans_date'];
            $day = substr($at, 0, 10);
            $remark = trim((string) ($r['trans_comment'] ?? ''));
            $days[$day][] = [
                'at' => $at,
                'change' => (int) $r['trans_inventory'],
                'who' => trim((string) ($r['first_name'] ?? '') . ' ' . (string) ($r['last_name'] ?? '')),
                'who_id' => (int) ($r['trans_user'] ?? 0),
                'remark' => $remark,
                'ref' => self::ref($remark),
            ];
        }
        $out = [];
        foreach ($days as $day => $moves) {
            $out[] = ['day' => (string) $day, 'moves' => $moves];
        }

        return $out;
    }

    /** "POS 7473" -> a sale, "RECV 117" -> a receiving (the POS's own remarks), else null @return array{kind: string, id: int}|null */
    public static function ref(string $remark): ?array
    {
        if (preg_match('/^(POS|RECV)\s*(\d{1,10})$/i', trim($remark), $m) !== 1) {
            return null;
        }

        return ['kind' => strtoupper($m[1]) === 'POS' ? 'sale' : 'receiving', 'id' => (int) $m[2]];
    }

    /**
     * The previews of the sales and receivings the moves name, in a few queries (500 ids a time)
     * @param list<array{day: string, moves: list<array<string, mixed>>}> $days
     * @param array{sale: bool, receiving: bool} $can
     * @return array{sale: array<int, array{at: string, who: string, total: int}>, receiving: array<int, array{at: string, supplier: string}>}
     */
    public static function previews(object $db, array $days, array $can): array
    {
        $ids = ['sale' => [], 'receiving' => []];
        foreach ($days as $day) {
            foreach ($day['moves'] as $move) {
                if ($move['ref'] !== null && !empty($can[$move['ref']['kind']])) {
                    $ids[$move['ref']['kind']][$move['ref']['id']] = true;
                }
            }
        }
        $out = ['sale' => [], 'receiving' => []];
        foreach (array_chunk(array_keys($ids['sale']), 500) as $chunk) {
            [$in, $params] = self::in($chunk);
            foreach ($db->select('SELECT s.sale_id, s.sale_time, p.first_name, p.last_name,'
                . ' (SELECT SUM(sp.payment_amount - sp.cash_refund) FROM {sales_payments} sp WHERE sp.sale_id = s.sale_id) AS paid'
                . ' FROM {sales} s LEFT JOIN {people} p ON p.person_id = s.customer_id WHERE s.sale_id IN (' . $in . ')', $params) as $r) {
                $out['sale'][(int) $r['sale_id']] = ['at' => (string) $r['sale_time'], 'who' => trim((string) ($r['first_name'] ?? '') . ' ' . (string) ($r['last_name'] ?? '')), 'total' => (int) ($r['paid'] ?? 0)];
            }
        }
        foreach (array_chunk(array_keys($ids['receiving']), 500) as $chunk) {
            [$in, $params] = self::in($chunk);
            foreach ($db->select('SELECT r.receiving_id, r.receiving_time, s.company_name FROM {receivings} r LEFT JOIN {suppliers} s ON s.person_id = r.supplier_id'
                . ' WHERE r.receiving_id IN (' . $in . ')', $params) as $r) {
                $out['receiving'][(int) $r['receiving_id']] = ['at' => (string) $r['receiving_time'], 'supplier' => (string) ($r['company_name'] ?? '')];
            }
        }

        return $out;
    }

    /** @param list<int> $ids @return array{0: string, 1: array<string, int>} */
    private static function in(array $ids): array
    {
        $params = [];
        foreach (array_values($ids) as $i => $id) {
            $params['r' . $i] = (int) $id;
        }

        return [':' . implode(', :', array_keys($params)), $params];
    }
}
