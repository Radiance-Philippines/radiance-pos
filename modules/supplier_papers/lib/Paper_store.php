<?php
use Radiance\Papers;

/**
 * The suppliers' papers in the shop's file (#140, migrations/0022: rpos_supplier_papers, rpos_supplier_paper_lines)
 * and the receivings they are matched to (core/Papers::match). Reads and writes only; who may is the module's.
 */
final class Paper_store
{
    /** the kinds a paper kept can be (a DR filed before #205 stays readable and matched) */
    public const KINDS = ['dr', 'statement'];
    /**
     * the kinds a NEW paper can be (#205; owner, 2026-11-01: the DR belongs to its receiving, not to the supplier): the
     * supplier's monthly statement. A DR is attached to its receiving (receiving_drafts/attach).
     */
    public const NEW_KINDS = ['statement'];

    public function __construct(private Db $db)
    {
    }

    /**
     * A paper and its statement lines, kept together
     * @param array{kind: string, supplier_id: int, reference: string, paper_date: string, period_to: string, total: int, note: string,
     *              file: array{path: string, name: string, mime: string, size: int}, added_by: int, added_at: string} $paper
     * @param list<array{reference: string, date: string, amount: int}> $lines
     */
    public function add(array $paper, array $lines): int
    {
        return (int) $this->db->transaction(static function (Db $db) use ($paper, $lines): int {
            $id = $db->insert('rpos_supplier_papers', [
                'kind' => $paper['kind'], 'supplier_id' => $paper['supplier_id'], 'reference' => $paper['reference'], 'ref_key' => Papers::ref_key($paper['reference']),
                'paper_date' => $paper['paper_date'], 'period_to' => $paper['period_to'], 'total' => $paper['total'],
                'file' => $paper['file']['path'], 'file_name' => $paper['file']['name'], 'file_type' => $paper['file']['mime'], 'file_size' => $paper['file']['size'],
                'note' => $paper['note'], 'added_by' => $paper['added_by'], 'added_at' => $paper['added_at'],
            ]);
            foreach ($lines as $line) {
                $db->insert('rpos_supplier_paper_lines', ['paper_id' => $id, 'reference' => $line['reference'], 'ref_key' => Papers::ref_key($line['reference']), 'line_date' => $line['date'], 'amount' => $line['amount']]);
            }

            return $id;
        });
    }

    /** a paper that is not removed, with its supplier's name and who added it; null when there is none */
    public function paper(int $id): ?array
    {
        $rows = $this->db->select(self::SELECT . ' WHERE p.paper_id = :id AND p.deleted = 0', ['id' => $id]);

        return $rows[0] ?? null;
    }

    /** @return list<array> a statement's lines, in date order */
    public function lines(int $paper_id): array
    {
        return $this->db->select('SELECT line_id, reference, ref_key, line_date, amount FROM {rpos_supplier_paper_lines} WHERE paper_id = :id ORDER BY line_date, line_id', ['id' => $paper_id]);
    }

    /** marked removed (the row is kept; its file stays for the record) */
    public function remove(int $id): void
    {
        $this->db->update('rpos_supplier_papers', ['deleted' => 1], 'paper_id = :id', ['id' => $id]);
    }

    /** @return list<array{person_id: int, name: string}> the suppliers to pick from, by name */
    public function suppliers(): array
    {
        return $this->db->select(
            "SELECT s.person_id, COALESCE(NULLIF(TRIM(s.company_name), ''), TRIM(p.first_name || ' ' || p.last_name)) AS name FROM {suppliers} s"
            . ' JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 ORDER BY name COLLATE NOCASE'
        );
    }

    /**
     * Every paper of the days from..to ('Y-m-d', to included; a statement whose period overlaps them), the receivings
     * near them, and the match (core/Papers::match): what the page, the Investigation check and the story read.
     * @return array{papers: list<array>, lines: array<int, list<array>>, items: array<string, array{how: string, receivings: list<int>}>,
     *               receivings: array<int, array>, unmatched: list<int>, months: array<string, true>}
     */
    public function matching(string $from, string $to): array
    {
        $papers = $this->db->select(
            self::SELECT . " WHERE p.deleted = 0 AND ((p.kind = 'dr' AND p.paper_date >= :from AND p.paper_date <= :to)"
            . " OR (p.kind = 'statement' AND p.paper_date <= :to AND (CASE WHEN p.period_to = '' THEN p.paper_date ELSE p.period_to END) >= :from))"
            . ' ORDER BY p.paper_date DESC, p.paper_id DESC',
            ['from' => $from, 'to' => $to]
        );
        $lines = [];
        $items = [];
        foreach ($papers as $p) {
            $id = (int) $p['paper_id'];
            if ($p['kind'] === 'dr') {
                $items[] = ['key' => 'paper:' . $id, 'supplier_id' => (int) $p['supplier_id'], 'ref_key' => (string) $p['ref_key'], 'date' => (string) $p['paper_date'], 'amount' => (int) $p['total']];
                continue;
            }
            $lines[$id] = $this->lines($id);
            foreach ($lines[$id] as $l) {
                $items[] = ['key' => 'line:' . (int) $l['line_id'], 'supplier_id' => (int) $p['supplier_id'], 'ref_key' => (string) $l['ref_key'], 'date' => (string) $l['line_date'], 'amount' => (int) $l['amount']];
            }
        }
        // the receivings a paper could be: from DAYS_BEFORE before the first day to DAYS_AFTER after the last; the
        // statements' periods too
        $first = $from;
        $last = $to;
        foreach ($papers as $p) {
            $first = min($first, (string) $p['paper_date']);
            $last = max($last, $p['period_to'] !== '' ? (string) $p['period_to'] : (string) $p['paper_date']);
        }
        $receivings = [];
        // the whole history is asked as 1970-01-01..9999-12-30: kept to the days a receiving can have
        $first = max($first, '2000-01-01');
        $last = min($last, date('Y-m-d'));
        foreach ($this->receivings(date('Y-m-d', strtotime($first . ' -' . Papers::DAYS_BEFORE . ' days')), date('Y-m-d', strtotime($last . ' +' . (Papers::DAYS_AFTER + 1) . ' days'))) as $r) {
            $receivings[(int) $r['receiving_id']] = $r;
        }
        $match = Papers::match($items, array_values($receivings));
        $months = Papers::months($papers);
        // a receiving carrying its own DR (#205, rpos_receiving_dr_links) has its paper behind it
        $with_dr = $this->with_dr(array_keys($receivings));
        // a receiving with no paper counts only in a month the papers cover and inside the days asked for
        $unmatched = array_values(array_filter($match['unmatched'], static fn (int $id): bool => isset($months[substr($receivings[$id]['date'], 0, 7)])
            && $receivings[$id]['date'] >= $from && $receivings[$id]['date'] <= $to && !isset($with_dr[$id])));

        return ['papers' => $papers, 'lines' => $lines, 'items' => $match['items'], 'receivings' => $receivings, 'unmatched' => $unmatched, 'months' => $months];
    }

    /**
     * The receivings (of those given) that carry a DR of their own (#205, migrations/0035); none on a shop without the
     * links yet
     * @param list<int> $ids
     * @return array<int, true>
     */
    private function with_dr(array $ids): array
    {
        if ($ids === [] || (int) $this->db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => trim(Db::table('rpos_receiving_dr_links'), '`')]) !== 1) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            foreach ($this->db->select('SELECT DISTINCT receiving_id FROM {rpos_receiving_dr_links} WHERE receiving_id IN (' . implode(',', $chunk) . ')') as $r) {
                $out[(int) $r['receiving_id']] = true;
            }
        }

        return $out;
    }

    /**
     * The receivings of the days from..to (to not included) that brought stock in, with their totals in centavos at the
     * cost they were received at (Receiving::item_total: packs x pack size x cost, less the discount), as core/Papers
     * reads them. A return to the supplier (a total of zero or less) has no paper to match.
     * @return list<array>
     */
    public function receivings(string $from, string $to): array
    {
        $rows = $this->db->select(
            'SELECT rc.receiving_id, COALESCE(rc.supplier_id, 0) AS supplier_id, COALESCE(rc.reference, \'\') AS reference, rc.receiving_time, date(rc.receiving_time) AS date, rc.employee_id,'
            . " TRIM(COALESCE(ep.first_name, '') || ' ' || COALESCE(ep.last_name, '')) AS who,"
            . " COALESCE(NULLIF(TRIM(s.company_name), ''), TRIM(COALESCE(sp.first_name, '') || ' ' || COALESCE(sp.last_name, ''))) AS supplier_name,"
            . ' (SELECT COUNT(*) FROM {receivings_items} ri WHERE ri.receiving_id = rc.receiving_id) AS lines,'
            . ' (SELECT ROUND(COALESCE(SUM(ri.quantity_purchased * ri.receiving_quantity * ri.item_cost_price / 1000000.0'
            . ' * (CASE WHEN ri.discount_type = 0 THEN 1 - ri.discount / 10000.0 ELSE 1 END) - (CASE WHEN ri.discount_type = 1 THEN ri.discount ELSE 0 END)), 0))'
            . ' FROM {receivings_items} ri WHERE ri.receiving_id = rc.receiving_id) AS total'
            . ' FROM {receivings} rc LEFT JOIN {people} ep ON ep.person_id = rc.employee_id LEFT JOIN {suppliers} s ON s.person_id = rc.supplier_id LEFT JOIN {people} sp ON sp.person_id = rc.supplier_id'
            . ' WHERE rc.receiving_time >= :from AND rc.receiving_time < :to ORDER BY rc.receiving_time, rc.receiving_id',
            ['from' => $from . ' 00:00:00', 'to' => $to . ' 00:00:00']
        );
        $out = [];
        foreach ($rows as $r) {
            if ((int) $r['total'] <= 0) {
                continue;
            }
            $r['receiving_id'] = (int) $r['receiving_id'];
            $r['supplier_id'] = (int) $r['supplier_id'];
            $r['employee_id'] = (int) $r['employee_id'];
            $r['total'] = (int) $r['total'];
            $r['ref_key'] = Papers::ref_key((string) $r['reference']);
            $out[] = $r;
        }

        return $out;
    }

    private const SELECT = "SELECT p.*, COALESCE(NULLIF(TRIM(s.company_name), ''), TRIM(COALESCE(sp.first_name, '') || ' ' || COALESCE(sp.last_name, ''))) AS supplier_name,"
        . " TRIM(COALESCE(ap.first_name, '') || ' ' || COALESCE(ap.last_name, '')) AS added_by_name"
        . ' FROM {rpos_supplier_papers} p LEFT JOIN {suppliers} s ON s.person_id = p.supplier_id LEFT JOIN {people} sp ON sp.person_id = p.supplier_id'
        . ' LEFT JOIN {people} ap ON ap.person_id = p.added_by';
}
