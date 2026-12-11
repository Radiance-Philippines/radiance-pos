<?php
require_once __DIR__ . '/lib/Investigation_checks.php';
require_once __DIR__ . '/lib/Investigation_explain.php';
require_once dirname(__DIR__) . '/activity_log/lib/Activity_list.php';

use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Money;

/**
 * Investigation (RCA) (#131; owner, 2026-10-27: "when signed in as system user / super add a nav for RCA /
 * Investigation. this check suspicious activities of cashiers and suspicious sales ... pls check historically"):
 *
 *   GET investigation                    the page: the range (the shop's whole history by default) and the branch, then
 *                                        the story, each person against the shop and every check as steps, one at a
 *                                        time with Back / Next (#185), each drawn when it is shown
 *   GET investigation/section/<check>    one of them (Investigation_checks), as the page's part; "story" (#135): the
 *                                        records told in order, in plain words, with what to check next
 *
 * Radiance support's own session only (core/Support; on the menu only there): anyone else, and Radiance support while
 * it views the shop as an employee (#130), gets 404. Read only: nothing here writes.
 */
class Investigation extends Trongate
{
    public const RANGES = ['all', 'd30', 'd90', 'year', 'custom'];

    /** each check's columns: [language key after rpos_investigation_col_, field, how it is shown] */
    private const COLUMNS = [
        'below_cost' => [['when', 'sale_time', 'date'], ['sale', 'sale_id', 'sale'], ['person', 'who', 'text'], ['item', 'item', 'text'], ['qty', 'qty', 'qty'], ['price', 'price', 'money'], ['net', 'net', 'money'], ['cost', 'cost', 'money'], ['loss', 'loss', 'money']],
        'split_receivings' => [['when', 'day', 'day'], ['person', 'who', 'text'], ['supplier', 'supplier', 'text'], ['receiving', 'ids', 'receivings'], ['items', 'items', 'text'], ['sitting', 'sitting', 'sitting'], ['cost', 'cost', 'money']],
        'late_receivings' => [['when', 'trans_date', 'date'], ['receiving', 'receiving_id', 'receivings'], ['person', 'who', 'text'], ['item', 'item', 'text'], ['qty', 'qty', 'qty'], ['sold_first', 'units', 'qty'], ['value', 'value', 'money'], ['days_late', 'days', 'int']],
        'unpapered_receivings' => [['month', 'm', 'month'], ['person', 'who', 'text'], ['receivings_n', 'n', 'int'], ['no_supplier', 'no_supplier', 'int'], ['no_reference', 'no_reference', 'int']],
        'supplier_papers' => [['paper_date', 'day', 'day'], ['supplier', 'supplier', 'text'], ['dr_number', 'reference', 'text'], ['amount', 'amount', 'money'], ['filed_by', 'who', 'text'], ['paper', 'paper_id', 'paper']],
        'dr_lines' => [['dr_date', 'dr_date', 'day'], ['dr_number', 'dr_no', 'text'], ['supplier', 'supplier', 'text'], ['item', 'item', 'text'], ['due', 'due', 'qty'], ['received', 'received', 'qty'],
            ['added_back', 'added_back', 'qty'], ['value_missing', 'value_missing', 'money'], ['dr_class', 'class', 'dr_class'], ['receiving', 'receivings', 'receivings'], ['keyed_by', 'who', 'text']],
        'selling_gaps' => [['item', 'item', 'text'], ['gap_from', 'from', 'day'], ['gap_to', 'to', 'day'], ['gap_days', 'days', 'int'], ['per_week', 'per_week', 'text'], ['stock_start', 'stock', 'qty'],
            ['received_in_gap', 'receiving_id', 'receivings'], ['receiver', 'receiver', 'text'], ['missed_sales', 'value', 'money']],
        'voids' => [['when', 'at', 'date'], ['sale', 'sale_id', 'sale'], ['person', 'who', 'text'], ['voided_by', 'by', 'text'], ['minutes', 'minutes', 'int'], ['amount', 'amount', 'money'], ['reason', 'reason', 'text']],
        'returns' => [['when', 'sale_time', 'date'], ['sale', 'sale_id', 'sale'], ['person', 'who', 'text'], ['items', 'items', 'text'], ['amount', 'amount', 'money'], ['paid_back', 'payments', 'text']],
        'scpwd_ids' => [['id', 'id', 'text'], ['names', 'shown_names', 'text'], ['sales', 'uses', 'int'], ['first', 'first_at', 'date'], ['last', 'last_at', 'date']],
        'price_changes' => [['item', 'item', 'text'], ['lowered', 'lowered_at', 'date'], ['person', 'lowered_by', 'text'], ['price', 'was', 'money'], ['net', 'low', 'money'], ['raised', 'raised_at', 'date'], ['sold_low', 'lines', 'int']],
        'stock_adjustments' => [['when', 'trans_date', 'date'], ['person', 'who', 'text'], ['item', 'item', 'text'], ['qty', 'qty', 'qty'], ['value', 'value', 'money'], ['comment', 'trans_comment', 'text']],
        'cash_shifts' => [['when', 'close_date', 'date'], ['person', 'who', 'text'], ['expected', 'expected', 'money'], ['counted', 'counted', 'money'], ['diff', 'diff', 'money']],
        'off_hours' => [['when', 'sale_time', 'date'], ['sale', 'sale_id', 'sale'], ['person', 'who', 'text'], ['amount', 'amount', 'money']],
        'temporary_items' => [['when', 'sale_time', 'date'], ['sale', 'sale_id', 'sale'], ['person', 'who', 'text'], ['item', 'item', 'text'], ['qty', 'qty', 'qty'], ['price', 'price', 'money'], ['amount', 'amount', 'money']],
        'suspended' => [['when', 'sale_time', 'date'], ['sale', 'sale_id', 'sale'], ['person', 'who', 'text'], ['amount', 'amount', 'money'], ['details', 'comment', 'text']],
        'sensitive' => [['when', 'at', 'date'], ['person', 'who', 'text'], ['what', 'action', 'action'], ['details', 'summary', 'text']],
    ];

    private ?Db $db = null;

    public function index(): void
    {
        $this->open();
        [$range, $from_day, $to_day] = $this->asked();
        $this->templates->radiance([
            'title' => Lang::line('rpos_investigation_title'),
            'view_module' => 'investigation',
            'view_file' => 'page',
            'menu_module' => 'investigation',
            'range' => $range,
            'from_day' => $from_day,
            'to_day' => $to_day,
            'location' => $this->location(),
            'locations' => $this->locations(),
            'person' => $this->person(),
            'people' => $this->people(),
            'checks' => Investigation_checks::CHECKS,
            'query' => $this->query(),
        ]);
    }

    public function section(): void
    {
        $this->open();
        $check = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        if (!in_array($check, ['story', 'scorecard'], true) && !in_array($check, Investigation_checks::CHECKS, true)) {
            http_response_code(404);
            exit;
        }
        [, $from_day, $to_day] = $this->asked();
        // one person asked (#148): every check and the story are theirs; the scorecard stays everyone's, against the shop,
        // with theirs marked (one person against only themself would mark nothing)
        $checks = new Investigation_checks($this->db, $from_day . ' 00:00:00', date('Y-m-d', strtotime($to_day . ' +1 day')) . ' 00:00:00', $this->location(),
            $check === 'scorecard' ? null : $this->person());
        @set_time_limit(120);
        $result = $checks->$check();
        $this->view(in_array($check, ['story', 'scorecard'], true) ? $check : 'section', [
            'check' => $check,
            'result' => $result,
            'columns' => self::COLUMNS[$check] ?? [],
            'cell' => fn (array $row, array $column): string => $this->cell($row, $column),
            'marks' => static fn (string $check, array $row): array => self::marks($check, $row),
            'summary' => $summary = in_array($check, ['story', 'scorecard'], true) ? '' : $this->summary($check, $result),
            // Sinag's word over the check (#147)
            'explain' => in_array($check, ['story', 'scorecard'], true) ? null : Investigation_explain::of($check, $result, $summary),
            'query' => $this->query(),
            'super' => \Radiance\Support::person_id($this->db),
            'focus' => $this->person(),
        ]);
    }

    /** the marks a listed record carries (language keys after rpos_investigation_mark_) */
    public static function marks(string $check, array $row): array
    {
        return match ($check) {
            'voids' => array_keys(array_filter(['self' => $row['self'] ?? false, 'late' => $row['late'] ?? false, 'rerung' => ($row['rerung'] ?? null) !== null, 'no_record' => $row['no_record'] ?? false])),
            'returns' => array_keys(array_filter(['unsold' => $row['unsold'] ?? false, 'cash' => $row['cash'] ?? false])),
            'scpwd_ids' => $row['marks'] ?? [],
            'stock_adjustments' => !empty($row['no_reason']) ? ['no_reason'] : [],
            'selling_gaps' => [!empty($row['zero']) ? 'zero_stock' : 'on_hand'],
            'dr_lines' => ($row['later'] ?? 0) > 0 ? ['later_addback'] : [],
            default => [],
        };
    }

    // ================================================================================================ the page's parts

    /** A check's one line under its title: how many, and what it adds up to */
    private function summary(string $check, array $result): string
    {
        $total = (int) ($result['total'] ?? count($result['rows'] ?? []));
        $parts = [];
        if ($check === 'below_cost') {
            $total = (int) $result['counts']['main'];
            $parts[] = Lang::line('rpos_investigation_col_loss') . ' ' . Money::format((int) $result['loss']);
            $parts[] = Lang::line('rpos_investigation_below_cost_apart', (string) $result['counts']['scpwd'], (string) $result['counts']['suspect']);
        } elseif ($check === 'returns' && $total > 0) {
            $parts[] = Lang::line('rpos_investigation_col_amount') . ' ' . Money::format((int) $result['amount']);
        } elseif ($check === 'stock_adjustments' && $total > 0) {
            $parts[] = Lang::line('rpos_investigation_col_value') . ' ' . Money::format((int) $result['value']);
        } elseif ($check === 'temporary_items' && $total > 0) {
            $parts[] = Lang::line('rpos_investigation_col_amount') . ' ' . Money::format((int) $result['amount']);
        } elseif ($check === 'late_receivings') {
            foreach ($result['people'] as $p) {
                if ($p['late'] > 0) {
                    $parts[] = $p['who'] . ': ' . Lang::line('rpos_investigation_people_late', (string) $p['late'], (string) $p['lines'], (string) $p['share'], (string) $p['median'], (string) $p['longest'], Money::format((int) $p['value']));
                }
            }
        } elseif ($check === 'split_receivings' && $total > 0) {
            $s = $result['sittings'];
            $parts[] = Lang::line('rpos_investigation_split_sittings', (string) $s['one'], (string) $s['hours'], (string) $s['days']);
        } elseif ($check === 'dr_lines' && (int) $result['lines'] > 0) {
            $c = $result['counts'];
            $parts[] = Lang::line('rpos_investigation_dr_lines_counts', (string) $result['lines'], (string) $c['on_time'], (string) $c['late'], (string) $c['late_added_back'], (string) $c['added_back'], (string) $c['partial'], (string) $c['never']);
            if ((int) $result['missing'] > 0) {
                $parts[] = Lang::line('rpos_investigation_dr_lines_missing', Money::format((int) $result['missing']));
            }
            if ((int) $c['unmatched'] > 0) {
                $parts[] = Lang::line('rpos_investigation_dr_lines_unmatched', (string) $c['unmatched']);
            }
            foreach (array_slice($result['people'], 0, 5) as $p) {
                $parts[] = $p['who'] . ': ' . Lang::line('rpos_investigation_dr_lines_person', (string) $p['lines'], Money::format((int) $p['value']), (string) $p['late'], Money::format((int) $p['late_value']), (string) $p['median'], (string) $p['longest']);
            }
        } elseif ($check === 'supplier_papers') {
            if ($result['no_paper'] > 0) {
                $parts[] = Lang::line('rpos_investigation_papers_no_paper', (string) $result['no_paper'], Money::format((int) $result['no_paper_value']));
                foreach (array_slice($result['people'], 0, 5) as $p) {
                    $parts[] = $p['who'] . ': ' . Lang::line('rpos_investigation_papers_person', (string) $p['n'], Money::format((int) $p['value']));
                }
            }
        } elseif ($check === 'cash_shifts') {
            $total = count($result['rows']);
            foreach ($result['people'] as $p) {
                $parts[] = $p['who'] . ': ' . Lang::line('rpos_investigation_people_short', (string) $p['short'], (string) $p['shifts'], (string) $p['longest_run'], (string) $p['over'], (string) $p['exact'], Money::format((int) $p['net']));
            }
        }
        $shown = count($result['rows'] ?? []);

        return trim(($shown < $total ? Lang::line('rpos_investigation_more', (string) $shown, (string) $total) : (string) $total) . ($parts !== [] ? ' · ' . implode(' · ', $parts) : ''));
    }

    /** One cell, escaped */
    private function cell(array $row, array $column): string
    {
        [, $field, $as] = $column;
        $value = $row[$field] ?? null;
        if ($value === null || $value === '') {
            return '';
        }
        $format = AppConfig::get('dateformat', 'm/d/Y');

        return match ($as) {
            'date' => rpos_e(date($format . ' ' . AppConfig::get('timeformat', 'h:i:s A'), (int) strtotime((string) $value))),
            'day' => rpos_e(date($format, (int) strtotime((string) $value))),
            'month' => rpos_e(date('m/Y', (int) strtotime((string) $value . '-01'))),
            'money' => rpos_e(Money::format((int) $value)),
            'qty' => rpos_e(Money::format_quantity((int) $value)),
            'int' => rpos_e((string) (int) $value),
            'sale' => '<a href="' . rpos_e(rpos_url('sales/receipt/' . (int) $value)) . '" target="_blank" rel="noopener">POS ' . (int) $value . '</a>',
            'paper' => '<a href="' . rpos_e(rpos_url('supplier_papers/show/' . (int) $value)) . '" target="_blank" rel="noopener">' . rpos_e(Lang::line('rpos_investigation_open_paper')) . '</a>',
            'receivings' => implode(' ', array_map(static fn (string $id): string => '<a href="' . rpos_e(rpos_url('receivings/receipt/' . (int) $id)) . '" target="_blank" rel="noopener">RECV ' . (int) $id . '</a>', explode(',', (string) $value))),
            'action' => rpos_e(Lang::line(\Activity_list::label_key((string) $value))),
            // a split run (#198): one sitting, spread over the day, or over days in a row
            'sitting' => rpos_e(match ((string) $value) {
                'days' => Lang::line('rpos_investigation_sitting_days', (string) (int) ($row['run_days'] ?? 0)),
                'hours' => Lang::line('rpos_investigation_sitting_hours', (string) max(1, (int) round((int) ($row['span_minutes'] ?? 0) / 60))),
                default => Lang::line('rpos_investigation_sitting_one', (string) (int) ($row['span_minutes'] ?? 0)),
            }),
            // a DR line's class (#198), with its days after the DR
            'dr_class' => rpos_e(Lang::line('rpos_investigation_dr_class_' . ((string) $value === 'late_added_back' && (int) ($row['days'] ?? 0) <= Investigation_checks::DR_ON_TIME ? 'part_added_back' : (string) $value),
                (string) (int) ($row['days'] ?? 0))),
            default => rpos_e((string) $value),
        };
    }

    // ================================================================================================ what was asked

    /** [range, from Y-m-d, to Y-m-d]: the whole history unless asked */
    private function asked(): array
    {
        $range = in_array($_GET['range'] ?? '', self::RANGES, true) ? (string) $_GET['range'] : 'all';
        $today = date('Y-m-d');
        $day = static fn (mixed $v): ?string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false ? $v : null;

        return match ($range) {
            'd30' => [$range, date('Y-m-d', strtotime('-29 days')), $today],
            'd90' => [$range, date('Y-m-d', strtotime('-89 days')), $today],
            'year' => [$range, date('Y') . '-01-01', $today],
            'custom' => [$range, $day($_GET['from'] ?? null) ?? date('Y-m-d', strtotime('-29 days')), $day($_GET['to'] ?? null) ?? $today],
            default => ['all', '1970-01-01', '9999-12-30'],
        };
    }

    private function location(): ?int
    {
        $id = (int) ($_GET['location'] ?? 0);

        return $id > 0 && isset($this->locations()[$id]) ? $id : null;
    }

    /** @return array<int, string> every branch, archived ones too (their history is the shop's) */
    private function locations(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT location_id, location_name FROM {stock_locations} ORDER BY location_id') as $row) {
            $out[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $out;
    }

    /** the person asked (#148; owner, 2026-10-28: "add filter by branch or by employee."), one of people(); else null */
    private function person(): ?int
    {
        $id = (int) ($_GET['person'] ?? 0);

        return $id > 0 && isset($this->people()[$id]) ? $id : null;
    }

    /** @return array<int, string> the shop's people, the ones removed too (their records are the shop's), never support */
    private function people(): array
    {
        static $people = null;
        if ($people !== null) {
            return $people;
        }
        $people = [];
        $super = \Radiance\Support::person_id($this->db);
        foreach ($this->db->select("SELECT e.person_id, TRIM(p.first_name || ' ' || p.last_name) AS name, e.deleted FROM {employees} e JOIN {people} p ON p.person_id = e.person_id ORDER BY e.deleted, name COLLATE NOCASE") as $row) {
            if ((int) $row['person_id'] === $super) {
                continue;
            }
            $people[(int) $row['person_id']] = (string) $row['name'] . ((int) $row['deleted'] === 1 ? ' ' . Lang::line('rpos_investigation_person_removed') : '');
        }

        return $people;
    }

    /** the query string a section is asked with: the page's own filters */
    private function query(): string
    {
        [$range, $from_day, $to_day] = $this->asked();
        $q = ['range' => $range] + ($range === 'custom' ? ['from' => $from_day, 'to' => $to_day] : []) + ($this->location() !== null ? ['location' => $this->location()] : [])
            + ($this->person() !== null ? ['person' => $this->person()] : []);

        return http_build_query($q);
    }

    private function open(): void
    {
        $this->db = new Db();
        if (!\Radiance\Support::signed_in($this->db) || \Radiance\Support::viewing() > 0) {
            http_response_code(404);
            exit;
        }
        Lang::load('rpos_investigation');
        Lang::load('rpos_activity');
    }
}
