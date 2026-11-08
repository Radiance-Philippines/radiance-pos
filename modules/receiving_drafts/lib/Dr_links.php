<?php
require_once __DIR__ . '/Draft_rules.php';

use Radiance\Grants;

/**
 * A receiving's DRs (#205, migrations/0035: rpos_receiving_dr_links; owner, 2026-11-01: "dapat ang DR ay hindi per
 * supplier or sa supplier i-attach, dapat per receiving sya"). The DR belongs to the receiving: its number, date,
 * supplier and the photo of every page show on the receiving itself. A receiving and a DR (a receiving draft) are
 * linked many to many, as one DR can stand behind several receivings (old shops keyed one item per receiving):
 * 'approved' (the receiving was made by approving the draft), 'attached' (attached afterwards to a receiving made by
 * hand, no stock moved), 'historical' (a past DR loaded by tools/attach-historical-drs.php).
 *
 * Reads, the link written once, and who may attach a DR to a receiving. A shop not migrated yet reads as having no
 * links (a receipt never fails for it).
 */
final class Dr_links
{
    public const HOW = ['approved', 'attached', 'historical'];
    /** the message the receipt shows once after a DR was attached ([type, words]; Receiving_drafts sets it) */
    public const FLASH = 'rpos_dr_links_flash';

    private ?bool $ready = null;

    /** @param object $db the shop's Db (or any object with select / row / value, as the reports' tests give) */
    public function __construct(private object $db)
    {
    }

    /** the shop has the links (migrations/0035) */
    public function ready(): bool
    {
        return $this->ready ??= (int) $this->db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => trim(Db::table('rpos_receiving_dr_links'), '`')]) === 1;
    }

    /**
     * The DRs a receiving carries, in the order they were linked: the draft's facts and its supplier's name, how and
     * when it was linked and by whom, its pages (not removed, page order), its lines (DR order, with their item's name)
     * and the other receivings it stands behind
     * @return list<array<string, mixed>>
     */
    public function for_receiving(int $receiving_id): array
    {
        if ($receiving_id <= 0 || !$this->ready()) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT d.*, k.how, k.linked_at, k.linked_by, TRIM(COALESCE(lp.first_name, '') || ' ' || COALESCE(lp.last_name, '')) AS linked_by_name,"
            . " COALESCE(NULLIF(TRIM(s.company_name), ''), TRIM(COALESCE(sp.first_name, '') || ' ' || COALESCE(sp.last_name, ''))) AS supplier_name"
            . ' FROM {rpos_receiving_dr_links} k JOIN {rpos_receiving_drafts} d ON d.draft_id = k.draft_id'
            . ' LEFT JOIN {suppliers} s ON s.person_id = d.supplier_id LEFT JOIN {people} sp ON sp.person_id = d.supplier_id LEFT JOIN {people} lp ON lp.person_id = k.linked_by'
            . ' WHERE k.receiving_id = :r ORDER BY k.link_id',
            ['r' => $receiving_id]
        );
        foreach ($rows as &$r) {
            $id = (int) $r['draft_id'];
            $r['pages'] = $this->db->select('SELECT page_id, page, file, file_name, file_type FROM {rpos_receiving_draft_pages} WHERE draft_id = :id AND deleted = 0 ORDER BY page, page_id', ['id' => $id]);
            $r['lines'] = $this->db->select(
                'SELECT l.page, l.line, l.dr_qty_text, l.dr_text, l.lot, l.expiry, l.price, l.amount, l.item_id, i.name AS item_name FROM {rpos_receiving_draft_lines} l'
                . ' LEFT JOIN {items} i ON i.item_id = l.item_id WHERE l.draft_id = :id ORDER BY l.page, l.line, l.line_id',
                ['id' => $id]
            );
            $r['others'] = array_values(array_filter($this->receivings_of($id), static fn (int $x): bool => $x !== $receiving_id));
        }
        unset($r);

        return $rows;
    }

    /**
     * Each receiving's DRs, for a list of receivings (the Detailed Receivings report's page of rows)
     * @param list<int> $receiving_ids
     * @return array<int, list<array{draft_id: int, dr_no: string}>>
     */
    public function numbers(array $receiving_ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $receiving_ids), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || !$this->ready()) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);
            foreach ($this->db->select("SELECT k.receiving_id, d.draft_id, d.dr_no FROM {rpos_receiving_dr_links} k JOIN {rpos_receiving_drafts} d ON d.draft_id = k.draft_id WHERE k.receiving_id IN ($in) ORDER BY k.receiving_id, k.link_id") as $r) {
                $out[(int) $r['receiving_id']][] = ['draft_id' => (int) $r['draft_id'], 'dr_no' => (string) $r['dr_no']];
            }
        }

        return $out;
    }

    /** @return list<int> the receivings a DR stands behind, in the order they were linked */
    public function receivings_of(int $draft_id): array
    {
        if ($draft_id <= 0 || !$this->ready()) {
            return [];
        }

        return array_map('intval', array_column($this->db->select('SELECT receiving_id FROM {rpos_receiving_dr_links} WHERE draft_id = :d ORDER BY link_id', ['d' => $draft_id]), 'receiving_id'));
    }

    /** a receiving and a DR linked (once: a link already there stays as it is); whether it was added */
    public static function add(Db $db, int $receiving_id, int $draft_id, string $how, int $person, string $now): bool
    {
        if ($receiving_id <= 0 || $draft_id <= 0 || !in_array($how, self::HOW, true) || !(new self($db))->ready()) {
            return false;
        }

        // while the shop's sync is on, the new row's id is given here, below the devices' blocks (core/Sync/Ids)
        $id = \Radiance\Sync\Ids::for_insert($db, 'rpos_receiving_dr_links');
        $added = $db->exec(
            'INSERT INTO {rpos_receiving_dr_links} (' . ($id === null ? '' : '`' . $id['column'] . '`, ') . 'receiving_id, draft_id, how, linked_by, linked_at)'
            . ' VALUES (' . ($id === null ? '' : $id['sql'] . ', ') . ':r, :d, :h, :p, :t) ON CONFLICT (receiving_id, draft_id) DO NOTHING',
            ['r' => $receiving_id, 'd' => $draft_id, 'h' => $how, 'p' => $person, 't' => $now] + ($id['params'] ?? [])
        ) > 0;
        if ($added && $id !== null) {
            \Radiance\Sync\Ids::remember($db, 'rpos_receiving_dr_links', (int) $db->pdo()->lastInsertId());
        }

        return $added;
    }

    /**
     * A receiving's facts for attaching its DR: its supplier, reference, time, branch (its first line's), and who made
     * it and when (its first stock row; else its employee and time); null when there is no such receiving
     * @return array{receiving_id: int, supplier_id: int, supplier_name: string, reference: string, receiving_time: string, location_id: int, made_by: int, made_at: string}|null
     */
    public function receiving(int $receiving_id): ?array
    {
        $r = $receiving_id > 0 ? $this->db->row(
            "SELECT rc.receiving_id, COALESCE(rc.supplier_id, 0) AS supplier_id, COALESCE(rc.reference, '') AS reference, rc.receiving_time, rc.employee_id,"
            . " COALESCE(NULLIF(TRIM(s.company_name), ''), TRIM(COALESCE(sp.first_name, '') || ' ' || COALESCE(sp.last_name, ''))) AS supplier_name"
            . ' FROM {receivings} rc LEFT JOIN {suppliers} s ON s.person_id = rc.supplier_id LEFT JOIN {people} sp ON sp.person_id = rc.supplier_id WHERE rc.receiving_id = :id',
            ['id' => $receiving_id]
        ) : null;
        if ($r === null) {
            return null;
        }
        $first = $this->db->row(
            'SELECT trans_user, trans_date FROM {inventory} WHERE trans_items IN (SELECT item_id FROM {receivings_items} WHERE receiving_id = :id) AND trans_comment = :c ORDER BY trans_date, trans_id LIMIT 1',
            ['id' => $receiving_id, 'c' => 'RECV ' . $receiving_id]
        );

        return [
            'receiving_id' => $receiving_id, 'supplier_id' => (int) $r['supplier_id'], 'supplier_name' => (string) ($r['supplier_name'] ?? ''), 'reference' => (string) $r['reference'],
            'receiving_time' => (string) $r['receiving_time'],
            'location_id' => (int) ($this->db->value('SELECT item_location FROM {receivings_items} WHERE receiving_id = :id ORDER BY line LIMIT 1', ['id' => $receiving_id]) ?? 0),
            'made_by' => (int) ($first['trans_user'] ?? $r['employee_id']), 'made_at' => (string) ($first['trans_date'] ?? $r['receiving_time']),
        ];
    }

    /**
     * Who may attach a DR to a receiving (#205): whoever may change it ("Change or delete receivings",
     * receivings_edit), the owner or an admin (Settings) and Radiance support; or the person who made it, in its first
     * 24 hours (Draft_rules::attach_own)
     */
    public function may_attach(int $person, array $receiving, DateTimeImmutable $now): bool
    {
        if ($person <= 0) {
            return false;
        }
        if (Grants::has($this->db, $person, 'receivings_edit') || Grants::has($this->db, $person, 'config') || \Radiance\Support::signed_in($this->db)) {
            return true;
        }

        return Draft_rules::attach_own((int) $receiving['made_by'], (string) $receiving['made_at'], $person, $now);
    }
}
