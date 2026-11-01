<?php
require_once dirname(__DIR__, 2) . '/cashups/lib/Cashup_store.php';

/**
 * The Investigation page's checks (#131; owner, 2026-10-27: "add a nav for RCA / Investigation. this check suspicious
 * activities of cashiers and suspicious sales. like bigger base price than selling price??? single day continues
 * divided receiving ... pls check historically. or search for web search for common analysis findings"). Read only,
 * over the range asked (the shop's whole history by default). Each check lists the records behind it; nothing here is
 * a verdict: a pattern to review, never proof (loss-prevention practice: Agilence, ACFE fraud tree, the research note
 * in DECISIONS.md). Money is in centavos and quantities in thousandths, as the shop file stores them.
 *
 * The cashier scorecard compares each cashier with the shop's own median (a small shop has two to five cashiers, too
 * few for z-scores): a rate at least RATIO times the median, on at least MIN_SALES sales and MIN_EVENTS events of
 * their own, is marked; the cash share is marked when it is at most half the median (a skimmer records non-cash).
 */
final class Investigation_checks
{
    public const LIMIT = 200;
    public const RATIO = 2.0;
    public const MIN_SALES = 20;
    public const MIN_EVENTS = 3;
    /** receivings of one line each by one person from one supplier on one day */
    public const SPLIT_MIN = 3;
    /** ...all within this many minutes of the first: one sitting (#198) */
    public const SITTING_MINUTES = 120;
    /** the SC/PWD 20% as stored (percent x 100) */
    public const SC_RATE = 2000;
    /** a cost this many times the price: a pack or unit mistake in the cost, listed apart */
    public const SUSPECT_COST = 5;
    public const RETURN_LOOKBACK_DAYS = 30;
    /** a voided sale rung again cheaper by the same cashier within this many minutes */
    public const RERING_MINUTES = 10;
    public const LATE_VOID_MINUTES = 30;
    /** a shift ₱100.00 or more over or short */
    public const SHIFT_MIN = 10000;
    /** an hour of the day with under 1% of the shop's sales */
    public const OFF_HOURS_SHARE = 0.01;
    /** SC/PWD ID numbers: more than this many sales in one week, or more than one name, or two branches in a day */
    public const ID_WEEK_MAX = 5;
    public const CHECKS = ['below_cost', 'split_receivings', 'late_receivings', 'unpapered_receivings', 'supplier_papers', 'dr_lines', 'selling_gaps', 'voids', 'returns', 'scpwd_ids', 'price_changes', 'stock_adjustments', 'cash_shifts', 'off_hours', 'temporary_items', 'suspended', 'sensitive'];
    /** activity rows worth a look: deletions, people and their permissions, settings, money corrections */
    public const SENSITIVE = ['item.deleted', 'item.bulk', 'item.import', 'employee.saved', 'employee.deleted', 'settings.saved', 'settings.locations', 'settings.location_archived',
        'receiving.deleted', 'receiving.changed', 'cashup.changed', 'cashup.deleted', 'sale.edited', 'customer.discount', 'machine.removed', 'machine.device_set', 'machine.device_cleared'];

    /** the line's net unit price (centavos) after its own discount */
    private const UNIT_NET = '(CASE WHEN si.discount_type = 0 THEN si.item_unit_price * (10000 - si.discount) / 10000.0 ELSE si.item_unit_price - si.discount END)';
    /** the line's net amount (centavos) */
    private const LINE_NET = '(CASE WHEN si.discount_type = 0 THEN si.quantity_purchased * si.item_unit_price * (10000 - si.discount) / 10000000.0 ELSE si.quantity_purchased * (si.item_unit_price - si.discount) / 1000.0 END)';
    private const MANUAL_STOCK = "inv.trans_comment NOT LIKE 'POS %' AND inv.trans_comment NOT LIKE 'RECV %' AND inv.trans_comment NOT LIKE 'Deleting receiving %'";

    /** @var array<int, string>|null */
    private ?array $names = null;

    /**
     * @param string $from first moment, 'Y-m-d H:i:s' (the shop's time)
     * @param string $to the moment after the last, 'Y-m-d H:i:s'
     * @param int|null $location a branch (stock location), null for every branch
     * @param int|null $person one person's records only (the NTE, #132), null for everyone's
     */
    public function __construct(private object $db, private string $from, private string $to, private ?int $location = null, private ?int $person = null)
    {
    }

    /** A person's name ('#id' for one no longer in the shop) */
    public function name(int $person_id): string
    {
        if ($this->names === null) {
            $this->names = [];
            foreach ($this->db->select("SELECT person_id, TRIM(first_name || ' ' || last_name) AS name FROM {people}") as $row) {
                $this->names[(int) $row['person_id']] = (string) $row['name'];
            }
        }

        return ($this->names[$person_id] ?? '') !== '' ? $this->names[$person_id] : '#' . $person_id;
    }

    /** @return array<string, mixed> the range's parameters */
    private function range(): array
    {
        return ['from' => $this->from, 'to' => $this->to] + ($this->location !== null ? ['loc' => $this->location] : []) + ($this->person !== null ? ['person' => $this->person] : []);
    }

    /** one person's records only (nothing when everyone's): $column is the record's person */
    private function by(string $column): string
    {
        return $this->person !== null ? " AND $column = :person" : '';
    }

    /** a sale has a line at the branch asked (nothing when every branch) */
    private function sale_at(string $sale = 's'): string
    {
        return $this->location !== null ? " AND EXISTS (SELECT 1 FROM {sales_items} l WHERE l.sale_id = $sale.sale_id AND l.item_location = :loc)" : '';
    }

    private function has_table(string $table): bool
    {
        return (int) $this->db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => (defined('DB_PREFIX') ? DB_PREFIX : '') . $table]) === 1;
    }

    // ================================================================================================ the checks

    /**
     * Sold below cost: a completed sale's line whose net price is under its cost. The 20% SC/PWD lines (a buyer on the
     * sale, or a 20% line discount) are counted apart: with the VAT exemption a thin-margin medicine sells below cost
     * by law. A cost SUSPECT_COST times the price or more is a cost mistake (a pack's cost on a piece), counted apart.
     * @return array{rows: list<array>, counts: array<string, int>, loss: int, by_person: array<int, int>}
     */
    public function below_cost(): array
    {
        $buyers = $this->has_table('rpos_discount_buyers') ? 'EXISTS (SELECT 1 FROM {rpos_discount_buyers} b WHERE b.sale_id = s.sale_id)' : '0';
        $base = 'SELECT s.sale_id, s.sale_time, s.employee_id, si.item_id, si.line, COALESCE(NULLIF(i.name, \'\'), si.description) AS item,'
            . ' si.quantity_purchased AS qty, si.item_unit_price AS price, si.item_cost_price AS cost, ' . self::UNIT_NET . ' AS net,'
            . " CASE WHEN si.item_unit_price > 0 AND si.item_cost_price >= " . self::SUSPECT_COST . " * si.item_unit_price THEN 'suspect'"
            . " WHEN $buyers OR (si.discount_type = 0 AND si.discount = " . self::SC_RATE . ") THEN 'scpwd' ELSE 'main' END AS kind"
            . ' FROM {sales} s JOIN {sales_items} si ON si.sale_id = s.sale_id LEFT JOIN {items} i ON i.item_id = si.item_id'
            . ' WHERE s.sale_time >= :from AND s.sale_time < :to AND s.sale_status = 0 AND s.sale_type IN (0, 1)'
            . ' AND si.quantity_purchased > 0 AND si.item_cost_price > 0 AND ' . self::UNIT_NET . ' < si.item_cost_price'
            . ($this->location !== null ? ' AND si.item_location = :loc' : '') . $this->by('s.employee_id');
        $counts = ['main' => 0, 'scpwd' => 0, 'suspect' => 0];
        $loss = 0;
        $by_person = [];
        foreach ($this->db->select("SELECT kind, employee_id, COUNT(*) AS n, SUM((cost - net) * qty / 1000.0) AS loss FROM ($base) GROUP BY kind, employee_id", $this->range()) as $row) {
            $counts[$row['kind']] += (int) $row['n'];
            if ($row['kind'] === 'main') {
                $loss += (int) round((float) $row['loss']);
                $by_person[(int) $row['employee_id']] = ($by_person[(int) $row['employee_id']] ?? 0) + (int) $row['n'];
            }
        }
        $rows = $this->db->select("SELECT * FROM ($base) WHERE kind = 'main' ORDER BY (cost - net) * qty DESC, sale_time DESC LIMIT " . self::LIMIT, $this->range());
        foreach ($rows as &$row) {
            $row['loss'] = (int) round(((float) $row['cost'] - (float) $row['net']) * (int) $row['qty'] / 1000);
            $row['net'] = (int) round((float) $row['net']);
            $row['who'] = $this->name((int) $row['employee_id']);
        }

        return ['rows' => $rows, 'counts' => $counts, 'loss' => $loss, 'by_person' => $by_person];
    }

    /**
     * Split receivings (the owner's own example): one person, one supplier, one day, SPLIT_MIN or more receivings of
     * one line each, where one receiving of many lines was the way. It can stay under a limit, cover a shrink with
     * receipts, or rewrite costs and prices one item at a time; or be a delivery that came in pieces.
     * Each run is told apart (#198): "one sitting" (all within SITTING_MINUTES), "spread over the day", or "spread over N
     * days" (the same person kept receiving one item at a time from that supplier on the days around it, N days in a
     * row): a keying habit, against goods that came in pieces.
     * @return array{rows: list<array>, total: int, by_person: array<int, int>}
     */
    public function split_receivings(): array
    {
        $loc = $this->location !== null ? ' AND ri.item_location = :loc' : '';
        $cte = 'WITH r AS (SELECT rc.receiving_id, rc.employee_id, rc.supplier_id, date(rc.receiving_time) AS day, MIN(rc.receiving_time) AS at,'
            . ' COUNT(*) AS lines, MIN(ri.item_id) AS item_id, SUM(ri.quantity_purchased) AS qty, SUM(ri.quantity_purchased * ri.item_cost_price / 1000.0) AS cost'
            . ' FROM {receivings} rc JOIN {receivings_items} ri ON ri.receiving_id = rc.receiving_id'
            . " WHERE rc.receiving_time >= :from AND rc.receiving_time < :to$loc" . $this->by('rc.employee_id') . ' GROUP BY rc.receiving_id)';
        $rows = $this->db->select(
            $cte
            . ' SELECT r.day, r.employee_id, r.supplier_id, COUNT(*) AS receivings, MIN(r.at) AS first_at, MAX(r.at) AS last_at, SUM(r.qty) AS qty, SUM(r.cost) AS cost,'
            . " GROUP_CONCAT(COALESCE(NULLIF(i.name, ''), '#' || r.item_id), ' · ') AS items, GROUP_CONCAT(r.receiving_id) AS ids,"
            . " (SELECT COALESCE(NULLIF(sp.company_name, ''), '') FROM {suppliers} sp WHERE sp.person_id = r.supplier_id) AS supplier"
            . ' FROM r LEFT JOIN {items} i ON i.item_id = r.item_id WHERE r.lines = 1'
            . ' GROUP BY r.day, r.employee_id, r.supplier_id HAVING COUNT(*) >= ' . self::SPLIT_MIN
            . ' ORDER BY receivings DESC, r.day DESC LIMIT ' . self::LIMIT,
            $this->range()
        );
        // the days each person received one item at a time from each supplier: a run's neighbours
        $days = [];
        if ($rows !== []) {
            foreach ($this->db->select($cte . ' SELECT DISTINCT r.employee_id, COALESCE(r.supplier_id, 0) AS supplier_id, r.day FROM r WHERE r.lines = 1', $this->range()) as $d) {
                $days[(int) $d['employee_id'] . '|' . (int) $d['supplier_id']][(string) $d['day']] = true;
            }
        }
        $by_person = [];
        $sittings = ['one' => 0, 'hours' => 0, 'days' => 0];
        foreach ($rows as &$row) {
            $row['who'] = $this->name((int) $row['employee_id']);
            $row['cost'] = (int) round((float) $row['cost']);
            $by_person[(int) $row['employee_id']] = ($by_person[(int) $row['employee_id']] ?? 0) + 1;
            $run = $days[(int) $row['employee_id'] . '|' . (int) ($row['supplier_id'] ?? 0)] ?? [];
            $n = 1;
            foreach (['-1', '+1'] as $step) {
                for ($d = date('Y-m-d', (int) strtotime($row['day'] . ' ' . $step . ' day')); isset($run[$d]); $d = date('Y-m-d', (int) strtotime($d . ' ' . $step . ' day'))) {
                    $n++;
                }
            }
            $row['span_minutes'] = (int) round((strtotime((string) $row['last_at']) - strtotime((string) $row['first_at'])) / 60);
            $row['run_days'] = $n;
            $row['sitting'] = $n > 1 ? 'days' : ($row['span_minutes'] <= self::SITTING_MINUTES ? 'one' : 'hours');
            $sittings[$row['sitting']]++;
        }
        unset($row);

        return ['rows' => $rows, 'total' => count($rows), 'by_person' => $by_person, 'sittings' => $sittings];
    }

    /**
     * Late stock-in (#138; owner, 2026-10-28, on JVM: "delay niya iniistock-in pag nag reklamo na ang owner"): each
     * receiving line against the item's stock at that branch just before it (every movement, the whole history): below
     * zero means the goods were sold before they were received, and the time since the stock went below zero is how late
     * the stock-in was. The late lines (the latest first by days late), and each person's lines, late lines, days late
     * (median, 3 in 4, longest), units sold before received and their value at today's cost.
     * @return array{rows: list<array>, total: int, people: list<array>, by_person: array<int, int>, rate_by_person: array<int, float>}
     */
    public function late_receivings(): array
    {
        $at = $this->location !== null ? ' WHERE trans_location = :loc' : '';
        $found = $this->db->select(
            'WITH mv AS (SELECT trans_id, trans_items, trans_location, trans_date, trans_inventory, trans_user, trans_comment,'
            . " SUM(trans_inventory) OVER (PARTITION BY trans_items, trans_location ORDER BY trans_date, trans_id ROWS UNBOUNDED PRECEDING) AS bal FROM {inventory}$at),"
            . ' went AS (SELECT trans_items, trans_location, trans_date FROM mv WHERE bal < 0 AND bal - trans_inventory >= 0),'
            . " recv AS (SELECT * FROM mv WHERE trans_comment LIKE 'RECV %' AND trans_inventory > 0 AND trans_date >= :from AND trans_date < :to" . $this->by('trans_user') . ')'
            . ' SELECT recv.trans_id, recv.trans_user, recv.trans_date, recv.trans_items, recv.trans_comment, recv.trans_inventory AS qty, recv.bal - recv.trans_inventory AS before,'
            . ' (SELECT MAX(w.trans_date) FROM went w WHERE w.trans_items = recv.trans_items AND w.trans_location = recv.trans_location AND w.trans_date <= recv.trans_date) AS neg_since'
            . ' FROM recv',
            $this->range()
        );
        $cost = [];
        $names = [];
        $people = [];
        $rows = [];
        foreach ($found as $r) {
            $who = (int) $r['trans_user'];
            $p = &$people[$who];
            $p ??= ['person_id' => $who, 'who' => $this->name($who), 'lines' => 0, 'late' => 0, 'days' => [], 'units' => 0, 'value' => 0];
            $p['lines']++;
            if ((int) $r['before'] < 0 && $r['neg_since'] !== null) {
                $item = (int) $r['trans_items'];
                if (!isset($cost[$item])) {
                    $i = $this->db->row('SELECT name, cost_price FROM {items} WHERE item_id = :id', ['id' => $item]);
                    $cost[$item] = (int) ($i['cost_price'] ?? 0);
                    $names[$item] = (string) ($i['name'] ?? '#' . $item);
                }
                $days = (int) floor((strtotime((string) $r['trans_date']) - strtotime((string) $r['neg_since'])) / 86400);
                $units = min(-(int) $r['before'], (int) $r['qty']);
                $value = (int) round($units * $cost[$item] / 1000);
                $p['late']++;
                $p['days'][] = $days;
                $p['units'] += $units;
                $p['value'] += $value;
                $rows[] = ['trans_id' => (int) $r['trans_id'], 'trans_date' => (string) $r['trans_date'], 'neg_since' => (string) $r['neg_since'], 'days' => $days,
                    'receiving_id' => (int) preg_replace('/\D/', '', (string) $r['trans_comment']), 'employee_id' => $who, 'who' => $p['who'],
                    'item' => $names[$item], 'qty' => (int) $r['qty'], 'units' => $units, 'value' => $value];
            }
            unset($p);
        }
        $out = [];
        $by_person = [];
        $rate = [];
        foreach ($people as $who => $p) {
            $d = $p['days'];
            sort($d);
            $out[] = ['person_id' => $who, 'who' => $p['who'], 'lines' => $p['lines'], 'late' => $p['late'], 'share' => $p['lines'] > 0 ? round(100 * $p['late'] / $p['lines'], 1) : 0.0,
                'median' => self::median($d), 'p75' => $d !== [] ? $d[(int) floor(0.75 * (count($d) - 1))] : 0, 'longest' => $d !== [] ? max($d) : 0, 'units' => $p['units'], 'value' => $p['value']];
            $by_person[$who] = $p['late'];
            $rate[$who] = $p['lines'] > 0 ? round(100 * $p['late'] / $p['lines'], 1) : 0.0;
        }
        usort($out, static fn (array $a, array $b): int => $b['late'] <=> $a['late']);
        usort($rows, static fn (array $a, array $b): int => $b['days'] <=> $a['days'] ?: strcmp($b['trans_date'], $a['trans_date']));

        return ['rows' => array_slice($rows, 0, self::LIMIT), 'total' => count($rows), 'people' => $out, 'by_person' => $by_person, 'rate_by_person' => $rate];
    }

    /** DR lines (#198): a line is matched to receivings from DR_BEFORE days before its DR's date to DR_AFTER after */
    public const DR_BEFORE = 2;
    public const DR_AFTER = 90;
    /** received within this many days of the DR's date: on time */
    public const DR_ON_TIME = 2;
    /** a line never received: the owner's add-backs of its item (no date named) looked for this long after its DR */
    public const DR_LATER = 150;
    /** what is left of a line under this (thousandths: 0.05 of a piece) is a split box's rounding, not a piece missing */
    public const DR_ROUNDING = 50;
    /** received in full: within this (thousandths: 0.01 of a piece) */
    public const DR_FULL = 10;
    /** a line's classes, in the order the card counts them */
    public const DR_CLASSES = ['on_time', 'late', 'late_added_back', 'added_back', 'partial', 'never'];
    /** a hand stock move that adds back a delivery not stocked in ("Not yet stockin from ... delivered on March 18") */
    private const ADDBACK_WORDS = '/not\s*yet|not\s*stock|deliver|stock\s*-?\s*in|hindi\s+pa|dumating/i';
    /** a day named in it: a month (English, short or long, or Filipino) and its day; the year is the DR's */
    private const CITED_DAY = '/\b(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?'
        . '|enero|pebrero|marso|abril|mayo|hunyo|hulyo|agosto|setyembre|oktubre|nobyembre|disyembre)\.?\s*(\d{1,2})(?!\d)/i';
    private const MONTH_OF = ['jan' => 1, 'ene' => 1, 'feb' => 2, 'peb' => 2, 'mar' => 3, 'apr' => 4, 'abr' => 4, 'may' => 5, 'jun' => 6, 'hun' => 6, 'jul' => 7, 'hul' => 7,
        'aug' => 8, 'ago' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'okt' => 10, 'nov' => 11, 'nob' => 11, 'dec' => 12, 'dis' => 12];

    /**
     * DR lines not stocked in, or stocked in late (#198; the JVM investigation, 2026-11-01): each line of a supplier's DR
     * (a draft approved, or a past DR loaded as historical: rpos_receiving_drafts, its quantity for the DR's branch) is
     * matched with the shop's receivings of its item at that branch from DR_BEFORE days before the DR's date to DR_AFTER
     * after, oldest first and cumulative: the DRs in date order, a receiving answering one line once. An add-back by hand
     * whose comment names the delivery's day (within a day of the DR's date: "Not yet stockin from Norte delivered on
     * March 18") counts as received too. Each line comes out on time (its last receiving within DR_ON_TIME days), late
     * (N days), late with the rest added back, never received but added back, partly received, or never received
     * (marked when the owner added the item later without naming the DR). Valued at the DR's price; each person who keyed
     * the receivings: their lines, the value at the DR's price, how many late, days after the DR. The DRs before the range
     * are read too (two windows back), for what they took; a line whose item is not matched yet is counted apart. One
     * person asked: the lines they keyed a receiving for. The lines to review (not on time), the largest not stocked in
     * first, then the latest. A receiving linked to a DR (#205, rpos_receiving_dr_links: made by approving it, attached
     * to it afterwards, or a past DR loaded with its receivings) answers that DR first, whatever the window, and never
     * another DR's line; a DR attached to a receiving made by hand is read like a historical one.
     * @return array{rows: list<array>, total: int, lines: int, counts: array<string, int>, missing: int, people: list<array>, by_person: array<int, int>}
     */
    public function dr_lines(): array
    {
        $counts = array_fill_keys(self::DR_CLASSES, 0) + ['unmatched' => 0];
        $none = ['rows' => [], 'total' => 0, 'lines' => 0, 'counts' => $counts, 'missing' => 0, 'people' => [], 'by_person' => []];
        if (!$this->has_table('rpos_receiving_drafts') || !$this->has_table('rpos_receiving_draft_lines')) {
            return $none;
        }
        $first = substr($this->from, 0, 10);
        $last = substr($this->to, 0, 10);
        $lead = date('Y-m-d', (int) strtotime($first . ' -' . 2 * (self::DR_BEFORE + self::DR_AFTER) . ' days'));
        $drafts = "d.status IN ('approved', 'historical', 'attached') AND d.dr_date <> '' AND d.dr_date >= :lead AND d.dr_date < :last" . ($this->location !== null ? ' AND d.location_id = :loc' : '');
        $params = ['lead' => $lead, 'last' => $last] + ($this->location !== null ? ['loc' => $this->location] : []);
        $lines = $this->db->select(
            'SELECT d.draft_id, d.dr_no, d.dr_date, d.location_id, l.line_id, l.item_id, l.dr_text, l.dr_qty, l.pack_factor, l.qty_here, l.price, l.amount,'
            . " COALESCE(NULLIF(i.name, ''), l.dr_text) AS item, COALESCE((SELECT NULLIF(TRIM(sp.company_name), '') FROM {suppliers} sp WHERE sp.person_id = d.supplier_id), '') AS supplier"
            . ' FROM {rpos_receiving_drafts} d JOIN {rpos_receiving_draft_lines} l ON l.draft_id = d.draft_id LEFT JOIN {items} i ON i.item_id = l.item_id'
            . " WHERE $drafts AND l.qty_here > 0 ORDER BY d.dr_date, d.dr_no, d.draft_id, l.page, l.line, l.line_id",
            $params
        );
        if ($lines === []) {
            return $none;
        }
        // the DRs' own receivings (#205): draft => its receivings; a receiving linked to any DR answers only those DRs
        $linked = [];
        $owned = [];
        if ($this->has_table('rpos_receiving_dr_links')) {
            foreach ($this->db->select("SELECT k.draft_id, k.receiving_id FROM {rpos_receiving_dr_links} k JOIN {rpos_receiving_drafts} d ON d.draft_id = k.draft_id WHERE $drafts", $params) as $k) {
                $linked[(int) $k['draft_id']][(int) $k['receiving_id']] = true;
                $owned[(int) $k['receiving_id']] = true;
            }
        }
        // the receivings and the add-backs of the DRs' items, over every DR's window: one list each, in time order
        $items = "SELECT l.item_id FROM {rpos_receiving_draft_lines} l JOIN {rpos_receiving_drafts} d ON d.draft_id = l.draft_id WHERE $drafts AND l.item_id > 0 AND l.qty_here > 0";
        $min = (string) $lines[0]['dr_date'];
        $max = (string) $lines[count($lines) - 1]['dr_date'];
        $pool = [];
        $recv = [];
        $adds = [];
        foreach ($this->db->select(
            'SELECT rc.receiving_id, rc.receiving_time, rc.employee_id, ri.item_id, ri.item_location,'
            . ' CASE WHEN ri.receiving_quantity = 0 THEN ri.quantity_purchased ELSE ri.quantity_purchased * ri.receiving_quantity / 1000.0 END AS qty'
            . ' FROM {receivings_items} ri JOIN {receivings} rc ON rc.receiving_id = ri.receiving_id'
            . " WHERE ri.item_id IN ($items) AND ri.quantity_purchased > 0 AND ((rc.receiving_time >= :lo AND rc.receiving_time <= :hi)"
            . ($owned !== [] ? ' OR rc.receiving_id IN (' . implode(',', array_map('intval', array_keys($owned))) . ')' : '') . ') ORDER BY rc.receiving_time, rc.receiving_id, ri.line',
            $params + ['lo' => date('Y-m-d', (int) strtotime($min . ' -' . self::DR_BEFORE . ' days')) . ' 00:00:00', 'hi' => date('Y-m-d', (int) strtotime($max . ' +' . self::DR_AFTER . ' days')) . ' 00:00:00']
        ) as $r) {
            if ((float) $r['qty'] <= 0) {
                continue;
            }
            $recv[(int) $r['item_id']][(int) $r['item_location']][] = count($pool);
            $pool[] = ['kind' => 'recv', 't' => (int) strtotime((string) $r['receiving_time']), 'day' => substr((string) $r['receiving_time'], 0, 10), 'left' => (float) $r['qty'], 'qty' => (float) $r['qty'],
                'receiving_id' => (int) $r['receiving_id'], 'employee_id' => (int) $r['employee_id']];
        }
        foreach ($this->db->select(
            'SELECT inv.trans_id, inv.trans_date, inv.trans_items, inv.trans_location, inv.trans_inventory, inv.trans_comment FROM {inventory} inv'
            . " WHERE inv.trans_items IN ($items) AND inv.trans_inventory > 0 AND inv.trans_comment NOT LIKE 'POS %' AND inv.trans_comment NOT LIKE 'RECV %' AND inv.trans_comment NOT LIKE 'Deleting %'"
            . ' AND inv.trans_date >= :lo AND inv.trans_date <= :hi ORDER BY inv.trans_date, inv.trans_id',
            $params + ['lo' => $min . ' 00:00:00', 'hi' => date('Y-m-d', (int) strtotime($max . ' +' . self::DR_LATER . ' days')) . ' 23:59:59']
        ) as $a) {
            $comment = trim((string) $a['trans_comment']);
            $cited = [];
            if (preg_match_all(self::CITED_DAY, $comment, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $c) {
                    $cited[] = [self::MONTH_OF[strtolower(substr($c[1], 0, 3))], (int) $c[2]];
                }
            }
            $adds[(int) $a['trans_items']][(int) $a['trans_location']][] = count($pool);
            $pool[] = ['kind' => 'add', 't' => (int) strtotime((string) $a['trans_date']), 'day' => substr((string) $a['trans_date'], 0, 10), 'left' => (float) $a['trans_inventory'], 'qty' => (float) $a['trans_inventory'],
                'trans_id' => (int) $a['trans_id'], 'comment' => $comment, 'words' => preg_match(self::ADDBACK_WORDS, $comment) === 1, 'cited' => $cited];
        }

        $rows = [];
        $people = [];
        $checked = 0;
        $missing = 0;
        foreach ($lines as $l) {
            $item = (int) $l['item_id'];
            $listed = (string) $l['dr_date'] >= $first;
            if ($item <= 0) {
                $counts['unmatched'] += $listed && $this->person === null ? 1 : 0;
                continue;
            }
            $pf = (int) $l['pack_factor'] > 0 ? (int) $l['pack_factor'] : 1000;
            $due = (int) $l['qty_here'] * $pf / 1000;
            // the DR's price per DR unit; a line's value: its shop units at it
            $price = (int) $l['price'] > 0 ? (float) $l['price'] : ((int) $l['dr_qty'] > 0 ? (int) $l['amount'] * 1000 / (int) $l['dr_qty'] : 0.0);
            $value = static fn (float $q): int => (int) round($q * $price / $pf);
            $day = (string) $l['dr_date'];
            $dr = (int) strtotime($day . ' 00:00:00');
            $lo = (int) strtotime($day . ' 00:00:00 -' . self::DR_BEFORE . ' days');
            $hi = (int) strtotime($day . ' 00:00:00 +' . self::DR_AFTER . ' days');
            $at = (int) $l['location_id'];
            // the supplier's own name in a comment says which delivery it is, like the words do
            $word = preg_match('/[\p{L}]{4,}/u', (string) $l['supplier'], $w) === 1 ? mb_strtolower($w[0]) : '';
            $names = static fn (array $a): bool => $a['words'] || ($word !== '' && str_contains(mb_strtolower($a['comment']), $word));
            $cand = [];
            $mine = $linked[(int) $l['draft_id']] ?? [];
            foreach ($at > 0 ? [$at] : array_keys($recv[$item] ?? []) as $loc) {
                foreach ($recv[$item][$loc] ?? [] as $i) {
                    // another DR's own receiving is never this line's
                    if (!isset($owned[$pool[$i]['receiving_id']]) || isset($mine[$pool[$i]['receiving_id']])) {
                        $cand[] = $i;
                    }
                }
            }
            foreach ($at > 0 ? [$at] : array_keys($adds[$item] ?? []) as $loc) {
                foreach ($adds[$item][$loc] ?? [] as $i) {
                    if ($pool[$i]['t'] >= $dr && $names($pool[$i]) && self::cites($pool[$i]['cited'], $day)) {
                        $cand[] = $i;
                    }
                }
            }
            // this DR's own receivings first (#205), then in time order; at the same moment a receiving first (the pool's order)
            $own = static fn (int $i): int => $pool[$i]['kind'] === 'recv' && isset($mine[$pool[$i]['receiving_id']]) ? 0 : 1;
            usort($cand, static fn (int $x, int $y): int => $own($x) <=> $own($y) ?: $pool[$x]['t'] <=> $pool[$y]['t'] ?: $x <=> $y);
            $need = $due;
            $used = [];
            foreach ($cand as $i) {
                if ($need <= 1e-6) {
                    break;
                }
                // its own receiving answers it whatever the window; any other only inside it
                if ($own($i) === 1 && $pool[$i]['t'] > $hi) {
                    break;
                }
                if (($own($i) === 1 && $pool[$i]['t'] < $lo) || $pool[$i]['left'] <= 1e-6) {
                    continue;
                }
                $take = min($pool[$i]['left'], $need);
                $pool[$i]['left'] -= $take;
                $need -= $take;
                $used[] = [$i, $take];
            }
            if ($need < self::DR_ROUNDING) {
                $need = 0.0;
            }
            $added = 0.0;
            $by = [];
            $ids = [];
            $last_day = null;
            foreach ($used as [$i, $take]) {
                $u = $pool[$i];
                if ($u['kind'] === 'add') {
                    $added += $take;
                    continue;
                }
                $last_day = $u['day'];
                $ids[$u['receiving_id']] = true;
                $days = self::days_between($day, $u['day']);
                $p = &$by[$u['employee_id']];
                $p ??= ['qty' => 0.0, 'ids' => [], 'days' => $days, 'value' => 0];
                $p['qty'] += $take;
                $p['ids'][$u['receiving_id']] = $u['receiving_id'];
                $p['days'] = max($p['days'], $days);
                $p['value'] += $value($take);
                unset($p);
            }
            $got = $due - $need;
            $received = $got - $added;
            $late = $last_day !== null ? self::days_between($day, $last_day) : null;
            $full = $got >= $due - self::DR_FULL;
            $class = match (true) {
                $full && $added <= 1e-6 => ($late ?? 0) <= self::DR_ON_TIME ? 'on_time' : 'late',
                $full && $received > 1e-6 => 'late_added_back',
                $full => 'added_back',
                $got > 1e-6 => 'partial',
                default => 'never',
            };
            if (!$listed || ($this->person !== null && !isset($by[$this->person]))) {
                continue;
            }
            // never received: the owner's add-backs of the item in the DR_LATER days after that name no day (or this DR's,
            // taken by another line already); one that names another day is another delivery's
            $later = 0.0;
            if ($class === 'never') {
                $until = (int) strtotime($day . ' 00:00:00 +' . self::DR_LATER . ' days');
                foreach ($at > 0 ? [$at] : array_keys($adds[$item] ?? []) as $loc) {
                    foreach ($adds[$item][$loc] ?? [] as $i) {
                        if ($pool[$i]['t'] >= $dr && $pool[$i]['t'] <= $until && $names($pool[$i]) && ($pool[$i]['cited'] === [] || self::cites($pool[$i]['cited'], $day))) {
                            $later += $pool[$i]['qty'];
                        }
                    }
                }
            }
            $checked++;
            $counts[$class]++;
            $line_missing = $value($need);
            $missing += $line_missing;
            foreach ($by as $who => $p) {
                $q = &$people[$who];
                $q ??= ['person_id' => $who, 'who' => $this->name($who), 'lines' => 0, 'late' => 0, 'value' => 0, 'late_value' => 0, 'days' => []];
                $q['lines']++;
                $q['value'] += $p['value'];
                $q['days'][] = max(0, $p['days']);
                if ($p['days'] > self::DR_ON_TIME) {
                    $q['late']++;
                    $q['late_value'] += $p['value'];
                }
                unset($q);
            }
            if ($class === 'on_time') {
                continue;
            }
            uasort($by, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
            $rows[] = ['line_id' => (int) $l['line_id'], 'draft_id' => (int) $l['draft_id'], 'dr_no' => (string) $l['dr_no'], 'dr_date' => $day, 'supplier' => (string) $l['supplier'],
                'item_id' => $item, 'item' => (string) $l['item'], 'dr_text' => (string) $l['dr_text'], 'class' => $class, 'days' => $late,
                'due' => (int) round($due), 'received' => (int) round($received), 'added_back' => (int) round($added), 'missing' => (int) round($need), 'later' => (int) round($later),
                'value_due' => $value($due), 'value_missing' => $line_missing, 'receivings' => implode(',', array_keys($ids)),
                'who' => implode(', ', array_map(fn (int $id): string => $this->name($id), array_keys($by))),
                'by' => array_map(static fn (array $p): array => ['qty' => (int) round($p['qty']), 'ids' => array_values($p['ids']), 'days' => $p['days'], 'value' => $p['value']], $by),
                'mine' => $this->person !== null ? ['qty' => (int) round($by[$this->person]['qty']), 'ids' => array_values($by[$this->person]['ids']), 'days' => $by[$this->person]['days'], 'value' => $by[$this->person]['value']] : null];
        }
        $out = [];
        $by_person = [];
        foreach ($people as $who => $p) {
            $d = $p['days'];
            $out[] = ['person_id' => $who, 'who' => $p['who'], 'lines' => $p['lines'], 'late' => $p['late'], 'value' => $p['value'], 'late_value' => $p['late_value'],
                'median' => self::median($d), 'longest' => $d !== [] ? max($d) : 0];
            $by_person[$who] = $p['late'];
        }
        usort($out, static fn (array $a, array $b): int => $b['late_value'] <=> $a['late_value'] ?: $b['value'] <=> $a['value']);
        usort($rows, static fn (array $a, array $b): int => $b['value_missing'] <=> $a['value_missing'] ?: ($b['days'] ?? -1) <=> ($a['days'] ?? -1) ?: strcmp($b['dr_date'], $a['dr_date']));

        return ['rows' => array_slice($rows, 0, self::LIMIT), 'total' => count($rows), 'lines' => $checked, 'counts' => $counts, 'missing' => $missing, 'people' => $out, 'by_person' => $by_person];
    }

    /** a comment's named days ([month, day]) include one within a day of $day (its year, or the one before or after) */
    private static function cites(array $cited, string $day): bool
    {
        $year = (int) substr($day, 0, 4);
        foreach ($cited as [$month, $d]) {
            foreach ([$year - 1, $year, $year + 1] as $y) {
                if (checkdate($month, $d, $y) && abs(self::days_between($day, sprintf('%04d-%02d-%02d', $y, $month, $d))) <= 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** whole days from one 'Y-m-d' to another */
    private static function days_between(string $from, string $to): int
    {
        return (int) round((strtotime($to . ' 00:00:00') - strtotime($from . ' 00:00:00')) / 86400);
    }

    /**
     * Receivings with no supplier or no DR/invoice number (#141; owner, 2026-10-28: optional, "but flagged"): each one
     * is a receiving that no supplier's paper can be matched to (#140). By person and month, the latest first.
     * @return array{rows: list<array>, total: int}
     */
    public function unpapered_receivings(): array
    {
        $loc = $this->location !== null ? ' AND EXISTS (SELECT 1 FROM {receivings_items} ri WHERE ri.receiving_id = rc.receiving_id AND ri.item_location = :loc)' : '';
        $rows = $this->db->select(
            "SELECT strftime('%Y-%m', rc.receiving_time) AS m, rc.employee_id, COUNT(*) AS n, SUM(COALESCE(rc.supplier_id, 0) = 0) AS no_supplier,"
            . " SUM(TRIM(COALESCE(rc.reference, '')) = '') AS no_reference FROM {receivings} rc"
            . " WHERE rc.receiving_time >= :from AND rc.receiving_time < :to$loc" . $this->by('rc.employee_id')
            . " GROUP BY m, rc.employee_id HAVING SUM(COALESCE(rc.supplier_id, 0) = 0) > 0 OR SUM(TRIM(COALESCE(rc.reference, '')) = '') > 0 ORDER BY m DESC, n DESC",
            $this->range()
        );
        $total = 0;
        foreach ($rows as &$row) {
            $row['who'] = $this->name((int) $row['employee_id']);
            $total += max((int) $row['no_supplier'], (int) $row['no_reference']);
        }

        return ['rows' => array_slice($rows, 0, self::LIMIT), 'total' => $total];
    }

    /**
     * The suppliers' papers (#140; owner, 2026-10-28: "dapat ba pag uploadin ko si owner ng mga receiving papers from
     * supplier???"): each DR, or statement line, the owner filed that no receiving answers (by its number, or its amount
     * near its date: core/Papers), the delivery that may never have reached the stock; and, in the months the papers
     * cover, the receivings no paper shows, by who received them. One person asked: their receivings only. Those
     * receivings themselves, the largest first, for a Notice to Explain (#198: modules/nte).
     * @return array{rows: list<array>, total: int, no_paper: int, no_paper_value: int, people: list<array>, receivings: list<array>}
     */
    public function supplier_papers(): array
    {
        $none = ['rows' => [], 'total' => 0, 'no_paper' => 0, 'no_paper_value' => 0, 'people' => [], 'receivings' => []];
        if (!$this->has_table('rpos_supplier_papers')) {
            return $none;
        }
        require_once dirname(__DIR__, 2) . '/supplier_papers/lib/Paper_store.php';
        $m = (new \Paper_store($this->db))->matching(substr($this->from, 0, 10), date('Y-m-d', strtotime($this->to . ' -1 day')));
        $rows = [];
        if ($this->person === null) {
            foreach ($m['papers'] as $p) {
                $base = ['paper_id' => (int) $p['paper_id'], 'supplier' => trim((string) $p['supplier_name']) !== '' ? (string) $p['supplier_name'] : '', 'who' => (string) $p['added_by_name']];
                if ($p['kind'] === 'dr') {
                    if (($m['items']['paper:' . (int) $p['paper_id']]['how'] ?? 'none') === 'none') {
                        $rows[] = $base + ['day' => (string) $p['paper_date'], 'reference' => (string) $p['reference'], 'amount' => (int) $p['total']];
                    }
                    continue;
                }
                foreach ($m['lines'][(int) $p['paper_id']] ?? [] as $l) {
                    if (($m['items']['line:' . (int) $l['line_id']]['how'] ?? 'none') === 'none') {
                        $rows[] = $base + ['day' => (string) $l['line_date'], 'reference' => (string) $l['reference'], 'amount' => (int) $l['amount']];
                    }
                }
            }
        }
        $people = [];
        $value = 0;
        $count = 0;
        $receivings = [];
        foreach ($m['unmatched'] as $id) {
            $r = $m['receivings'][$id];
            if ($this->person !== null && (int) $r['employee_id'] !== $this->person) {
                continue;
            }
            $who = (int) $r['employee_id'];
            $people[$who] ??= ['person_id' => $who, 'who' => $this->name($who), 'n' => 0, 'value' => 0];
            $people[$who]['n']++;
            $people[$who]['value'] += (int) $r['total'];
            $value += (int) $r['total'];
            $count++;
            $receivings[] = ['receiving_id' => (int) $r['receiving_id'], 'receiving_time' => (string) $r['receiving_time'], 'supplier' => trim((string) ($r['supplier_name'] ?? '')),
                'reference' => trim((string) $r['reference']), 'total' => (int) $r['total'], 'employee_id' => $who, 'who' => $people[$who]['who']];
        }
        usort($people, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
        usort($receivings, static fn (array $a, array $b): int => $b['total'] <=> $a['total'] ?: strcmp($b['receiving_time'], $a['receiving_time']));

        return ['rows' => array_slice($rows, 0, self::LIMIT), 'total' => count($rows), 'no_paper' => $count, 'no_paper_value' => $value, 'people' => array_values($people),
            'receivings' => array_slice($receivings, 0, self::LIMIT)];
    }

    /** selling gaps (#139): a steady seller sold on this many days of the range, and a gap at least this long */
    public const GAP_ITEM_DAYS = 60;
    public const GAP_DAYS = 14;
    /** ...that long against the item's usual days between sales, the shop open on this share of the gap's days */
    public const GAP_TIMES = 4;
    public const GAP_OPEN = 0.8;
    public const GAP_ITEMS = 300;

    /**
     * Selling gaps (#139; owner, 2026-10-28: "may times na di niya talaga iniistock-in at hindi pinapunch paano naten
     * ito madedetect"): goods never received and never rung up leave no record, but an item that sells steadily (on
     * GAP_ITEM_DAYS days or more) going GAP_DAYS or more (and GAP_TIMES its usual interval) without a sale while the shop
     * is open is a sign. Each gap with the item's stock in the POS at its start (zero or less: never put in; above zero:
     * on the books but nothing rung), the receiving that came during it, who received most for the shop then (both at
     * the branch asked, when one is), and the sales the usual pace would have made (at cost). The largest first.
     * @return array{rows: list<array>, total: int, by_receiver: array<int, array{n: int, value: int}>}
     */
    public function selling_gaps(): array
    {
        $loc_sale = $this->location !== null ? ' AND si.item_location = :loc' : '';
        $params = array_diff_key($this->range(), ['person' => 1]);
        $open = array_flip(array_column($this->db->select(
            "SELECT DISTINCT date(s.sale_time) AS d FROM {sales} s WHERE s.sale_status = 0 AND s.sale_type IN (0, 1) AND s.sale_time >= :from AND s.sale_time < :to" . $this->sale_at(),
            $params
        ), 'd'));
        $items = $this->db->select(
            "SELECT si.item_id, COUNT(DISTINCT date(s.sale_time)) AS days, SUM(si.quantity_purchased) AS qty FROM {sales} s JOIN {sales_items} si ON si.sale_id = s.sale_id"
            . " WHERE s.sale_status = 0 AND s.sale_type IN (0, 1) AND si.quantity_purchased > 0 AND s.sale_time >= :from AND s.sale_time < :to$loc_sale"
            . ' GROUP BY si.item_id HAVING days >= ' . self::GAP_ITEM_DAYS . ' ORDER BY days DESC LIMIT ' . self::GAP_ITEMS,
            $params
        );
        $rows = [];
        $by_receiver = [];
        foreach ($items as $it) {
            $item = (int) $it['item_id'];
            $days = array_column($this->db->select(
                "SELECT DISTINCT date(s.sale_time) AS d FROM {sales_items} si JOIN {sales} s ON s.sale_id = si.sale_id WHERE si.item_id = :item AND s.sale_status = 0 AND s.sale_type IN (0, 1)"
                . " AND si.quantity_purchased > 0 AND s.sale_time >= :from AND s.sale_time < :to$loc_sale ORDER BY d",
                ['item' => $item] + $params
            ), 'd');
            if (count($days) < 2) {
                continue;
            }
            $steps = [];
            for ($i = 1, $n = count($days); $i < $n; $i++) {
                $steps[] = (int) round((strtotime($days[$i]) - strtotime($days[$i - 1])) / 86400);
            }
            $usual = max(1.0, self::median($steps));
            $span_days = max(1, count($open));
            $per_day = ((int) $it['qty'] / 1000) / $span_days;
            foreach ($steps as $i => $gap) {
                if ($gap < self::GAP_DAYS || $gap < self::GAP_TIMES * $usual) {
                    continue;
                }
                $from = $days[$i];
                $to = $days[$i + 1];
                $open_days = 0;
                for ($t = strtotime($from . ' +1 day'); $t < strtotime($to); $t += 86400) {
                    $open_days += isset($open[date('Y-m-d', $t)]) ? 1 : 0;
                }
                if ($open_days < self::GAP_OPEN * ($gap - 1)) {
                    continue;
                }
                $stock = (int) ($this->db->value(
                    'SELECT COALESCE(SUM(trans_inventory), 0) FROM {inventory} WHERE trans_items = :item AND trans_date < :at' . ($this->location !== null ? ' AND trans_location = :loc' : ''),
                    ['item' => $item, 'at' => $from . ' 23:59:59'] + ($this->location !== null ? ['loc' => $this->location] : [])
                ) ?? 0);
                // the receiving into the branch asked during the gap, and who received most there then (#199: every
                // branch's, before 2026-11-01)
                $at_loc = $this->location !== null ? ['loc' => $this->location] : [];
                $in = $this->db->row(
                    "SELECT trans_user, trans_date, trans_comment FROM {inventory} WHERE trans_items = :item AND trans_comment LIKE 'RECV %' AND trans_inventory > 0 AND trans_date > :a AND trans_date < :b"
                    . ($this->location !== null ? ' AND trans_location = :loc' : '') . ' ORDER BY trans_date LIMIT 1',
                    ['item' => $item, 'a' => $from . ' 23:59:59', 'b' => $to . ' 00:00:00'] + $at_loc
                );
                $main = $this->db->row(
                    'SELECT rc.employee_id, COUNT(*) AS n FROM {receivings} rc WHERE rc.receiving_time > :a AND rc.receiving_time < :b'
                    . ($this->location !== null ? ' AND EXISTS (SELECT 1 FROM {receivings_items} ri WHERE ri.receiving_id = rc.receiving_id AND ri.item_location = :loc)' : '')
                    . ' GROUP BY rc.employee_id ORDER BY n DESC LIMIT 1',
                    ['a' => $from . ' 23:59:59', 'b' => $to . ' 00:00:00'] + $at_loc
                );
                $receiver = $main !== null ? (int) $main['employee_id'] : 0;
                if ($this->person !== null && $receiver !== $this->person) {
                    continue;
                }
                $cost = (int) ($this->db->value('SELECT cost_price FROM {items} WHERE item_id = :id', ['id' => $item]) ?? 0);
                $expected = $per_day * $open_days;
                $value = (int) round($expected * $cost);
                $rows[] = ['item_id' => $item, 'item' => (string) ($this->db->value('SELECT name FROM {items} WHERE item_id = :id', ['id' => $item]) ?? '#' . $item),
                    'from' => $from, 'to' => $to, 'days' => $gap - 1, 'open_days' => $open_days, 'per_week' => round(7 * $per_day, 1), 'stock' => $stock, 'zero' => $stock <= 0,
                    'expected' => (int) round($expected * 1000), 'value' => $value,
                    'received_at' => $in['trans_date'] ?? null, 'received_by' => $in !== null ? $this->name((int) $in['trans_user']) : '', 'receiving_id' => $in !== null ? (int) preg_replace('/\D/', '', (string) $in['trans_comment']) : null,
                    'receiver' => $receiver > 0 ? $this->name($receiver) : '', 'receiver_id' => $receiver];
                if ($receiver > 0 && $stock <= 0) {
                    $by_receiver[$receiver] ??= ['n' => 0, 'value' => 0];
                    $by_receiver[$receiver]['n']++;
                    $by_receiver[$receiver]['value'] += $value;
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        return ['rows' => array_slice($rows, 0, self::LIMIT), 'total' => count($rows), 'by_receiver' => $by_receiver];
    }

    /**
     * Voided and cancelled sales (a completed sale is voided with a reason since #97; a sale deleted before that is
     * marked cancelled): who rang it, who voided it, how long after, its amount, and the marks: voided by the one who rang
     * it; voided LATE_VOID_MINUTES or more after the sale; rung again cheaper by the same cashier within RERING_MINUTES
     * with at least half of the same items (owner, 2026-10-28, on JVM: any cheaper sale in ten minutes is every sale in a
     * busy shop); no record of who voided it or when (a sale deleted before #97 is only marked cancelled).
     * @return array{rows: list<array>, total: int, by_person: array<int, int>}
     */
    public function voids(): array
    {
        $voids = $this->has_table('rpos_voids');
        $at = $voids ? 'COALESCE(v.voided_at, s.sale_time)' : 's.sale_time';
        $rows = $this->db->select(
            'SELECT s.sale_id, s.sale_time, s.employee_id, ' . ($voids ? 'v.voided_at, v.voided_by' : 'NULL AS voided_at, NULL AS voided_by') . ", $at AS at,"
            . ' (SELECT SUM(' . self::LINE_NET . ') FROM {sales_items} si WHERE si.sale_id = s.sale_id) AS amount,'
            . ($this->has_table('rpos_activity') ? " (SELECT a.summary FROM {rpos_activity} a WHERE a.action = 'sale.voided' AND a.what_id = CAST(s.sale_id AS TEXT) ORDER BY a.activity_id DESC LIMIT 1) AS reason" : " '' AS reason")
            . ' FROM {sales} s' . ($voids ? ' LEFT JOIN {rpos_voids} v ON v.sale_id = s.sale_id' : '')
            . " WHERE s.sale_status = 2 AND $at >= :from AND $at < :to" . $this->sale_at() . $this->by('s.employee_id')
            . " ORDER BY $at DESC",
            $this->range()
        );
        $by_person = [];
        foreach ($rows as $row) {
            $by_person[(int) $row['employee_id']] = ($by_person[(int) $row['employee_id']] ?? 0) + 1;
        }
        $rows = array_slice($rows, 0, self::LIMIT);
        foreach ($rows as &$row) {
            $row['amount'] = (int) round((float) $row['amount']);
            $row['who'] = $this->name((int) $row['employee_id']);
            $row['by'] = $row['voided_by'] !== null ? $this->name((int) $row['voided_by']) : '';
            $row['self'] = $row['voided_by'] !== null && (int) $row['voided_by'] === (int) $row['employee_id'];
            $minutes = $row['voided_at'] !== null ? (int) floor((strtotime((string) $row['voided_at']) - strtotime((string) $row['sale_time'])) / 60) : null;
            $row['minutes'] = $minutes;
            $row['late'] = $minutes !== null && $minutes >= self::LATE_VOID_MINUTES;
            // rung again cheaper: the same person's next sale within RERING_MINUTES with at least half of its items, for less
            $again = $this->db->row(
                'SELECT s.sale_id, (SELECT SUM(' . self::LINE_NET . ') FROM {sales_items} si WHERE si.sale_id = s.sale_id) AS amount FROM {sales} s'
                . " WHERE s.employee_id = :who AND s.sale_status = 0 AND s.sale_type IN (0, 1) AND s.sale_time > :at AND s.sale_time <= datetime(:at, '+" . self::RERING_MINUTES . " minutes')"
                . ' AND 2 * (SELECT COUNT(DISTINCT x.item_id) FROM {sales_items} x WHERE x.sale_id = s.sale_id AND x.item_id IN (SELECT v.item_id FROM {sales_items} v WHERE v.sale_id = :voided))'
                . ' >= (SELECT COUNT(DISTINCT v.item_id) FROM {sales_items} v WHERE v.sale_id = :voided)'
                . ' AND (SELECT SUM(' . self::LINE_NET . ') FROM {sales_items} si WHERE si.sale_id = s.sale_id) < :amount'
                . ' ORDER BY s.sale_time LIMIT 1',
                ['who' => (int) $row['employee_id'], 'at' => (string) $row['at'], 'voided' => (int) $row['sale_id'], 'amount' => (float) $row['amount']]
            );
            $row['rerung'] = $again !== null ? (int) $again['sale_id'] : null;
            $row['no_record'] = $row['voided_at'] === null;
        }

        return ['rows' => $rows, 'total' => array_sum($by_person), 'by_person' => $by_person];
    }

    /**
     * Returns: who, what, how much, how it was paid back; marked when an item of it was not sold at the shop in the
     * RETURN_LOOKBACK_DAYS before (a refund with no sale behind it), and when the money went back in cash.
     * @return array{rows: list<array>, total: int, amount: int, by_person: array<int, int>}
     */
    public function returns(): array
    {
        $rows = $this->db->select(
            'SELECT s.sale_id, s.sale_time, s.employee_id, SUM(' . self::LINE_NET . ") AS amount, GROUP_CONCAT(COALESCE(NULLIF(i.name, ''), si.description), ' · ') AS items,"
            . " (SELECT GROUP_CONCAT(DISTINCT p.payment_type) FROM {sales_payments} p WHERE p.sale_id = s.sale_id) AS payments,"
            . ' MIN(EXISTS (SELECT 1 FROM {sales} s2 JOIN {sales_items} x ON x.sale_id = s2.sale_id WHERE x.item_id = si.item_id AND s2.sale_status = 0 AND s2.sale_type IN (0, 1)'
            . " AND s2.sale_time < s.sale_time AND s2.sale_time >= datetime(s.sale_time, '-" . self::RETURN_LOOKBACK_DAYS . " days'))) AS sold_before"
            . ' FROM {sales} s JOIN {sales_items} si ON si.sale_id = s.sale_id LEFT JOIN {items} i ON i.item_id = si.item_id'
            . ' WHERE s.sale_type = 4 AND s.sale_status = 0 AND s.sale_time >= :from AND s.sale_time < :to' . ($this->location !== null ? ' AND si.item_location = :loc' : '') . $this->by('s.employee_id')
            . ' GROUP BY s.sale_id ORDER BY s.sale_time DESC',
            $this->range()
        );
        $by_person = [];
        $amount = 0;
        foreach ($rows as $row) {
            $by_person[(int) $row['employee_id']] = ($by_person[(int) $row['employee_id']] ?? 0) + 1;
            $amount += (int) round(abs((float) $row['amount']));
        }
        $rows = array_slice($rows, 0, self::LIMIT);
        foreach ($rows as &$row) {
            $row['amount'] = (int) round(abs((float) $row['amount']));
            $row['who'] = $this->name((int) $row['employee_id']);
            $row['unsold'] = (int) $row['sold_before'] === 0;
            $row['cash'] = in_array('Cash', explode(',', (string) $row['payments']), true);
        }

        return ['rows' => $rows, 'total' => count($by_person) > 0 ? array_sum($by_person) : 0, 'amount' => $amount, 'by_person' => $by_person];
    }

    /**
     * SC/PWD ID numbers (the medicine booklet is gone since DOH AO 2024-0017: the shop's own record is the only count):
     * an ID with more than one name, more than ID_WEEK_MAX sales in one week, at two branches in one day, or too short
     * to be one. IDs compared without spaces, dashes and dots, in capitals.
     * @return array{rows: list<array>, total: int, ids: int}
     */
    public function scpwd_ids(): array
    {
        if (!$this->has_table('rpos_discount_buyers')) {
            return ['rows' => [], 'total' => 0, 'ids' => 0];
        }
        $rows = $this->db->select(
            "WITH b AS (SELECT UPPER(REPLACE(REPLACE(REPLACE(b.id_number, ' ', ''), '-', ''), '.', '')) AS id, b.code, LOWER(TRIM(b.name)) AS name, TRIM(b.name) AS shown,"
            . ' s.sale_time, s.sale_id, s.employee_id, (SELECT MIN(si.item_location) FROM {sales_items} si WHERE si.sale_id = s.sale_id) AS loc'
            . ' FROM {rpos_discount_buyers} b JOIN {sales} s ON s.sale_id = b.sale_id WHERE s.sale_status = 0 AND s.sale_time >= :from AND s.sale_time < :to' . $this->sale_at() . $this->by('s.employee_id') . ')'
            . ' SELECT id, MIN(code) AS code, COUNT(*) AS uses, COUNT(DISTINCT name) AS names, GROUP_CONCAT(DISTINCT shown) AS shown_names, COUNT(DISTINCT date(sale_time)) AS days,'
            . ' MIN(sale_time) AS first_at, MAX(sale_time) AS last_at, COUNT(DISTINCT employee_id) AS cashiers,'
            . " (SELECT MAX(c) FROM (SELECT COUNT(*) AS c FROM b b2 WHERE b2.id = b.id GROUP BY strftime('%Y-%W', b2.sale_time))) AS week_max,"
            . ' (SELECT MAX(c) FROM (SELECT COUNT(DISTINCT loc) AS c FROM b b3 WHERE b3.id = b.id GROUP BY date(b3.sale_time))) AS branches_day'
            . ' FROM b GROUP BY id HAVING names > 1 OR week_max > ' . self::ID_WEEK_MAX . ' OR branches_day > 1 OR LENGTH(id) < 4'
            . ' ORDER BY uses DESC LIMIT ' . self::LIMIT,
            $this->range()
        );
        $ids = (int) $this->db->value(
            "SELECT COUNT(DISTINCT UPPER(REPLACE(REPLACE(REPLACE(b.id_number, ' ', ''), '-', ''), '.', ''))) FROM {rpos_discount_buyers} b JOIN {sales} s ON s.sale_id = b.sale_id"
            . ' WHERE s.sale_status = 0 AND s.sale_time >= :from AND s.sale_time < :to' . $this->sale_at() . $this->by('s.employee_id'),
            $this->range()
        );
        foreach ($rows as &$row) {
            $row['marks'] = array_values(array_filter([
                (int) $row['names'] > 1 ? 'names' : null,
                (int) $row['week_max'] > self::ID_WEEK_MAX ? 'week' : null,
                (int) $row['branches_day'] > 1 ? 'branches' : null,
                strlen((string) $row['id']) < 4 ? 'short' : null,
            ]));
        }

        return ['rows' => $rows, 'total' => count($rows), 'ids' => $ids];
    }

    /**
     * A price lowered and put back (the activity log, since #97): an item's price lowered, then raised again within a
     * day, with the sales of that item rung at the lowered price in between, and who did each.
     * @return array{rows: list<array>, total: int}
     */
    public function price_changes(): array
    {
        if (!$this->has_table('rpos_activity')) {
            return ['rows' => [], 'total' => 0];
        }
        $changes = $this->db->select(
            "SELECT at, person_id, what_id, before_json, after_json FROM {rpos_activity} WHERE action = 'item.price' AND at >= :from AND at < :to ORDER BY what_id, at",
            ['from' => $this->from, 'to' => $this->to]
        );
        $mine = $this->person;
        $rows = [];
        $low = [];
        foreach ($changes as $change) {
            $before = json_decode((string) $change['before_json'], true);
            $after = json_decode((string) $change['after_json'], true);
            if (!is_array($before) || !is_array($after) || !isset($before['unit_price'], $after['unit_price'])) {
                continue;
            }
            $item = (int) $change['what_id'];
            if ((int) $after['unit_price'] < (int) $before['unit_price']) {
                $low[$item] = ['at' => (string) $change['at'], 'by' => (int) $change['person_id'], 'was' => (int) $before['unit_price'], 'low' => (int) $after['unit_price']];
                continue;
            }
            $down = $low[$item] ?? null;
            unset($low[$item]);
            if ($down === null || (int) $after['unit_price'] < $down['was'] || strtotime((string) $change['at']) - strtotime($down['at']) > 86400 || ($mine !== null && $down['by'] !== $mine)) {
                continue;
            }
            $sold = $this->db->row(
                'SELECT COUNT(*) AS lines, COALESCE(SUM(si.quantity_purchased), 0) AS qty, GROUP_CONCAT(DISTINCT s.employee_id) AS cashiers FROM {sales} s JOIN {sales_items} si ON si.sale_id = s.sale_id'
                . ' WHERE si.item_id = :item AND s.sale_status = 0 AND s.sale_time >= :down AND s.sale_time < :up AND si.item_unit_price = :low',
                ['item' => $item, 'down' => $down['at'], 'up' => (string) $change['at'], 'low' => $down['low']]
            );
            $rows[] = ['item_id' => $item, 'item' => (string) ($this->db->value('SELECT name FROM {items} WHERE item_id = :id', ['id' => $item]) ?? '#' . $item),
                'lowered_at' => $down['at'], 'lowered_by' => $this->name($down['by']), 'raised_at' => (string) $change['at'], 'raised_by' => $this->name((int) $change['person_id']),
                'was' => $down['was'], 'low' => $down['low'], 'lines' => (int) $sold['lines'], 'qty' => (int) $sold['qty'],
                'cashiers' => implode(', ', array_map(fn (string $id): string => $this->name((int) $id), array_filter(explode(',', (string) $sold['cashiers']))))];
        }
        usort($rows, static fn (array $a, array $b): int => $b['lines'] <=> $a['lines'] ?: strcmp($b['lowered_at'], $a['lowered_at']));

        return ['rows' => array_slice($rows, 0, self::LIMIT), 'total' => count($rows)];
    }

    /**
     * Stock taken off by hand (Update stock, an item's quantity, an import), not by a sale or a receiving: the shrink a
     * count can hide. Its value at the item's cost; marked when no reason was written.
     * @return array{rows: list<array>, total: int, value: int, by_person: array<int, int>, value_by_person: array<int, int>}
     */
    public function stock_adjustments(): array
    {
        $where = 'inv.trans_date >= :from AND inv.trans_date < :to AND inv.trans_inventory < 0 AND ' . self::MANUAL_STOCK . ($this->location !== null ? ' AND inv.trans_location = :loc' : '') . $this->by('inv.trans_user');
        $by_person = [];
        $value_by_person = [];
        $value = 0;
        $total = 0;
        foreach ($this->db->select("SELECT inv.trans_user, COUNT(*) AS n, SUM(-inv.trans_inventory * COALESCE(i.cost_price, 0) / 1000.0) AS value FROM {inventory} inv LEFT JOIN {items} i ON i.item_id = inv.trans_items WHERE $where GROUP BY inv.trans_user", $this->range()) as $row) {
            $by_person[(int) $row['trans_user']] = (int) $row['n'];
            $value_by_person[(int) $row['trans_user']] = (int) round((float) $row['value']);
            $value += (int) round((float) $row['value']);
            $total += (int) $row['n'];
        }
        $rows = $this->db->select(
            "SELECT inv.trans_id, inv.trans_date, inv.trans_user, inv.trans_items, COALESCE(NULLIF(i.name, ''), '#' || inv.trans_items) AS item, inv.trans_location, inv.trans_comment,"
            . " -inv.trans_inventory AS qty, -inv.trans_inventory * COALESCE(i.cost_price, 0) / 1000.0 AS value FROM {inventory} inv LEFT JOIN {items} i ON i.item_id = inv.trans_items"
            . " WHERE $where ORDER BY value DESC, inv.trans_date DESC LIMIT " . self::LIMIT,
            $this->range()
        );
        foreach ($rows as &$row) {
            $row['value'] = (int) round((float) $row['value']);
            $row['who'] = $this->name((int) $row['trans_user']);
            $row['no_reason'] = trim((string) $row['trans_comment']) === '';
        }

        return ['rows' => $rows, 'total' => $total, 'value' => $value, 'by_person' => $by_person, 'value_by_person' => $value_by_person];
    }

    /**
     * Cash count shifts over or short (radiance-pos's counts, #110: what was counted against what the shift should
     * hold; cash-ups from before #110 have no expected amount): each person's run of shorts, overs, and shifts counted to the
     * centavo every time; the shifts SHIFT_MIN or more off listed.
     * @return array{rows: list<array>, people: list<array>}
     */
    public function cash_shifts(): array
    {
        if (!$this->has_table('rpos_cash_counts')) {
            return ['rows' => [], 'people' => []];
        }
        // what the drawer should have held is worked out as Cash count does it (Cashup_store::closing: the shift's own
        // times and branch, #110 / #165); the cash counted is the count by bill and coin, else the closed cash typed.
        // (It compared the count with closed_amount_cash, which a shift's closing sets to the count itself: every
        // shift looked exact; found seeding the demo, #164.)
        $store = new Cashup_store($this->db);
        $with_time = \Radiance\AppConfig::enabled('date_or_time_format');
        $shifts = $this->db->select(
            'SELECT c.*, COALESCE(cc.employee_id, c.close_employee_id) AS employee_id, COALESCE(cc.counted, c.closed_amount_cash) AS counted'
            . ' FROM {cash_up} c LEFT JOIN {rpos_cash_counts} cc ON cc.cashup_id = c.cashup_id WHERE c.deleted = 0 AND c.close_date >= :from AND c.close_date < :to'
            . ' AND (cc.cashup_id IS NOT NULL OR EXISTS (SELECT 1 FROM {rpos_cash_shifts} s WHERE s.cashup_id = c.cashup_id AND s.closed_at <> \'\'))'
            . $this->by('COALESCE(cc.employee_id, c.close_employee_id)') . ' ORDER BY c.close_date',
            ['from' => $this->from, 'to' => $this->to] + ($this->person !== null ? ['person' => $this->person] : [])
        );
        $people = [];
        $rows = [];
        foreach ($shifts as $shift) {
            $shift['expected'] = (int) $store->closing($shift, (string) $shift['close_date'], $with_time)['closed_amount_cash'];
            $shift['diff'] = (int) $shift['counted'] - $shift['expected'];
            $who = (int) $shift['employee_id'];
            $diff = (int) $shift['diff'];
            $p = $people[$who] ?? ['person_id' => $who, 'who' => $this->name($who), 'shifts' => 0, 'short' => 0, 'over' => 0, 'exact' => 0, 'net' => 0, 'run' => 0, 'longest_run' => 0];
            $p['shifts']++;
            $p['net'] += $diff;
            $p[$diff < 0 ? 'short' : ($diff > 0 ? 'over' : 'exact')]++;
            $p['run'] = $diff < 0 ? $p['run'] + 1 : 0;
            $p['longest_run'] = max($p['longest_run'], $p['run']);
            $people[$who] = $p;
            if (abs($diff) >= self::SHIFT_MIN) {
                $rows[] = $shift + ['who' => $p['who']];
            }
        }
        usort($rows, static fn (array $a, array $b): int => (int) $a['diff'] <=> (int) $b['diff']);

        return ['rows' => array_slice($rows, 0, self::LIMIT), 'people' => array_values($people)];
    }

    /**
     * Off-hours: sales in an hour of the day when the shop hardly ever sells (under OFF_HOURS_SHARE of its sales),
     * by cashier.
     * @return array{rows: list<array>, total: int, hours: list<int>, by_person: array<int, int>}
     */
    public function off_hours(): array
    {
        $hist = [];
        $all = 0;
        // the shop's hours are everyone's sales; only the sales listed are one person's
        foreach ($this->db->select("SELECT CAST(strftime('%H', s.sale_time) AS INTEGER) AS h, COUNT(*) AS n FROM {sales} s WHERE s.sale_status = 0 AND s.sale_type IN (0, 1) AND s.sale_time >= :from AND s.sale_time < :to" . $this->sale_at() . ' GROUP BY h', array_diff_key($this->range(), ['person' => 1])) as $row) {
            $hist[(int) $row['h']] = (int) $row['n'];
            $all += (int) $row['n'];
        }
        if ($all < 100) {
            return ['rows' => [], 'total' => 0, 'hours' => [], 'by_person' => []];
        }
        $hours = array_keys(array_filter($hist, static fn (int $n): bool => $n / $all < self::OFF_HOURS_SHARE));
        if ($hours === []) {
            return ['rows' => [], 'total' => 0, 'hours' => [], 'by_person' => []];
        }
        $in = implode(', ', array_map('intval', $hours));
        $rows = $this->db->select(
            'SELECT s.sale_id, s.sale_time, s.employee_id, (SELECT SUM(' . self::LINE_NET . ') FROM {sales_items} si WHERE si.sale_id = s.sale_id) AS amount FROM {sales} s'
            . " WHERE s.sale_status = 0 AND s.sale_type IN (0, 1) AND s.sale_time >= :from AND s.sale_time < :to AND CAST(strftime('%H', s.sale_time) AS INTEGER) IN ($in)" . $this->sale_at() . $this->by('s.employee_id')
            . ' ORDER BY s.sale_time DESC',
            $this->range()
        );
        $by_person = [];
        foreach ($rows as $row) {
            $by_person[(int) $row['employee_id']] = ($by_person[(int) $row['employee_id']] ?? 0) + 1;
        }
        $rows = array_slice($rows, 0, self::LIMIT);
        foreach ($rows as &$row) {
            $row['amount'] = (int) round((float) $row['amount']);
            $row['who'] = $this->name((int) $row['employee_id']);
        }

        return ['rows' => $rows, 'total' => array_sum($by_person), 'hours' => $hours, 'by_person' => $by_person];
    }

    /**
     * Temporary items (typed in at the register, item_type 3): a price nobody set in Items. Their lines, largest first.
     * @return array{rows: list<array>, total: int, amount: int, by_person: array<int, int>, amount_by_person: array<int, int>}
     */
    public function temporary_items(): array
    {
        $where = 's.sale_status = 0 AND s.sale_type IN (0, 1) AND s.sale_time >= :from AND s.sale_time < :to AND i.item_type = 3' . ($this->location !== null ? ' AND si.item_location = :loc' : '') . $this->by('s.employee_id');
        $by_person = [];
        $amount_by_person = [];
        $amount = 0;
        $total = 0;
        foreach ($this->db->select('SELECT s.employee_id, COUNT(*) AS n, SUM(' . self::LINE_NET . ") AS amount FROM {sales} s JOIN {sales_items} si ON si.sale_id = s.sale_id JOIN {items} i ON i.item_id = si.item_id WHERE $where GROUP BY s.employee_id", $this->range()) as $row) {
            $by_person[(int) $row['employee_id']] = (int) $row['n'];
            $amount_by_person[(int) $row['employee_id']] = (int) round((float) $row['amount']);
            $amount += (int) round((float) $row['amount']);
            $total += (int) $row['n'];
        }
        $rows = $this->db->select(
            "SELECT s.sale_id, s.sale_time, s.employee_id, COALESCE(NULLIF(si.description, ''), i.name) AS item, si.quantity_purchased AS qty, si.item_unit_price AS price, " . self::LINE_NET . ' AS amount'
            . " FROM {sales} s JOIN {sales_items} si ON si.sale_id = s.sale_id JOIN {items} i ON i.item_id = si.item_id WHERE $where ORDER BY amount DESC LIMIT " . self::LIMIT,
            $this->range()
        );
        foreach ($rows as &$row) {
            $row['amount'] = (int) round((float) $row['amount']);
            $row['who'] = $this->name((int) $row['employee_id']);
        }

        return ['rows' => $rows, 'total' => $total, 'amount' => $amount, 'by_person' => $by_person, 'amount_by_person' => $amount_by_person];
    }

    /**
     * Suspended sales never finished (held more than a day): their goods may have left without being paid for.
     * @return array{rows: list<array>, total: int, by_person: array<int, int>}
     */
    public function suspended(): array
    {
        $rows = $this->db->select(
            'SELECT s.sale_id, s.sale_time, s.employee_id, (SELECT SUM(' . self::LINE_NET . ') FROM {sales_items} si WHERE si.sale_id = s.sale_id) AS amount, s.comment FROM {sales} s'
            . " WHERE s.sale_status = 1 AND s.sale_time >= :from AND s.sale_time < :to AND s.sale_time < datetime('now', 'localtime', '-1 day')" . $this->sale_at() . $this->by('s.employee_id')
            . ' ORDER BY s.sale_time DESC',
            $this->range()
        );
        $by_person = [];
        foreach ($rows as $row) {
            $by_person[(int) $row['employee_id']] = ($by_person[(int) $row['employee_id']] ?? 0) + 1;
        }
        $rows = array_slice($rows, 0, self::LIMIT);
        foreach ($rows as &$row) {
            $row['amount'] = (int) round((float) $row['amount']);
            $row['who'] = $this->name((int) $row['employee_id']);
        }

        return ['rows' => $rows, 'total' => array_sum($by_person), 'by_person' => $by_person];
    }

    /**
     * The activity log's sensitive rows (since #97): deletions, people and their permissions, settings, corrections.
     * @return array{rows: list<array>, total: int}
     */
    public function sensitive(): array
    {
        if (!$this->has_table('rpos_activity')) {
            return ['rows' => [], 'total' => 0];
        }
        $in = implode(', ', array_map(static fn (string $a): string => "'" . $a . "'", self::SENSITIVE));
        $params = ['from' => $this->from, 'to' => $this->to] + ($this->person !== null ? ['person' => $this->person] : []);
        $mine = $this->by('person_id');
        $total = (int) $this->db->value("SELECT COUNT(*) FROM {rpos_activity} WHERE action IN ($in) AND at >= :from AND at < :to$mine", $params);
        $rows = $this->db->select("SELECT activity_id, at, person_id, action, summary FROM {rpos_activity} WHERE action IN ($in) AND at >= :from AND at < :to$mine ORDER BY at DESC LIMIT " . self::LIMIT, $params);
        foreach ($rows as &$row) {
            $row['who'] = $this->name((int) $row['person_id']);
        }

        return ['rows' => $rows, 'total' => $total];
    }

    // ================================================================================================ the scorecard

    /**
     * Each cashier's rates against the shop's median (the people with sales in the range):
     * sales, net amount; voids and returns per 100 sales; manual discounts per 100 (not the 20% SC/PWD); the SC/PWD
     * share; the cash share; below-cost lines; temporary items' share; hand-made stock cuts (value); split receiving days;
     * cash shifts short. A cell is marked when it stands out (see the class).
     * @return array{rows: list<array>, medians: array<string, float>}
     */
    public function scorecard(): array
    {
        $buyers = $this->has_table('rpos_discount_buyers') ? 'EXISTS (SELECT 1 FROM {rpos_discount_buyers} b WHERE b.sale_id = s.sale_id)' : '0';
        $people = [];
        foreach ($this->db->select(
            'SELECT s.employee_id, COUNT(*) AS sales, SUM((SELECT SUM(' . self::LINE_NET . ') FROM {sales_items} si WHERE si.sale_id = s.sale_id)) AS amount,'
            . ' SUM(EXISTS (SELECT 1 FROM {sales_items} si WHERE si.sale_id = s.sale_id AND si.discount > 0 AND NOT (si.discount_type = 0 AND si.discount = ' . self::SC_RATE . ")) AND NOT $buyers) AS discounted,"
            . " SUM($buyers OR EXISTS (SELECT 1 FROM {sales_items} si WHERE si.sale_id = s.sale_id AND si.discount_type = 0 AND si.discount = " . self::SC_RATE . ')) AS scpwd'
            . ' FROM {sales} s WHERE s.sale_status = 0 AND s.sale_type IN (0, 1) AND s.sale_time >= :from AND s.sale_time < :to' . $this->sale_at() . $this->by('s.employee_id') . ' GROUP BY s.employee_id',
            $this->range()
        ) as $row) {
            $people[(int) $row['employee_id']] = ['person_id' => (int) $row['employee_id'], 'who' => $this->name((int) $row['employee_id']), 'sales' => (int) $row['sales'],
                'amount' => (int) round((float) $row['amount']), 'discounted' => (int) $row['discounted'], 'scpwd' => (int) $row['scpwd']];
        }
        $cash = [];
        foreach ($this->db->select(
            "SELECT s.employee_id, SUM(CASE WHEN p.payment_type = 'Cash' THEN p.payment_amount ELSE 0 END) AS cash, SUM(p.payment_amount) AS paid FROM {sales} s JOIN {sales_payments} p ON p.sale_id = s.sale_id"
            . ' WHERE s.sale_status = 0 AND s.sale_type IN (0, 1) AND s.sale_time >= :from AND s.sale_time < :to' . $this->sale_at() . $this->by('s.employee_id') . ' GROUP BY s.employee_id',
            $this->range()
        ) as $row) {
            $cash[(int) $row['employee_id']] = (float) $row['paid'] > 0 ? 100 * (float) $row['cash'] / (float) $row['paid'] : null;
        }
        $voids = $this->voids()['by_person'];
        $returns = $this->returns()['by_person'];
        $below = $this->below_cost()['by_person'];
        $temp = $this->temporary_items()['amount_by_person'];
        $stock = $this->stock_adjustments()['value_by_person'];
        $split = $this->split_receivings()['by_person'];
        $late = $this->late_receivings();
        $late_rate = $late['rate_by_person'];
        $late_n = $late['by_person'];
        $short = [];
        foreach ($this->cash_shifts()['people'] as $p) {
            $short[$p['person_id']] = $p['short'];
        }
        $rows = [];
        foreach ($people as $id => $p) {
            $per100 = static fn (int $n): float => $p['sales'] > 0 ? round(100 * $n / $p['sales'], 1) : 0.0;
            $rows[] = $p + [
                'voids' => $voids[$id] ?? 0, 'voids_rate' => $per100($voids[$id] ?? 0),
                'returns' => $returns[$id] ?? 0, 'returns_rate' => $per100($returns[$id] ?? 0),
                'discounted_rate' => $per100($p['discounted']), 'scpwd_rate' => $per100($p['scpwd']),
                'cash_rate' => isset($cash[$id]) ? round($cash[$id], 1) : null,
                'below' => $below[$id] ?? 0, 'temp_rate' => $p['amount'] > 0 ? round(100 * ($temp[$id] ?? 0) / $p['amount'], 1) : 0.0,
                'stock_value' => $stock[$id] ?? 0, 'split_days' => $split[$id] ?? 0, 'short' => $short[$id] ?? 0,
                'late' => $late_n[$id] ?? 0, 'late_rate' => $late_rate[$id] ?? null,
            ];
        }
        // the people who cut stock or received but did not sell in the range: on the card too
        foreach ([$stock, $split, $late_n] as $extra) {
            foreach ($extra as $id => $n) {
                if (!isset($people[$id]) && $n > 0) {
                    $rows[] = ['person_id' => $id, 'who' => $this->name($id), 'sales' => 0, 'amount' => 0, 'discounted' => 0, 'scpwd' => 0, 'voids' => 0, 'voids_rate' => 0.0,
                        'returns' => 0, 'returns_rate' => 0.0, 'discounted_rate' => 0.0, 'scpwd_rate' => 0.0, 'cash_rate' => null, 'below' => 0, 'temp_rate' => 0.0,
                        'stock_value' => $stock[$id] ?? 0, 'split_days' => $split[$id] ?? 0, 'short' => $short[$id] ?? 0, 'late' => $late_n[$id] ?? 0, 'late_rate' => $late_rate[$id] ?? null];
                    $people[$id] = true;
                }
            }
        }
        // every active person of the shop is on the card (owner, 2026-10-28: "why can't i see the inventory admin from
        // jvm": on a short range a person with no records was nowhere); never super, nor someone else's records filter
        if ($this->person === null) {
            $support = \Radiance\Support::person_id($this->db);
            foreach ($this->db->select('SELECT person_id FROM {employees} WHERE deleted = 0') as $e) {
                $id = (int) $e['person_id'];
                if (!isset($people[$id]) && $id !== $support) {
                    $rows[] = ['person_id' => $id, 'who' => $this->name($id), 'sales' => 0, 'amount' => 0, 'discounted' => 0, 'scpwd' => 0, 'voids' => 0, 'voids_rate' => 0.0,
                        'returns' => 0, 'returns_rate' => 0.0, 'discounted_rate' => 0.0, 'scpwd_rate' => 0.0, 'cash_rate' => null, 'below' => 0, 'temp_rate' => 0.0,
                        'stock_value' => 0, 'split_days' => 0, 'short' => $short[$id] ?? 0, 'late' => 0, 'late_rate' => null, 'idle' => true];
                    $people[$id] = true;
                }
            }
        }
        $medians = [];
        $counted = array_values(array_filter($rows, static fn (array $r): bool => $r['sales'] >= self::MIN_SALES));
        foreach (['voids_rate', 'returns_rate', 'discounted_rate', 'scpwd_rate', 'cash_rate', 'temp_rate'] as $key) {
            $medians[$key] = self::median(array_values(array_filter(array_column($counted, $key), static fn ($v): bool => $v !== null)));
        }
        $events = ['voids_rate' => 'voids', 'returns_rate' => 'returns', 'discounted_rate' => 'discounted', 'scpwd_rate' => 'scpwd'];
        // late stock-in: against the receivers' median (people with BURST_MIN receiving lines or more)
        $receivers = array_values(array_filter($late['people'], static fn (array $p): bool => $p['lines'] >= self::BURST_MIN));
        $medians['late_rate'] = self::median(array_column($receivers, 'share'));
        foreach ($rows as &$row) {
            $row['marks'] = [];
            if ($row['sales'] >= self::MIN_SALES && count($counted) >= 2) {
                foreach ($events as $key => $count) {
                    if ($row[$count] >= self::MIN_EVENTS && $row[$key] > 0 && $row[$key] >= self::RATIO * max($medians[$key], 0.1)) {
                        $row['marks'][] = $key;
                    }
                }
                if ($row['temp_rate'] > 0 && $row['temp_rate'] >= self::RATIO * max($medians['temp_rate'], 0.1)) {
                    $row['marks'][] = 'temp_rate';
                }
                if ($row['cash_rate'] !== null && $medians['cash_rate'] > 0 && $row['cash_rate'] <= $medians['cash_rate'] / self::RATIO) {
                    $row['marks'][] = 'cash_rate';
                }
            }
            if ($row['late_rate'] !== null && $row['late'] >= self::MIN_EVENTS && count($receivers) >= 2 && $row['late_rate'] >= self::RATIO * max($medians['late_rate'], 1.0)) {
                $row['marks'][] = 'late_rate';
            }
            foreach (['below' => self::MIN_EVENTS, 'split_days' => 1, 'short' => self::MIN_EVENTS] as $key => $min) {
                if ($row[$key] >= $min) {
                    $row['marks'][] = $key;
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => count($b['marks']) <=> count($a['marks']) ?: $b['sales'] <=> $a['sales']);

        return ['rows' => $rows, 'medians' => $medians];
    }

    // ================================================================================================ the story

    /** a month with stock cut by hand this many times the usual month's value, and at least this much, is told */
    public const SPIKE_RATIO = 2.0;
    public const SPIKE_MIN = 500000;
    /** a person's month of receiving is told at this many receivings with this share of one item each */
    public const BURST_MIN = 20;
    public const BURST_SINGLE = 0.6;
    /** stock cut by others within LINKED_DAYS after a person received those very items is told from this much */
    public const LINKED_MIN = 500000;
    public const LINKED_DAYS = 90;

    /**
     * The story (#135; owner, 2026-10-28: "sa RCA Pipeline gawen itong parang kwento."): what the records show, in order:
     * the overview; month by month, a person who starts receiving, a month of receivings of one item each (and the
     * busiest day), a month when stock was cut by hand far more than usual (by whom, the largest items, the reasons
     * written); then the people: a receiver whose received items were later cut by others, no supplier on their
     * receivings, and each person the scorecard marks; and what to check next. Events, not sentences: the page words
     * them in its language (views/story.php).
     * @return array{overview: array<string, mixed>, months: array<string, list<array>>, people: list<array>, next: list<array>}
     */
    public function story(): array
    {
        $overview = $this->db->row(
            'SELECT COUNT(*) AS sales, MIN(s.sale_time) AS first_at, MAX(s.sale_time) AS last_at, COUNT(DISTINCT s.employee_id) AS people FROM {sales} s'
            . ' WHERE s.sale_status = 0 AND s.sale_type IN (0, 1) AND s.sale_time >= :from AND s.sale_time < :to' . $this->sale_at() . $this->by('s.employee_id'),
            $this->range()
        ) ?? ['sales' => 0, 'first_at' => null, 'last_at' => null, 'people' => 0];
        $months = [];
        $people = [];
        $next = [];
        $loc = $this->location !== null ? ' AND ri.item_location = :loc' : '';
        // Radiance support (super, core/Support) is Radiance's, not one of the shop's people: never in the story
        $support = \Radiance\Support::person_id($this->db);

        // receiving, by person and month
        $receivers = [];
        foreach ($this->db->select(
            'WITH r AS (SELECT rc.receiving_id, rc.employee_id, rc.supplier_id, rc.receiving_time, COUNT(*) AS lines FROM {receivings} rc JOIN {receivings_items} ri ON ri.receiving_id = rc.receiving_id'
            . " WHERE rc.receiving_time >= :from AND rc.receiving_time < :to$loc" . $this->by('rc.employee_id') . ' GROUP BY rc.receiving_id)'
            . " SELECT strftime('%Y-%m', receiving_time) AS m, employee_id, COUNT(*) AS n, SUM(lines = 1) AS single, SUM(COALESCE(supplier_id, 0) = 0) AS no_supplier FROM r GROUP BY m, employee_id ORDER BY m",
            $this->range()
        ) as $row) {
            $who = (int) $row['employee_id'];
            $shop_receivings = ($shop_receivings ?? 0) + (int) $row['n'];
            $shop_no_supplier = ($shop_no_supplier ?? 0) + (int) $row['no_supplier'];
            if ($who === $support) {
                continue;
            }
            $r = $receivers[$who] ?? ['person_id' => $who, 'who' => $this->name($who), 'n' => 0, 'no_supplier' => 0, 'first' => (string) $row['m'], 'months' => 0];
            $r['months']++;
            if ($r['n'] === 0) {
                $months[(string) $row['m']][] = ['kind' => 'receiving_start', 'who' => $r['who']];
            }
            $r['n'] += (int) $row['n'];
            $r['no_supplier'] += (int) $row['no_supplier'];
            $receivers[$who] = $r;
            if ((int) $row['n'] >= self::BURST_MIN && (int) $row['single'] >= self::BURST_SINGLE * (int) $row['n']) {
                $day = $this->db->row(
                    "SELECT date(rc.receiving_time) AS day, COUNT(*) AS n FROM {receivings} rc WHERE rc.employee_id = :who AND strftime('%Y-%m', rc.receiving_time) = :m GROUP BY day ORDER BY n DESC, day LIMIT 1",
                    ['who' => $who, 'm' => (string) $row['m']]
                );
                $months[(string) $row['m']][] = ['kind' => 'receiving_single', 'who' => $r['who'], 'n' => (int) $row['n'], 'single' => (int) $row['single'],
                    'day_n' => (int) ($day['n'] ?? 0), 'day' => (string) ($day['day'] ?? '')];
            }
        }

        // stock cut by hand, by month: the months far above the usual one
        $manual = 'inv.trans_inventory < 0 AND ' . self::MANUAL_STOCK . ' AND inv.trans_date >= :from AND inv.trans_date < :to' . ($this->location !== null ? ' AND inv.trans_location = :loc' : '') . $this->by('inv.trans_user');
        $cut = [];
        foreach ($this->db->select("SELECT strftime('%Y-%m', inv.trans_date) AS m, inv.trans_user, COUNT(*) AS n, SUM(-inv.trans_inventory * COALESCE(i.cost_price, 0) / 1000.0) AS v FROM {inventory} inv LEFT JOIN {items} i ON i.item_id = inv.trans_items WHERE $manual GROUP BY m, inv.trans_user", $this->range()) as $row) {
            $m = (string) $row['m'];
            $cut[$m] ??= ['n' => 0, 'v' => 0.0, 'by' => []];
            $cut[$m]['n'] += (int) $row['n'];
            $cut[$m]['v'] += (float) $row['v'];
            $cut[$m]['by'][(int) $row['trans_user']] = (float) $row['v'];
        }
        $usual = self::median(array_map(static fn (array $c): float => $c['v'], array_values($cut)));
        $spikes = [];
        foreach ($cut as $m => $c) {
            if ($c['v'] < self::SPIKE_MIN || $c['v'] < self::SPIKE_RATIO * $usual) {
                continue;
            }
            unset($c['by'][$support]);
            arsort($c['by']);
            $top = (int) array_key_first($c['by']);
            $params = ['m' => $m] + array_diff_key($this->range(), ['from' => 1, 'to' => 1]);
            $where = "inv.trans_inventory < 0 AND " . self::MANUAL_STOCK . " AND strftime('%Y-%m', inv.trans_date) = :m" . ($this->location !== null ? ' AND inv.trans_location = :loc' : '') . $this->by('inv.trans_user');
            $items = array_column($this->db->select("SELECT COALESCE(NULLIF(i.name, ''), '#' || inv.trans_items) AS item, SUM(-inv.trans_inventory * COALESCE(i.cost_price, 0) / 1000.0) AS v FROM {inventory} inv LEFT JOIN {items} i ON i.item_id = inv.trans_items WHERE $where GROUP BY inv.trans_items ORDER BY v DESC LIMIT 3", $params), 'item');
            $reasons = array_column($this->db->select("SELECT TRIM(inv.trans_comment) AS c, COUNT(*) AS n FROM {inventory} inv WHERE $where AND TRIM(inv.trans_comment) <> '' GROUP BY c ORDER BY n DESC LIMIT 3", $params), 'c');
            $months[$m][] = ['kind' => 'cut_spike', 'n' => $c['n'], 'value' => (int) round($c['v']), 'usual' => (int) round($usual), 'who' => $this->name($top), 'items' => $items, 'reasons' => $reasons];
            $spikes[] = $items;
        }
        ksort($months);

        // the people: a receiver's received items cut later by others; no supplier on their receivings
        foreach ($receivers as $who => $r) {
            if ($r['n'] < self::BURST_MIN) {
                continue;
            }
            // only a cut within LINKED_DAYS of this person receiving that very item: a shop's opening stock, received by one
            // person years ago, links nothing
            $linked = $this->db->row(
                'SELECT (SELECT COUNT(DISTINCT ri.item_id) FROM {receivings} rc JOIN {receivings_items} ri ON ri.receiving_id = rc.receiving_id'
                . " WHERE rc.employee_id = :who AND rc.receiving_time >= :from AND rc.receiving_time < :to$loc) AS items,"
                . ' COUNT(DISTINCT inv.trans_items) AS cut_items, SUM(-inv.trans_inventory * COALESCE(i.cost_price, 0) / 1000.0) AS v'
                . ' FROM {inventory} inv LEFT JOIN {items} i ON i.item_id = inv.trans_items'
                . ' WHERE inv.trans_inventory < 0 AND ' . self::MANUAL_STOCK . ' AND inv.trans_user <> :who AND inv.trans_date >= :from AND inv.trans_date < :to'
                . ' AND EXISTS (SELECT 1 FROM {receivings} rc JOIN {receivings_items} ri ON ri.receiving_id = rc.receiving_id WHERE rc.employee_id = :who AND ri.item_id = inv.trans_items'
                . " AND rc.receiving_time < inv.trans_date AND rc.receiving_time >= datetime(inv.trans_date, '-" . self::LINKED_DAYS . " days')$loc)",
                ['who' => $who, 'from' => $this->from, 'to' => $this->to] + ($this->location !== null ? ['loc' => $this->location] : [])
            );
            if ($linked !== null && (float) $linked['v'] >= self::LINKED_MIN) {
                $people[] = ['kind' => 'received_then_cut', 'who' => $r['who'], 'value' => (int) round((float) $linked['v']), 'cut_items' => (int) $linked['cut_items'], 'items' => (int) $linked['items']];
                $next[] = ['kind' => 'next_receipts', 'who' => $r['who']];
            }
            if ($r['no_supplier'] >= 0.9 * $r['n'] && ($shop_no_supplier ?? 0) < 0.5 * ($shop_receivings ?? 0)) {
                $people[] = ['kind' => 'receiving_no_supplier', 'who' => $r['who'], 'no_supplier' => $r['no_supplier'], 'n' => $r['n']];
            }
        }
        if (($shop_receivings ?? 0) >= self::BURST_MIN && ($shop_no_supplier ?? 0) >= 0.9 * $shop_receivings) {
            // the shop's own way: almost no receiving names its supplier, so no one stands out by it
            array_unshift($people, ['kind' => 'shop_no_supplier', 'no_supplier' => $shop_no_supplier, 'n' => $shop_receivings]);
            $next[] = ['kind' => 'next_suppliers'];
        }

        // the people the scorecard marks, in plain words
        $card = $this->scorecard();
        foreach ($card['rows'] as $row) {
            if ((int) $row['person_id'] === $support) {
                continue;
            }
            foreach ($row['marks'] as $mark) {
                if (in_array($mark, ['voids_rate', 'returns_rate', 'discounted_rate', 'scpwd_rate', 'temp_rate'], true)) {
                    $people[] = ['kind' => 'rate', 'mark' => $mark, 'who' => $row['who'], 'rate' => (float) $row[$mark], 'usual' => (float) $card['medians'][$mark]];
                } elseif ($mark === 'cash_rate') {
                    $people[] = ['kind' => 'cash_low', 'who' => $row['who'], 'rate' => (float) $row['cash_rate'], 'usual' => (float) $card['medians']['cash_rate']];
                } elseif ($mark === 'below') {
                    $people[] = ['kind' => 'below', 'who' => $row['who'], 'n' => (int) $row['below']];
                } elseif ($mark === 'short') {
                    $people[] = ['kind' => 'short', 'who' => $row['who'], 'n' => (int) $row['short']];
                }
            }
        }
        foreach ($this->late_receivings()['people'] as $p) {
            if ($p['person_id'] !== $support && $p['late'] >= self::MIN_EVENTS && $p['share'] >= 10) {
                $people[] = ['kind' => 'late_stockin', 'who' => $p['who'], 'late' => $p['late'], 'lines' => $p['lines'], 'share' => $p['share'], 'median' => $p['median'],
                    'p75' => $p['p75'], 'longest' => $p['longest'], 'units' => $p['units'], 'value' => $p['value']];
            }
        }
        // per month of their receiving: a person who received for years has more gaps than one who received for months
        foreach ($this->selling_gaps()['by_receiver'] as $who => $g) {
            if ($who !== $support && $g['n'] >= self::MIN_EVENTS) {
                $months_n = max(1, (int) ($receivers[$who]['months'] ?? 1));
                $people[] = ['kind' => 'gaps', 'who' => $this->name($who), 'n' => $g['n'], 'value' => $g['value'], 'months' => $months_n, 'per_month' => round($g['n'] / $months_n, 1)];
            }
        }
        $returns = $this->returns();
        $unsold = [];
        foreach ($returns['rows'] as $row) {
            if (!empty($row['unsold'])) {
                $unsold[$row['who']] = ($unsold[$row['who']] ?? 0) + 1;
            }
        }
        foreach ($unsold as $who => $n) {
            if ($n >= self::MIN_EVENTS) {
                $people[] = ['kind' => 'returns_unsold', 'who' => $who, 'n' => $n];
            }
        }
        foreach ($this->cash_shifts()['people'] as $p) {
            if ($p['longest_run'] >= self::MIN_EVENTS) {
                $people[] = ['kind' => 'short_run', 'who' => $p['who'], 'run' => $p['longest_run'], 'short' => $p['short'], 'shifts' => $p['shifts']];
            }
        }
        $ids = $this->scpwd_ids();
        $many = count(array_filter($ids['rows'], static fn (array $r): bool => in_array('names', $r['marks'], true)));
        if ($many > 0) {
            $people[] = ['kind' => 'scpwd_names', 'n' => $many];
        }
        $held = $this->suspended();
        if ($held['total'] >= 10) {
            $people[] = ['kind' => 'suspended', 'n' => $held['total'], 'value' => array_sum(array_column($held['rows'], 'amount'))];
        }

        // what to check next
        // the latest months' items first: what is on the shelf today
        $recount = array_values(array_unique(array_merge(...($spikes !== [] ? array_reverse($spikes) : [[]]))));
        if ($recount !== []) {
            $next[] = ['kind' => 'next_recount', 'items' => array_slice($recount, 0, 6)];
        }
        $stock = $this->stock_adjustments();
        $no_reason = (int) $this->db->value('SELECT COUNT(*) FROM {inventory} inv WHERE ' . $manual . " AND TRIM(inv.trans_comment) = ''", $this->range());
        if ($stock['total'] > 0 && $no_reason >= 0.25 * $stock['total']) {
            $next[] = ['kind' => 'next_reasons', 'n' => $no_reason, 'total' => $stock['total']];
        }
        if ($people !== []) {
            $next[] = ['kind' => 'next_talk'];
        }

        return ['overview' => $overview, 'months' => $months, 'people' => $people, 'next' => $next];
    }

    /** @param list<int|float> $values */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values);
        $n = count($values);

        return (float) ($n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
    }
}
