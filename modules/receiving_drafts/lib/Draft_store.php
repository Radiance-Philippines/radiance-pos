<?php
require_once __DIR__ . '/Draft_rules.php';
require_once __DIR__ . '/Draft_match.php';
require_once __DIR__ . '/Dr_links.php';
require_once dirname(__DIR__, 2) . '/receivings/Receivings_rules.php';
require_once dirname(__DIR__, 2) . '/receivings/Receivings_store.php';
require_once dirname(__DIR__, 2) . '/notices/lib/Notice_store.php';

use Radiance\Activity;
use Radiance\Lang;
use Radiance\Papers;
use Radiance\Pos\Display;
use Radiance\Pos\Dr_parser;
use Radiance\Pos\Num;
use Radiance\Pos\Receiving;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;

/**
 * Receiving drafts in the shop's file (#195, #196; migrations/0031, 0032): a supplier's DR as it was delivered, read
 * and checked, before any stock moves. Reads and writes; who may do what is the module's (Receiving_drafts), the
 * plain rules Draft_rules'. Every write is one transaction with its activity row
 * (receiving.draft.created / edited / submitted / approved / rejected / historical).
 *
 * Approve is the only way a draft reaches the stock, and only through the tested receiving engine
 * (core/Pos/Receiving): the supplier, the DR number as the reference, a comment naming who uploaded it and who
 * approved it, each item's shop units at its cost; then the receiving module's own links, notices and activity row
 * (Receivings_store::after_save), the alias memory learned, the draft marked approved with its receiving, all in one
 * transaction, with the receiving's link to its DR (#205, Dr_links: 'approved'). A rejected draft, a draft still
 * waiting, a historical DR and a DR attached to a receiving made by hand (#205: attach, status 'attached') never move
 * stock.
 */
final class Draft_store
{
    /** the payment a supplier's DR is received with (Receivings_rules::PAYMENT_KEYS' stored label): on terms */
    public const PAYMENT = 'Due';

    /** @var array<int, array{item_id: int, name: string, cost: int, tokens: list<string>}>|null the shop's items for the suggestions */
    private ?array $items = null;

    public function __construct(private Db $db)
    {
        Lang::load('rpos_drafts');
    }

    // =================================================================================================================
    // Reads
    // =================================================================================================================

    /** a draft with its supplier's, branch's and people's names; null when there is none */
    public function draft(int $id): ?array
    {
        return $this->db->row(self::SELECT . ' WHERE d.draft_id = :id', ['id' => $id]);
    }

    /** @return list<array> the drafts of one status ('' = all), newest DR first */
    public function list(string $status, int $limit = 100, int $offset = 0): array
    {
        $where = $status !== '' ? ' WHERE d.status = :status' : '';

        return $this->db->select(
            self::SELECT . $where . ' ORDER BY CASE WHEN d.dr_date = \'\' THEN d.created_at ELSE d.dr_date END DESC, d.draft_id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $status !== '' ? ['status' => $status] : []
        );
    }

    /** @return array<string, int> how many drafts each status has */
    public function counts(): array
    {
        $out = array_fill_keys(Draft_rules::STATUSES, 0);
        foreach ($this->db->select('SELECT status, COUNT(*) AS n FROM {rpos_receiving_drafts} GROUP BY status') as $r) {
            $out[(string) $r['status']] = (int) $r['n'];
        }

        return $out;
    }

    /** @return list<array> the draft's pages that are not removed, in page order */
    public function pages(int $draft_id): array
    {
        return $this->db->select('SELECT * FROM {rpos_receiving_draft_pages} WHERE draft_id = :id AND deleted = 0 ORDER BY page, page_id', ['id' => $draft_id]);
    }

    public function page(int $page_id): ?array
    {
        return $this->db->row('SELECT * FROM {rpos_receiving_draft_pages} WHERE page_id = :id AND deleted = 0', ['id' => $page_id]);
    }

    /** @return list<array> the draft's lines in the DR's order, with their item's name and cost */
    public function lines(int $draft_id): array
    {
        return $this->db->select(
            'SELECT l.*, i.name AS item_name, COALESCE(i.cost_price, 0) AS item_cost, COALESCE(i.deleted, 0) AS item_deleted FROM {rpos_receiving_draft_lines} l'
            . ' LEFT JOIN {items} i ON i.item_id = l.item_id WHERE l.draft_id = :id ORDER BY l.page, l.line, l.line_id',
            ['id' => $draft_id]
        );
    }

    /**
     * The lines with what they say worked out (Draft_rules::line: the DR unit, the shop's units here, the cost, the
     * flags) and the draft's checks (Draft_rules::checks)
     * @return array{lines: list<array>, checks: array}
     */
    public function worked_out(array $draft): array
    {
        $lines = [];
        foreach ($this->lines((int) $draft['draft_id']) as $l) {
            $lines[] = $l + ['calc' => self::calc($l)];
        }
        $flagged = array_map(static fn (array $l): array => $l + ['flags' => $l['calc']['flags']], $lines);

        return ['lines' => $lines, 'checks' => Draft_rules::checks($draft, $this->pages((int) $draft['draft_id']), $flagged)];
    }

    /** one stored line worked out again */
    public static function calc(array $l): array
    {
        $unit_size = max(1, (int) Dr_parser::check((string) $l['dr_qty_text'], (int) $l['price'] ?: null, (int) $l['amount'] ?: null)['unit_size']);

        return Draft_rules::line(['dr_qty_text' => (string) $l['dr_qty_text'], 'price' => (int) $l['price'], 'amount' => (int) $l['amount'],
            'qty_here' => (int) $l['qty_here'], 'qty_other' => (int) $l['qty_other'], 'factor' => intdiv((int) $l['pack_factor'], $unit_size) ?: 1000,
            'item_id' => (int) $l['item_id'], 'item_cost' => (int) ($l['item_cost'] ?? 0)]);
    }

    /** submitted drafts waiting for an approver */
    public function waiting(): int
    {
        return (int) $this->db->value("SELECT COUNT(*) FROM {rpos_receiving_drafts} WHERE status = 'submitted'");
    }

    /** @return array<int, string> the suppliers to pick from, by name */
    public function suppliers(): array
    {
        $out = [];
        foreach ($this->db->select("SELECT s.person_id, COALESCE(NULLIF(TRIM(s.company_name), ''), TRIM(p.first_name || ' ' || p.last_name)) AS name FROM {suppliers} s"
            . ' JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 ORDER BY name COLLATE NOCASE') as $r) {
            $out[(int) $r['person_id']] = (string) $r['name'];
        }

        return $out;
    }

    /** @return array<int, string> the branches $person may receive at (the receivings module's rule) */
    public function locations(int $person): array
    {
        return (new Receivings_store($this->db))->locations($person);
    }

    /** the supplier's wording remembered: item_id, pack_factor (shop units per DR piece, x1000), uses; null when none */
    public function alias(int $supplier_id, string $dr_text): ?array
    {
        $key = Draft_rules::dr_key($dr_text);
        if ($supplier_id <= 0 || $key === '') {
            return null;
        }

        return $this->db->row('SELECT a.*, i.name AS item_name FROM {rpos_supplier_item_aliases} a JOIN {items} i ON i.item_id = a.item_id AND i.deleted = 0'
            . ' WHERE a.supplier_id = :s AND a.dr_key = :k', ['s' => $supplier_id, 'k' => $key]);
    }

    /**
     * The items worth suggesting for a line not matched yet (Draft_match::suggest: same brand, no conflicting
     * variant or size, the price per shop unit near the item's cost first)
     * @return list<array{item_id: int, name: string, score: float, price_off: bool, first: bool}>
     */
    public function suggestions(array $line): array
    {
        $calc = $line['calc'] ?? self::calc($line);
        $units = Draft_rules::shop_units((int) $calc['dr_qty'], (int) $calc['pack_factor']);
        $unit_cost = $units > 0 && (int) $line['amount'] > 0 ? (int) $line['amount'] * 1000 / $units : null;
        $keys = Draft_match::brand_keys((string) $line['dr_text']);
        $index = $this->item_index();
        $pool = [];
        foreach ($keys as $k) {
            foreach ($index['by_token'][$k] ?? [] as $id) {
                $pool[$id] = $index['items'][$id];
            }
        }

        return Draft_match::suggest((string) $line['dr_text'], array_values($pool), $unit_cost);
    }

    /** items by name for the line's picker (typed, 300 ms debounce): not deleted, by name, then by item number */
    public function search_items(string $term, int $limit = 15): array
    {
        $term = trim($term);
        if ($term === '') {
            return [];
        }
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';

        return $this->db->select("SELECT item_id, name, item_number, cost_price FROM {items} WHERE deleted = 0 AND (name LIKE :t ESCAPE '!' OR item_number LIKE :t ESCAPE '!')"
            . ' ORDER BY CASE WHEN name LIKE :s ESCAPE \'!\' THEN 0 ELSE 1 END, name COLLATE NOCASE LIMIT ' . max(1, $limit), ['t' => $like, 's' => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%']);
    }

    // =================================================================================================================
    // Writes
    // =================================================================================================================

    /**
     * A new draft at a branch (and its supplier, when picked); $attach_to: the receiving made by hand whose DR it is
     * (#205, Attach its DR: never submitted or approved, saved by attach()); $head: the DR's number and date to start
     * from (the receiving's reference and day)
     * @param array{dr_no?: string, dr_date?: string} $head
     */
    public function create(int $location_id, int $supplier_id, int $person, string $now, int $attach_to = 0, array $head = []): int
    {
        return (int) $this->db->transaction(function (Db $db) use ($location_id, $supplier_id, $person, $now, $attach_to, $head): int {
            $row = ['status' => 'draft', 'location_id' => $location_id, 'supplier_id' => max(0, $supplier_id),
                'created_by' => $person, 'created_at' => $now, 'updated_by' => $person, 'updated_at' => $now];
            $no = mb_substr(trim((string) ($head['dr_no'] ?? '')), 0, Draft_rules::MAX_DR_NO);
            if ($no !== '') {
                $row += ['dr_no' => $no, 'ref_key' => Papers::ref_key($no)];
            }
            if (Draft_rules::date((string) ($head['dr_date'] ?? '')) !== null) {
                $row['dr_date'] = (string) Draft_rules::date((string) $head['dr_date']);
            }
            $id = $db->insert('rpos_receiving_drafts', $row + ($attach_to > 0 ? ['attach_to' => $attach_to] : []));
            Activity::log($db, 'receiving.draft.created', 'rpos_receiving_drafts', $id, 'Draft ' . $id . ($attach_to > 0 ? ' · to attach to RECV ' . $attach_to : ''), null,
                ['location_id' => $location_id, 'supplier_id' => $supplier_id] + ($attach_to > 0 ? ['attach_to' => $attach_to] : []), $person);

            return $id;
        });
    }

    /**
     * A page added: its photo (kept by Chat_files) or none (its lines typed). The DR's pages belong to the draft and
     * so to its receiving (#205: Dr_links); they are no longer filed in Supplier papers (a draft made before keeps
     * its paper: paper_id, sync_paper).
     * @param array{path: string, name: string, mime: string, size: int}|null $file
     */
    public function add_page(int $draft_id, ?array $file, int $person, string $now): int
    {
        return (int) $this->db->transaction(function (Db $db) use ($draft_id, $file, $person, $now): int {
            $page = (int) $db->value('SELECT COALESCE(MAX(page), 0) FROM {rpos_receiving_draft_pages} WHERE draft_id = :id AND deleted = 0', ['id' => $draft_id]) + 1;
            $id = $db->insert('rpos_receiving_draft_pages', ['draft_id' => $draft_id, 'page' => $page,
                'file' => $file['path'] ?? '', 'file_name' => $file['name'] ?? '', 'file_type' => $file['mime'] ?? '', 'file_size' => (int) ($file['size'] ?? 0),
                'added_by' => $person, 'added_at' => $now]);
            $this->touch($db, $draft_id, $person, $now, 'page ' . $page . ' added');

            return $id;
        });
    }

    /** a page removed (marked; its file stays) with its lines; the later pages move up one */
    public function remove_page(int $draft_id, int $page_id, int $person, string $now): void
    {
        $this->db->transaction(function (Db $db) use ($draft_id, $page_id, $person, $now): void {
            $page = $db->row('SELECT * FROM {rpos_receiving_draft_pages} WHERE page_id = :p AND draft_id = :d AND deleted = 0', ['p' => $page_id, 'd' => $draft_id]);
            if ($page === null) {
                return;
            }
            $n = (int) $page['page'];
            $db->update('rpos_receiving_draft_pages', ['deleted' => 1], 'page_id = :p', ['p' => $page_id]);
            $db->exec('DELETE FROM {rpos_receiving_draft_lines} WHERE draft_id = :d AND page = :n', ['d' => $draft_id, 'n' => $n]);
            $db->exec('UPDATE {rpos_receiving_draft_pages} SET page = page - 1 WHERE draft_id = :d AND deleted = 0 AND page > :n', ['d' => $draft_id, 'n' => $n]);
            $db->exec('UPDATE {rpos_receiving_draft_lines} SET page = page - 1 WHERE draft_id = :d AND page > :n', ['d' => $draft_id, 'n' => $n]);
            $this->touch($db, $draft_id, $person, $now, 'page ' . $n . ' removed');
        });
    }

    /**
     * A page's text read (the browser's OCR, or typed): its lines become the page's lines (the ones it had go), its
     * Page Total and Running Total are kept, and the header's number, date and instruction fill in where the draft
     * has none yet. Each line's item comes from the supplier's wording remembered, else stays to be confirmed.
     * @param list<string> $text
     * @return array{lines: int, unread: list<string>}
     */
    public function read_page(int $draft_id, int $page_no, array $text, int $person, string $now, int $supplier_guess = 0): array
    {
        $parsed = Dr_parser::parse($text);

        return $this->db->transaction(function (Db $db) use ($draft_id, $page_no, $text, $parsed, $person, $now, $supplier_guess): array {
            $draft = $this->draft($draft_id);
            $page = $db->row('SELECT * FROM {rpos_receiving_draft_pages} WHERE draft_id = :d AND page = :n AND deleted = 0', ['d' => $draft_id, 'n' => $page_no]);
            if ($draft === null || $page === null) {
                return ['lines' => 0, 'unread' => []];
            }
            $db->update('rpos_receiving_draft_pages', ['ocr_text' => mb_substr(implode("\n", $text), 0, 20000), 'page_total' => (int) ($parsed['page_total'] ?? 0),
                'running_total' => (int) ($parsed['running_total'] ?? 0)], 'page_id = :p', ['p' => (int) $page['page_id']]);
            $db->exec('DELETE FROM {rpos_receiving_draft_lines} WHERE draft_id = :d AND page = :n', ['d' => $draft_id, 'n' => $page_no]);
            $head = [];
            $h = $parsed['header'];
            if (trim((string) $draft['dr_no']) === '' && $h['dr_no'] !== '') {
                $head['dr_no'] = mb_substr($h['dr_no'], 0, Draft_rules::MAX_DR_NO);
                $head['ref_key'] = Papers::ref_key($head['dr_no']);
            }
            if ((string) $draft['dr_date'] === '' && $h['date'] !== '') {
                $head['dr_date'] = $h['date'];
            }
            if ((string) $draft['instruction'] === '' && $h['instruction'] !== '') {
                $head['instruction'] = mb_substr($h['instruction'], 0, Draft_rules::MAX_TEXT);
            }
            if ((int) $draft['supplier_id'] === 0 && $supplier_guess > 0) {
                $head['supplier_id'] = $supplier_guess;
            }
            if ($head !== []) {
                $db->update('rpos_receiving_drafts', $head, 'draft_id = :id', ['id' => $draft_id]);
            }
            $supplier = (int) ($head['supplier_id'] ?? $draft['supplier_id']);
            foreach (array_slice($parsed['lines'], 0, Draft_rules::MAX_LINES) as $l) {
                $this->insert_line($db, $draft_id, $page_no, (int) $l['line'], [
                    'dr_text' => mb_substr($l['description'], 0, Draft_rules::MAX_TEXT), 'dr_qty_text' => mb_substr($l['qty_text'], 0, 40),
                    'price' => (int) ($l['price'] ?? 0), 'amount' => (int) ($l['amount'] ?? 0), 'lot' => mb_substr($l['lot'], 0, 40),
                    'expiry' => Draft_rules::expiry($l['expiry']), 'section' => mb_substr($l['section'], 0, 60),
                ], $supplier);
            }
            $this->touch($db, $draft_id, $person, $now, 'page ' . $page_no . ' read: ' . count($parsed['lines']) . ' lines' . ($parsed['unread'] !== [] ? ', ' . count($parsed['unread']) . ' not read' : ''));

            return ['lines' => count($parsed['lines']), 'unread' => $parsed['unread']];
        });
    }

    /** a new empty line at the end of a page, to type what the reader missed */
    public function add_line(int $draft_id, int $page_no, int $person, string $now): int
    {
        return (int) $this->db->transaction(function (Db $db) use ($draft_id, $page_no, $person, $now): int {
            $n = (int) $db->value('SELECT COALESCE(MAX(line), 0) FROM {rpos_receiving_draft_lines} WHERE draft_id = :d AND page = :p', ['d' => $draft_id, 'p' => $page_no]) + 1;
            $id = $this->insert_line($db, $draft_id, $page_no, $n, ['dr_text' => '', 'dr_qty_text' => '', 'price' => 0, 'amount' => 0, 'lot' => '', 'expiry' => '', 'section' => ''], 0);
            $this->touch($db, $draft_id, $person, $now, 'page ' . $page_no . ' line ' . $n . ' added');

            return $id;
        });
    }

    public function remove_line(int $draft_id, int $line_id, int $person, string $now): void
    {
        $this->db->transaction(function (Db $db) use ($draft_id, $line_id, $person, $now): void {
            $line = $db->row('SELECT * FROM {rpos_receiving_draft_lines} WHERE line_id = :l AND draft_id = :d', ['l' => $line_id, 'd' => $draft_id]);
            if ($line === null) {
                return;
            }
            $db->exec('DELETE FROM {rpos_receiving_draft_lines} WHERE line_id = :l', ['l' => $line_id]);
            $this->touch($db, $draft_id, $person, $now, 'page ' . (int) $line['page'] . ' line ' . (int) $line['line'] . ' removed', ['line' => $line]);
        });
    }

    /**
     * The check step saved: each line as the person corrected it, and each page's printed totals
     * @param array<int, array{dr_qty_text: string, dr_text: string, lot: string, expiry: string, price: int, amount: int,
     *                         item_id: int, factor: int, qty_here: ?int, qty_other: ?int}> $lines by line_id
     * @param array<int, array{page_total: int, running_total: int}> $pages by page number
     */
    public function save_lines(int $draft_id, array $lines, array $pages, int $person, string $now): void
    {
        $this->db->transaction(function (Db $db) use ($draft_id, $lines, $pages, $person, $now): void {
            $before = [];
            foreach ($this->lines($draft_id) as $old) {
                $before[(int) $old['line_id']] = $old;
            }
            $changed = 0;
            foreach ($lines as $line_id => $in) {
                $old = $before[(int) $line_id] ?? null;
                if ($old === null) {
                    continue;
                }
                $item_id = (int) $in['item_id'];
                $item = $item_id > 0 ? $db->row('SELECT item_id, cost_price FROM {items} WHERE item_id = :id AND deleted = 0', ['id' => $item_id]) : null;
                $item_id = $item !== null ? $item_id : 0;
                $calc = Draft_rules::line(['dr_qty_text' => $in['dr_qty_text'], 'price' => $in['price'], 'amount' => $in['amount'], 'qty_here' => $in['qty_here'],
                    'qty_other' => $in['qty_other'], 'factor' => $in['factor'], 'item_id' => $item_id, 'item_cost' => (int) ($item['cost_price'] ?? 0)]);
                $row = ['dr_qty_text' => $in['dr_qty_text'], 'dr_text' => $in['dr_text'], 'lot' => $in['lot'], 'expiry' => $in['expiry'], 'price' => $in['price'], 'amount' => $in['amount'],
                    'item_id' => $item_id, 'dr_qty' => $calc['dr_qty'], 'dr_unit' => $calc['dr_unit'], 'pack_factor' => $calc['pack_factor'],
                    'qty_here' => $calc['qty_here'], 'qty_other' => $calc['qty_other'], 'cost' => $calc['cost'], 'flag' => implode(',', $calc['flags']),
                    'matched' => $item_id === 0 ? '' : ($item_id === (int) $old['item_id'] ? (string) $old['matched'] : 'picked')];
                $diff = array_filter($row, static fn ($v, string $k): bool => (string) $v !== (string) ($old[$k] ?? ''), ARRAY_FILTER_USE_BOTH);
                if ($diff !== []) {
                    $db->update('rpos_receiving_draft_lines', $diff, 'line_id = :id', ['id' => (int) $line_id]);
                    $changed++;
                }
            }
            foreach ($pages as $n => $totals) {
                $db->exec('UPDATE {rpos_receiving_draft_pages} SET page_total = :t, running_total = :r WHERE draft_id = :d AND page = :n AND deleted = 0',
                    ['t' => max(0, (int) $totals['page_total']), 'r' => max(0, (int) $totals['running_total']), 'd' => $draft_id, 'n' => (int) $n]);
            }
            $this->touch($db, $draft_id, $person, $now, $changed . ($changed === 1 ? ' line' : ' lines') . ' changed');
        });
    }

    /**
     * The header saved: the supplier, the branch, the DR number, date and instruction. A new supplier looks its
     * wording up again for the lines not matched yet; the draft's paper says the same.
     * @param array{supplier_id: int, location_id: int, dr_no: string, dr_date: string, instruction: string} $in
     */
    public function save_header(int $draft_id, array $in, int $person, string $now): void
    {
        $this->db->transaction(function (Db $db) use ($draft_id, $in, $person, $now): void {
            $before = $this->draft($draft_id);
            if ($before === null) {
                return;
            }
            $row = ['supplier_id' => max(0, (int) $in['supplier_id']), 'location_id' => max(0, (int) $in['location_id']), 'dr_no' => trim($in['dr_no']),
                'ref_key' => Papers::ref_key(trim($in['dr_no'])), 'dr_date' => $in['dr_date'], 'instruction' => trim($in['instruction'])];
            $db->update('rpos_receiving_drafts', $row, 'draft_id = :id', ['id' => $draft_id]);
            if ($row['supplier_id'] !== (int) $before['supplier_id'] && $row['supplier_id'] > 0) {
                $this->apply_aliases($db, $draft_id, $row['supplier_id']);
            }
            $this->sync_paper($db, $draft_id);
            $this->touch($db, $draft_id, $person, $now, 'header', array_intersect_key($before, $row), $row);
        });
    }

    /** submitted for approval: only with nothing left to fix (Draft_rules::checks' problems); null, else the problems */
    public function submit(int $draft_id, int $person, string $now): ?array
    {
        return $this->db->transaction(function (Db $db) use ($draft_id, $person, $now): ?array {
            $draft = $this->draft($draft_id);
            if ($draft === null || !Draft_rules::editable($draft)) {
                return [['key' => 'rpos_drafts_refused_not_draft', 'args' => []]];
            }
            if ((int) ($draft['attach_to'] ?? 0) > 0) {
                // a DR being attached to a receiving made by hand never goes for approval: it would receive the goods twice
                return [['key' => 'rpos_drafts_refused_attach_mode', 'args' => ['RECV ' . (int) $draft['attach_to']]]];
            }
            $w = $this->worked_out($draft);
            if ($w['checks']['problems'] !== []) {
                return $w['checks']['problems'];
            }
            $this->store_calc($db, $w['lines']);
            $db->update('rpos_receiving_drafts', ['status' => 'submitted', 'submitted_by' => $person, 'submitted_at' => $now, 'total' => $w['checks']['total'], 'reason' => ''], 'draft_id = :id', ['id' => $draft_id]);
            $this->sync_paper($db, $draft_id);
            Activity::log($db, 'receiving.draft.submitted', 'rpos_receiving_drafts', $draft_id, self::label($draft) . ' · ' . count($w['lines']) . ' lines · ' . Draft_rules::money($w['checks']['total']), null, null, $person);

            return null;
        });
    }

    /**
     * A past DR kept for the Investigation's checks (owner / admin only: the module's rule): never stock, never an
     * approval. It must read as the DR does (the arithmetic, the totals, its number and date); its items may stay
     * unmatched. Null, else the problems.
     */
    public function historical(int $draft_id, int $person, string $now): ?array
    {
        return $this->db->transaction(function (Db $db) use ($draft_id, $person, $now): ?array {
            $draft = $this->draft($draft_id);
            if ($draft === null || !Draft_rules::editable($draft)) {
                return [['key' => 'rpos_drafts_refused_not_draft', 'args' => []]];
            }
            if ((int) ($draft['attach_to'] ?? 0) > 0) {
                return [['key' => 'rpos_drafts_refused_attach_mode', 'args' => ['RECV ' . (int) $draft['attach_to']]]];
            }
            $w = $this->worked_out($draft);
            $problems = array_values(array_filter($w['checks']['problems'], static fn (array $p): bool => !in_array($p['key'], ['rpos_drafts_problem_no_item', 'rpos_drafts_problem_location', 'rpos_drafts_problem_split'], true)));
            if ($problems !== []) {
                return $problems;
            }
            $this->store_calc($db, $w['lines']);
            $db->update('rpos_receiving_drafts', ['status' => 'historical', 'submitted_by' => $person, 'submitted_at' => $now, 'total' => $w['checks']['total']], 'draft_id = :id', ['id' => $draft_id]);
            $this->sync_paper($db, $draft_id);
            Activity::log($db, 'receiving.draft.historical', 'rpos_receiving_drafts', $draft_id, self::label($draft) . ' · ' . count($w['lines']) . ' lines · no stock', null, null, $person);

            return null;
        });
    }

    /**
     * A DR attached to the receiving it was made for (#205, attach_to; the module checks who may): kept as status
     * 'attached' and linked to the receiving ('attached'); NO stock moves, nothing is approved. It needs its number and
     * date; lines typed must add up (Draft_rules::attach_problems). Null, else the problems.
     */
    public function attach(int $draft_id, int $person, string $now): ?array
    {
        return $this->db->transaction(function (Db $db) use ($draft_id, $person, $now): ?array {
            $draft = $this->draft($draft_id);
            if ($draft === null || !Draft_rules::editable($draft) || (int) ($draft['attach_to'] ?? 0) <= 0) {
                return [['key' => 'rpos_drafts_refused_not_draft', 'args' => []]];
            }
            $receiving = (int) $draft['attach_to'];
            if ($db->value('SELECT 1 FROM {receivings} WHERE receiving_id = :id', ['id' => $receiving]) === null) {
                return [['key' => 'rpos_drafts_attach_gone', 'args' => ['RECV ' . $receiving]]];
            }
            $w = $this->worked_out($draft);
            $problems = Draft_rules::attach_problems($w['checks']['problems']);
            if ($problems !== []) {
                return $problems;
            }
            $this->store_calc($db, $w['lines']);
            $db->update('rpos_receiving_drafts', ['status' => 'attached', 'submitted_by' => $person, 'submitted_at' => $now, 'total' => $w['checks']['total']], 'draft_id = :id', ['id' => $draft_id]);
            Dr_links::add($db, $receiving, $draft_id, 'attached', $person, $now);
            Activity::log($db, 'receiving.draft.attached', 'rpos_receiving_drafts', $draft_id, self::label($draft) . ' · RECV ' . $receiving . ' · ' . count($this->pages($draft_id)) . ' pages · ' . count($w['lines']) . ' lines · no stock',
                null, ['receiving_id' => $receiving], $person);

            return null;
        });
    }

    /** the draft still being attached to a receiving (#205), the newest; null when there is none */
    public function attaching(int $receiving_id): ?int
    {
        $id = $this->db->value("SELECT MAX(draft_id) FROM {rpos_receiving_drafts} WHERE status = 'draft' AND attach_to = :r", ['r' => $receiving_id]);

        return $id !== null && (int) $id > 0 ? (int) $id : null;
    }

    /** back to a draft to change (submitted: taken back; rejected: opened again), by someone who may change it */
    public function reopen(int $draft_id, int $person, string $now): bool
    {
        return (bool) $this->db->transaction(function (Db $db) use ($draft_id, $person, $now): bool {
            $draft = $this->draft($draft_id);
            if ($draft === null || !in_array((string) $draft['status'], ['submitted', 'rejected'], true)) {
                return false;
            }
            $db->update('rpos_receiving_drafts', ['status' => 'draft', 'submitted_by' => 0, 'submitted_at' => ''], 'draft_id = :id', ['id' => $draft_id]);
            $this->touch($db, $draft_id, $person, $now, 'back to draft from ' . $draft['status']);

            return true;
        });
    }

    /** refused by an approver, with the reason; nothing moves. Null, else why not (a language key). */
    public function reject(int $draft_id, int $person, string $reason, string $now): ?string
    {
        return $this->db->transaction(function (Db $db) use ($draft_id, $person, $reason, $now): ?string {
            $draft = $this->draft($draft_id);
            if ($draft === null) {
                return 'rpos_drafts_not_found';
            }
            $refusal = Draft_rules::approval_refusal($draft, $person);
            if ($refusal !== null) {
                return $refusal;
            }
            $db->update('rpos_receiving_drafts', ['status' => 'rejected', 'approved_by' => $person, 'approved_at' => $now, 'reason' => trim($reason)], 'draft_id = :id', ['id' => $draft_id]);
            Activity::log($db, 'receiving.draft.rejected', 'rpos_receiving_drafts', $draft_id, self::label($draft) . ' · ' . trim($reason), null, null, $person);

            return null;
        });
    }

    /**
     * Approved: the receiving made through core/Pos/Receiving (the only way a draft reaches the stock), the receiving
     * module's own links, notices and activity row, the supplier's wording learned, the draft approved, all in one
     * transaction. The receiving's employee is the one who uploaded the DR (they received the goods); the comment
     * names them and the approver.
     * @param callable(int): string $receipt_url the receipt's address for the receiving notices
     * @return array{receiving_id: int}|array{refused: string}
     */
    public function approve(int $draft_id, int $person, string $now, callable $receipt_url): array
    {
        $store = new SqliteStore($this->db);

        return $store->transaction(function () use ($store, $draft_id, $person, $now, $receipt_url): array {
            $draft = $this->draft($draft_id);
            if ($draft === null) {
                return ['refused' => 'rpos_drafts_not_found'];
            }
            $refusal = Draft_rules::approval_refusal($draft, $person);
            if ($refusal !== null) {
                return ['refused' => $refusal];
            }
            if ((int) ($draft['attach_to'] ?? 0) > 0) {
                return ['refused' => 'rpos_drafts_refused_not_submitted'];
            }
            $w = $this->worked_out($draft);
            $problems = $w['checks']['problems'];
            if ($problems !== []) {
                return ['refused' => 'rpos_drafts_refused_problems'];
            }
            // each item's shop units and amount here (a DR can list an item twice: other lots), summed per item
            $groups = [];
            foreach ($w['lines'] as $l) {
                $c = $l['calc'];
                if ((int) $c['qty_here'] <= 0) {
                    continue;
                }
                $item = (int) $l['item_id'];
                $g = $groups[$item] ?? ['units' => 0, 'amount' => 0, 'lines' => 0, 'qty' => 0, 'pack' => 0, 'expiry' => ''];
                $g['units'] += (int) $c['units_here'];
                $g['amount'] += (int) round((int) $l['amount'] * (int) $c['qty_here'] / max(1, (int) $c['dr_qty']));
                $g['lines']++;
                $g['qty'] = (int) $c['qty_here'];
                $g['pack'] = (int) $c['pack_factor'];
                if ((string) $l['expiry'] !== '' && ($g['expiry'] === '' || (string) $l['expiry'] < $g['expiry'])) {
                    $g['expiry'] = (string) $l['expiry'];
                }
                $groups[$item] = $g;
            }
            $receiving_id = 0;
            $uploader = (int) $draft['created_by'];
            if ($groups !== []) {
                $engine = new Receiving($store, $uploader, new DateTimeImmutable($now));
                $engine->index();
                $engine->mode = 'receive';
                $engine->location = (int) $draft['location_id'];
                $engine->select_supplier((string) (int) $draft['supplier_id']);
                $engine->reference = (string) $draft['dr_no'];
                $engine->comment = self::comment($draft, $this->person_name($person));
                $dateformat = (string) ($store->config()['dateformat'] ?? 'm/d/Y');
                foreach ($groups as $item_id => $g) {
                    // one line of whole DR units: its boxes and their size, as the DR has them; else the shop's units
                    $whole = $g['lines'] === 1 && $g['qty'] % 1000 === 0;
                    $quantity = $whole ? Num::scaled($g['qty'], 3) : Num::scaled($g['units'], 3);
                    $pack = $whole ? Num::scaled($g['pack'], 3) : Num::int(1);
                    $cost = $g['units'] > 0 ? Num::scaled((int) round($g['amount'] * 1000 / $g['units']), 2) : Num::zero();
                    if (!$engine->add_item_id($item_id, $quantity, $pack, $cost)) {
                        throw new RuntimeException('radiance-pos receiving draft ' . $draft_id . ': item ' . $item_id . ' cannot be received');
                    }
                    if ($g['expiry'] !== '' && ($date = DateTimeImmutable::createFromFormat('!Y-m-d', $g['expiry'])) !== false) {
                        foreach ($engine->cart as $k => $line) {
                            if ((int) $line['item_id'] === $item_id) {
                                $engine->cart[$k]['expiration'] = $date->format($dateformat);
                            }
                        }
                    }
                }
                $page = $engine->complete(self::PAYMENT, null);
                $receiving_id = (int) substr((string) ($page['receiving_id'] ?? 'RECV -1'), 5);
                if ($receiving_id <= 0) {
                    throw new RuntimeException('radiance-pos receiving draft ' . $draft_id . ': the receiving was not saved');
                }
                $display = new Display(new Shop($store->config()));
                $data = new Receivings_store($this->db);
                $notices = Receivings_rules::notices($engine->saved, $receiving_id, $receipt_url($receiving_id), static fn (Num $n): string => $display->currency($n), $data->location_names());
                $data->after_save($receiving_id, $engine->saved, $notices, $now);
                // the receiving carries its DR (#205): its pages, number, date and supplier show on it
                Dr_links::add($this->db, $receiving_id, $draft_id, 'approved', $person, $now);
            }
            $this->store_calc($this->db, $w['lines']);
            $this->learn($w['lines'], (int) $draft['supplier_id'], $person, $now);
            $this->db->update('rpos_receiving_drafts', ['status' => 'approved', 'approved_by' => $person, 'approved_at' => $now, 'receiving_id' => $receiving_id, 'total' => $w['checks']['total']], 'draft_id = :id', ['id' => $draft_id]);
            Activity::log($this->db, 'receiving.draft.approved', 'rpos_receiving_drafts', $draft_id, self::label($draft) . ($receiving_id > 0 ? ' · RECV ' . $receiving_id : ' · nothing for this branch'), null, ['receiving_id' => $receiving_id], $person);

            return ['receiving_id' => $receiving_id];
        });
    }

    /**
     * The drafts still waiting OVERDUE_HOURS after their DR's day ended tell the owner / admin (the people who approve
     * receivings or hold the shop's settings), once each, through the shop's notices (a WARNING, kept). Asked lazily
     * whenever the drafts or the receiving screen are opened (no scheduled job). How many were told.
     */
    public function notify_overdue(string $now, callable $draft_url): int
    {
        $due = [];
        // a DR being attached to a receiving made by hand (#205, attach_to) waits for no approval: it tells no one
        foreach ($this->db->select("SELECT * FROM {rpos_receiving_drafts} WHERE status IN ('draft', 'submitted') AND notified_at = '' AND attach_to = 0 ORDER BY draft_id LIMIT 50") as $d) {
            if (Draft_rules::overdue_at($d) <= $now) {
                $due[] = $this->draft((int) $d['draft_id']) ?? $d;
            }
        }
        if ($due === []) {
            return 0;
        }
        $people = array_map('intval', array_column($this->db->select(
            "SELECT DISTINCT e.person_id FROM {employees} e JOIN {grants} g ON g.person_id = e.person_id JOIN {people} p ON p.person_id = e.person_id"
            . " WHERE e.deleted = 0 AND g.permission_id IN ('receivings_approve', 'config')" . \Radiance\Support::not_sql($this->db, 'e.person_id') . ' ORDER BY e.person_id'
        ), 'person_id'));
        $done = 0;
        foreach ($due as $d) {
            $this->db->transaction(function (Db $db) use ($d, $people, $now, $draft_url, &$done): void {
                // asked again inside the lock: another request may have told them a moment ago
                if ((string) $db->value('SELECT notified_at FROM {rpos_receiving_drafts} WHERE draft_id = :id', ['id' => (int) $d['draft_id']]) !== '') {
                    return;
                }
                $db->update('rpos_receiving_drafts', ['notified_at' => $now], 'draft_id = :id', ['id' => (int) $d['draft_id']]);
                if ($people !== []) {
                    $label = self::label($d);
                    $title = '<a href="' . htmlspecialchars($draft_url((int) $d['draft_id']), ENT_QUOTES) . '">' . htmlspecialchars(Lang::line('rpos_drafts_notice_title', $label), ENT_QUOTES) . '</a>';
                    $message = htmlspecialchars(Lang::line($d['status'] === 'submitted' ? 'rpos_drafts_notice_submitted' : 'rpos_drafts_notice_draft', $label, $d['dr_date'] !== '' ? (string) $d['dr_date'] : substr((string) $d['created_at'], 0, 10)), ENT_QUOTES);
                    // with its place (#207, Notice_links): the button in its footer opens this DR
                    (new Notice_store($db))->save(null, ['category' => 'WARNING', 'title' => $title, 'message' => $message, 'stock_location' => (int) $d['location_id']]
                        + Notice_links::target('receiving_drafts/show', (int) $d['draft_id']), $people, (int) $d['created_by'], $now);
                }
                Activity::log($db, 'receiving.draft.overdue', 'rpos_receiving_drafts', (int) $d['draft_id'], self::label($d) . ' · still ' . $d['status'] . ' · ' . count($people) . ' told', null, null, (int) $d['created_by']);
                $done++;
            });
        }

        return $done;
    }

    /**
     * Alias rows added (tools/seed-dr-aliases.php): the supplier's wording -> item and factor, additive (a wording the
     * shop already has stays as it is), in batches (Db::in_batches), each batch logged. How many were added.
     * @param list<array{dr_text: string, item_id: int, pack_factor: int}> $rows
     */
    public function seed_aliases(int $supplier_id, array $rows, int $person, string $now): int
    {
        $added = 0;
        foreach (array_chunk($rows, Db::BATCH_ROWS) as $chunk) {
            $this->db->transaction(function (Db $db) use ($chunk, $supplier_id, $person, $now, &$added): void {
                $n = 0;
                // while the shop's sync is on, the new row's id is given here, below the devices' blocks (core/Sync/Ids)
                $id = \Radiance\Sync\Ids::for_insert($db, 'rpos_supplier_item_aliases');
                foreach ($chunk as $r) {
                    $key = Draft_rules::dr_key($r['dr_text']);
                    if ($key === '' || (int) $r['item_id'] <= 0) {
                        continue;
                    }
                    $added_now = $db->exec('INSERT INTO {rpos_supplier_item_aliases} (' . ($id === null ? '' : '`' . $id['column'] . '`, ') . 'supplier_id, dr_key, dr_text, item_id, pack_factor, uses, last_at, added_by)'
                        . ' SELECT ' . ($id === null ? '' : $id['sql'] . ', ') . ':s, :k, :t, :i, :f, 0, :now, :p WHERE EXISTS (SELECT 1 FROM {items} WHERE item_id = :i) ON CONFLICT (supplier_id, dr_key) DO NOTHING',
                        ['s' => $supplier_id, 'k' => $key, 't' => trim($r['dr_text']), 'i' => (int) $r['item_id'], 'f' => max(1, (int) $r['pack_factor']), 'now' => $now, 'p' => $person] + ($id['params'] ?? []));
                    if ($added_now > 0 && $id !== null) {
                        \Radiance\Sync\Ids::remember($db, 'rpos_supplier_item_aliases', (int) $db->pdo()->lastInsertId());
                    }
                    $n += $added_now;
                }
                Activity::log($db, 'receiving.aliases.seeded', 'rpos_supplier_item_aliases', (string) $supplier_id, $n . ' of ' . count($chunk) . ' DR wordings added', null, null, $person);
                $added += $n;
            });
            usleep(Db::BATCH_PAUSE_MS * 1000);
        }

        return $added;
    }

    // =================================================================================================================
    // Plumbing
    // =================================================================================================================

    /** "DR 1068780 (SAMPLE PHARMA)" / "Draft 12" */
    public static function label(array $d): string
    {
        $no = trim((string) ($d['dr_no'] ?? ''));
        $name = trim((string) ($d['supplier_name'] ?? ''));

        return ($no !== '' ? 'DR ' . $no : 'Draft ' . (int) $d['draft_id']) . ($name !== '' ? ' (' . $name . ')' : '');
    }

    /** the receiving's comment: the DR, who uploaded it and who approved it (in the shop's words) */
    public static function comment(array $draft, string $approver): string
    {
        return Lang::line('rpos_drafts_comment', trim((string) $draft['dr_no']), (string) (int) $draft['draft_id'], trim((string) ($draft['created_by_name'] ?? '')), $approver);
    }

    private function person_name(int $person): string
    {
        return trim((string) ($this->db->value("SELECT TRIM(first_name || ' ' || last_name) FROM {people} WHERE person_id = :id", ['id' => $person]) ?? ''));
    }

    /** a line inserted with what it says worked out; its item from the supplier's wording remembered */
    private function insert_line(Db $db, int $draft_id, int $page, int $n, array $l, int $supplier): int
    {
        $alias = $supplier > 0 && $l['dr_text'] !== '' ? $this->alias($supplier, $l['dr_text']) : null;
        $item_cost = $alias !== null ? (int) $db->value('SELECT cost_price FROM {items} WHERE item_id = :id', ['id' => (int) $alias['item_id']]) : 0;
        $calc = Draft_rules::line(['dr_qty_text' => $l['dr_qty_text'], 'price' => $l['price'], 'amount' => $l['amount'], 'factor' => $alias !== null ? (int) $alias['pack_factor'] : null,
            'item_id' => (int) ($alias['item_id'] ?? 0), 'item_cost' => $item_cost]);

        return $db->insert('rpos_receiving_draft_lines', [
            'draft_id' => $draft_id, 'page' => $page, 'line' => $n, 'dr_text' => $l['dr_text'], 'dr_qty_text' => $l['dr_qty_text'],
            'dr_qty' => $calc['dr_qty'], 'dr_unit' => $calc['dr_unit'], 'price' => $l['price'], 'amount' => $l['amount'], 'lot' => $l['lot'], 'expiry' => $l['expiry'],
            'item_id' => (int) ($alias['item_id'] ?? 0), 'pack_factor' => $calc['pack_factor'], 'qty_here' => $calc['qty_here'], 'qty_other' => $calc['qty_other'],
            'cost' => $calc['cost'], 'flag' => implode(',', $calc['flags']), 'section' => $l['section'], 'matched' => $alias !== null ? 'alias' : '',
        ]);
    }

    /** the lines not matched yet take their item from the supplier's wording remembered */
    private function apply_aliases(Db $db, int $draft_id, int $supplier): void
    {
        foreach ($db->select('SELECT * FROM {rpos_receiving_draft_lines} WHERE draft_id = :d AND item_id = 0', ['d' => $draft_id]) as $l) {
            $alias = $this->alias($supplier, (string) $l['dr_text']);
            if ($alias === null) {
                continue;
            }
            $calc = Draft_rules::line(['dr_qty_text' => (string) $l['dr_qty_text'], 'price' => (int) $l['price'], 'amount' => (int) $l['amount'], 'qty_here' => (int) $l['qty_here'],
                'qty_other' => (int) $l['qty_other'], 'factor' => (int) $alias['pack_factor'], 'item_id' => (int) $alias['item_id'],
                'item_cost' => (int) $db->value('SELECT cost_price FROM {items} WHERE item_id = :id', ['id' => (int) $alias['item_id']])]);
            $db->update('rpos_receiving_draft_lines', ['item_id' => (int) $alias['item_id'], 'pack_factor' => $calc['pack_factor'], 'cost' => $calc['cost'],
                'flag' => implode(',', $calc['flags']), 'matched' => 'alias'], 'line_id = :id', ['id' => (int) $l['line_id']]);
        }
    }

    /** the lines' worked-out fields written as they stand (what was submitted / approved is what is kept) */
    private function store_calc(Db $db, array $lines): void
    {
        foreach ($lines as $l) {
            $c = $l['calc'];
            $db->update('rpos_receiving_draft_lines', ['dr_qty' => $c['dr_qty'], 'dr_unit' => $c['dr_unit'], 'pack_factor' => $c['pack_factor'], 'qty_here' => $c['qty_here'],
                'qty_other' => $c['qty_other'], 'cost' => $c['cost'], 'flag' => implode(',', $c['flags'])], 'line_id = :id', ['id' => (int) $l['line_id']]);
        }
    }

    /**
     * Every confirmed line's wording remembered for its supplier: the item and the factor (shop units per DR piece);
     * the same item again counts one more use, another item takes its place
     */
    private function learn(array $lines, int $supplier, int $person, string $now): void
    {
        if ($supplier <= 0) {
            return;
        }
        foreach ($lines as $l) {
            $key = Draft_rules::dr_key((string) $l['dr_text']);
            if ((int) $l['item_id'] <= 0 || $key === '') {
                continue;
            }
            $factor = max(1, intdiv((int) $l['calc']['pack_factor'], max(1, (int) $l['calc']['unit_size'])));
            // while the shop's sync is on, a new row's id is given here, below the devices' blocks (core/Sync/Ids)
            $id = \Radiance\Sync\Ids::for_insert($this->db, 'rpos_supplier_item_aliases');
            $known = $id === null ? null : $this->db->value('SELECT alias_id FROM {rpos_supplier_item_aliases} WHERE supplier_id = :s AND dr_key = :k', ['s' => $supplier, 'k' => $key]);
            $this->db->exec('INSERT INTO {rpos_supplier_item_aliases} (' . ($id === null ? '' : '`' . $id['column'] . '`, ') . 'supplier_id, dr_key, dr_text, item_id, pack_factor, uses, last_at, added_by)'
                . ' VALUES (' . ($id === null ? '' : $id['sql'] . ', ') . ':s, :k, :t, :i, :f, 1, :now, :p)'
                . ' ON CONFLICT (supplier_id, dr_key) DO UPDATE SET uses = CASE WHEN item_id = excluded.item_id THEN uses + 1 ELSE 1 END,'
                . ' pack_factor = excluded.pack_factor, item_id = excluded.item_id, dr_text = excluded.dr_text, last_at = excluded.last_at',
                ['s' => $supplier, 'k' => $key, 't' => trim((string) $l['dr_text']), 'i' => (int) $l['item_id'], 'f' => $factor, 'now' => $now, 'p' => $person] + ($id['params'] ?? []));
            if ($id !== null && $known === null) {
                \Radiance\Sync\Ids::remember($this->db, 'rpos_supplier_item_aliases', (int) $this->db->pdo()->lastInsertId());
            }
        }
    }

    /** the draft's supplier paper says what the draft says: its supplier, number, date and total */
    private function sync_paper(Db $db, int $draft_id): void
    {
        $d = $this->draft($draft_id);
        if ($d === null || (int) $d['paper_id'] <= 0) {
            return;
        }
        $row = ['supplier_id' => (int) $d['supplier_id'], 'reference' => mb_substr((string) $d['dr_no'], 0, 60), 'ref_key' => Papers::ref_key((string) $d['dr_no'])];
        if ((string) $d['dr_date'] !== '') {
            $row['paper_date'] = (string) $d['dr_date'];
        }
        if ((int) $d['total'] > 0) {
            $row['total'] = (int) $d['total'];
        }
        $db->update('rpos_supplier_papers', $row, 'paper_id = :id', ['id' => (int) $d['paper_id']]);
    }

    /** who changed the draft last and when, and the activity row saying what */
    private function touch(Db $db, int $draft_id, int $person, string $now, string $what, ?array $before = null, ?array $after = null): void
    {
        $db->update('rpos_receiving_drafts', ['updated_by' => $person, 'updated_at' => $now], 'draft_id = :id', ['id' => $draft_id]);
        $d = $this->draft($draft_id);
        Activity::log($db, 'receiving.draft.edited', 'rpos_receiving_drafts', $draft_id, ($d !== null ? self::label($d) : 'Draft ' . $draft_id) . ' · ' . $what, $before, $after, $person);
    }

    /** @return array{items: array<int, array>, by_token: array<string, list<int>>} the shop's items, tokenised once a request */
    private function item_index(): array
    {
        if ($this->items === null) {
            $this->items = [];
            foreach ($this->db->select('SELECT item_id, name, cost_price FROM {items} WHERE deleted = 0') as $r) {
                $this->items[(int) $r['item_id']] = ['item_id' => (int) $r['item_id'], 'name' => (string) $r['name'], 'cost' => (int) $r['cost_price'], 'tokens' => Draft_match::tokens((string) $r['name'])];
            }
        }
        $by = [];
        foreach ($this->items as $id => $it) {
            foreach (array_unique($it['tokens']) as $t) {
                $by[$t][] = $id;
            }
        }

        return ['items' => $this->items, 'by_token' => $by];
    }

    private const SELECT = "SELECT d.*, COALESCE(NULLIF(TRIM(s.company_name), ''), TRIM(COALESCE(sp.first_name, '') || ' ' || COALESCE(sp.last_name, ''))) AS supplier_name,"
        . ' sl.location_name,'
        . " TRIM(COALESCE(cp.first_name, '') || ' ' || COALESCE(cp.last_name, '')) AS created_by_name,"
        . " TRIM(COALESCE(up.first_name, '') || ' ' || COALESCE(up.last_name, '')) AS updated_by_name,"
        . " TRIM(COALESCE(bp.first_name, '') || ' ' || COALESCE(bp.last_name, '')) AS submitted_by_name,"
        . " TRIM(COALESCE(ap.first_name, '') || ' ' || COALESCE(ap.last_name, '')) AS approved_by_name,"
        . ' (SELECT COUNT(*) FROM {rpos_receiving_draft_lines} l WHERE l.draft_id = d.draft_id) AS lines_n,'
        . ' (SELECT COALESCE(SUM(l.amount), 0) FROM {rpos_receiving_draft_lines} l WHERE l.draft_id = d.draft_id) AS lines_sum'
        . ' FROM {rpos_receiving_drafts} d LEFT JOIN {suppliers} s ON s.person_id = d.supplier_id LEFT JOIN {people} sp ON sp.person_id = d.supplier_id'
        . ' LEFT JOIN {stock_locations} sl ON sl.location_id = d.location_id'
        . ' LEFT JOIN {people} cp ON cp.person_id = d.created_by LEFT JOIN {people} up ON up.person_id = d.updated_by'
        . ' LEFT JOIN {people} bp ON bp.person_id = d.submitted_by LEFT JOIN {people} ap ON ap.person_id = d.approved_by';
}
