<?php
require_once __DIR__ . '/Bir_shop.php';
require_once __DIR__ . '/Bir_period.php';
require_once __DIR__ . '/Bir_atc.php';
require_once __DIR__ . '/Bir_format.php';
require_once __DIR__ . '/Bir_catalog.php';
require_once __DIR__ . '/Bir_sales.php';
require_once __DIR__ . '/Bir_purchases.php';
require_once __DIR__ . '/Bir_inventory.php';
require_once __DIR__ . '/Bir_machines.php';

use Radiance\Lang;

/** A BIR form that cannot be shown for this request: the HTTP status and the person's message */
final class Bir_refusal extends RuntimeException
{
    public function __construct(string $message, public int $status = 400)
    {
        parent::__construct($message);
    }
}

/**
 * One BIR form for one request (#74): its inputs from the address (?from=&to=&location=, ?day=, ?quarter=, ?as_of=,
 * ?book=), the screen inside the Radiance layout (title, inputs, Print and CSV, what BIR asks for that the shop does not
 * record, the figures), the print view (BIR's header lines and layout, A4; light on paper, the person's light or dark
 * mode on screen) and the CSV file in BIR's column order. The figures come from Bir_sales, Bir_purchases and
 * Bir_inventory; this class only lays them out. Needs the shop's settings (array), wording (Lang) and a Db.
 */
final class Bir_page
{
    /** The longest range one form reads at once (a year of a busy shop is read in a few seconds) */
    public const MAX_DAYS = 366;

    private array $def;
    private Bir_shop $shop;
    private ?Bir_machines $machine_store = null;

    /**
     * @param array<string, string> $config the shop's settings
     * @param array{now?: string, user?: string, software?: string, receivings?: bool, settings?: bool, linked?: bool, locations?: array<int, string>, machines?: array<int, array>, device?: int|null, can_close?: bool, employee?: int|null} $context
     *   now: the shop's time ('Y-m-d H:i:s'); user: who is signed in (the forms' "UserID"); receivings: may read
     *   receivings (reports_receivings); settings: may open Settings; linked: the shop is linked to Radiance Store;
     *   locations: the stock locations this person may choose (id => name); machines: the shop's BIR machines, the
     *   removed ones too (Bir_machines::all(true), #86); device: this device's machine (Bir_device); can_close: may
     *   close a machine's Z-Reading (the cash-up grant, "cashups", and the shop's sales, #96); employee: the only cashier
     *   whose X-Reading is shown (#96: the signed-in person, when they may not see the whole shop's sales), null: all
     */
    public function __construct(private string $page, private object $db, private array $config, private array $context = [])
    {
        $def = Bir_catalog::page($page);
        if ($def === null) {
            throw new InvalidArgumentException('radiance-pos BIR: no form ' . $page);
        }
        $this->def = $def;
        $this->shop = new Bir_shop($config, (string) ($context['software'] ?? ''));
    }

    private function now(): string
    {
        return (string) ($this->context['now'] ?? date('Y-m-d H:i:s'));
    }

    private function today(): string
    {
        return substr($this->now(), 0, 10);
    }

    private function start_month(): int
    {
        $m = (int) ($this->config['financial_year'] ?? '1');

        return $m >= 1 && $m <= 12 ? $m : 1;
    }

    /** @return array<int, string> */
    private function locations(): array
    {
        return $this->context['locations'] ?? [];
    }

    // =========================================================================================================
    // Inputs
    // =========================================================================================================

    /**
     * The form's inputs from the address, with their defaults; a bad value is refused (400), a stock location the
     * person does not hold too (403)
     * @return array<string, mixed>
     */
    public function inputs(array $get): array
    {
        $text = static fn (string $key): string => is_string($get[$key] ?? null) ? trim($get[$key]) : '';
        $in = ['page' => $this->page];
        $day = function (string $key, string $default) use ($text): string {
            $value = $text($key);
            if ($value === '') {
                return $default;
            }
            $day = Bir_period::day($value);
            if ($day === null) {
                throw new Bir_refusal(Lang::line('rpos_bir_bad_date'));
            }

            return $day;
        };
        switch ($this->page) {
            case 'sales_summary':
            case 'sales_book':
                $in['from'] = $day('from', substr($this->today(), 0, 8) . '01');
                $in['to'] = $day('to', $this->today());
                if ($in['to'] < $in['from']) {
                    [$in['from'], $in['to']] = [$in['to'], $in['from']];
                }
                if (count(Bir_period::days($in['from'], $in['to'])) > self::MAX_DAYS) {
                    throw new Bir_refusal(Lang::line('rpos_bir_range_too_long'));
                }
                if ($this->page === 'sales_book') {
                    $book = $text('book') !== '' ? $text('book') : 'sc';
                    if (!isset(Bir_catalog::BOOKS[$book])) {
                        throw new Bir_refusal(Lang::line('rpos_bir_bad_input'));
                    }
                    $in['book'] = $book;
                }
                break;
            case 'x_reading':
            case 'z_reading':
                $in['day'] = $day('day', $this->today());
                break;
            case 'vat_return':
            case 'percentage_tax':
            case 'certificates':
                $key = $text('quarter') !== '' ? $text('quarter') : Bir_period::last_closed_quarter($this->today(), $this->start_month());
                $quarter = Bir_period::quarter($key, $this->start_month());
                if ($quarter === null) {
                    throw new Bir_refusal(Lang::line('rpos_bir_bad_input'));
                }
                $in['quarter'] = $quarter;
                $supplier = $text('supplier');
                $in['supplier'] = $supplier !== '' && ctype_digit($supplier) ? (int) $supplier : null;
                break;
            case 'inventory_list':
                $in['as_of'] = $day('as_of', ((int) substr($this->today(), 0, 4) - 1) . '-12-31');
                break;
        }
        if ($this->def['locations'] !== null) {
            $location = $text('location');
            if ($location === '' || $location === 'all') {
                $in['location'] = null;
            } elseif (ctype_digit($location) && isset($this->locations()[(int) $location])) {
                $in['location'] = (int) $location;
            } else {
                throw new Bir_refusal(Lang::line('rpos_bir_location_refused'), 403);
            }
        }
        // a shop with BIR machines (#86): the readings and the E-1 are a machine's ("shop": the whole shop, worked out)
        $in['machine'] = null;
        $in['z'] = null;
        if ($this->uses_machines()) {
            $machine = $text('machine');
            if ($machine === '') {
                $in['machine'] = $this->page === 'sales_summary' ? null : $this->default_machine();
            } elseif ($machine !== 'shop') {
                if (!ctype_digit($machine) || !isset($this->machines()[(int) $machine])) {
                    throw new Bir_refusal(Lang::line('rpos_bir_bad_input'));
                }
                $in['machine'] = (int) $machine;
            }
            if ($in['machine'] !== null) {
                $in['location'] = null;
                $z = $text('z');
                if ($this->page === 'z_reading' && $z !== '') {
                    $stored = ctype_digit($z) ? $this->store()->z((int) $z) : null;
                    if ($stored === null || (int) $stored['machine_id'] !== $in['machine']) {
                        throw new Bir_refusal(Lang::line('rpos_bir_bad_input'), 404);
                    }
                    $in['z'] = (int) $z;
                    $in['z_counter'] = (int) $stored['z_counter'];
                }
            }
        }

        return $in;
    }

    /** The same form with other inputs (the filters, Print, CSV) */
    private function url(array $in, array $extra = []): string
    {
        $q = [];
        foreach (['from', 'to', 'day', 'as_of', 'book'] as $key) {
            if (isset($in[$key])) {
                $q[$key] = $in[$key];
            }
        }
        if (isset($in['quarter'])) {
            $q['quarter'] = $in['quarter']['key'];
        }
        if (array_key_exists('location', $in) && $in['location'] !== null) {
            $q['location'] = (string) $in['location'];
        }
        if ($this->uses_machines()) {
            $q['machine'] = ($in['machine'] ?? null) !== null ? (string) $in['machine'] : 'shop';
            if (($in['machine'] ?? null) !== null) {
                unset($q['day']);
                if ($this->page === 'x_reading') {
                    $q['day'] = $in['day'];
                }
                if (($in['z'] ?? null) !== null) {
                    $q['z'] = (string) $in['z'];
                }
            }
        }

        return rpos_url('reports/bir/' . $this->page . '?' . http_build_query($extra + $q));
    }

    public function title(?array $in = null): string
    {
        if ($this->page === 'sales_book' && $in !== null) {
            return Lang::line(Bir_catalog::BOOKS[$in['book']]['title']);
        }

        return Lang::line($this->def['title']);
    }

    /** "RMO No. 24-2023 Annex E-1 · 10/01/2026 to 10/25/2026 · stock" */
    private function subtitle(array $in): string
    {
        $parts = [$this->def['source']];
        $machine = $this->machine($in);
        if ($machine !== null && $this->page === 'z_reading') {
            $parts[] = ($in['z'] ?? null) !== null ? 'Z Counter No. ' . ($in['z_counter'] ?? '') : Lang::line('rpos_bir_z_since_last');
        } elseif (isset($in['from'])) {
            $parts[] = Lang::line('rpos_bir_from_to', Bir_format::date($in['from']), Bir_format::date($in['to']));
        } elseif (isset($in['day'])) {
            $parts[] = Bir_format::date($in['day']);
        } elseif (isset($in['quarter'])) {
            $parts[] = $this->quarter_name($in['quarter']);
        } elseif (isset($in['as_of'])) {
            $parts[] = Lang::line('rpos_bir_as_of', Bir_format::date($in['as_of']));
        }
        if ($machine !== null) {
            $parts[] = Lang::line('rpos_bir_machine_named', (string) $machine['name']);
        } elseif (array_key_exists('location', $in)) {
            $parts[] = $in['location'] === null ? Lang::line('rpos_bir_all_locations') : ($this->locations()[$in['location']] ?? '');
        }

        return implode(' · ', array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private function quarter_name(array $q): string
    {
        $ordinal = ['1st', '2nd', '3rd', '4th'][$q['number'] - 1];

        return Lang::line('rpos_bir_quarter_name', $ordinal, Bir_format::date($q['from']), Bir_format::date($q['to']));
    }

    // =========================================================================================================
    // The screen
    // =========================================================================================================

    public function html(array $in): string
    {
        $body = match ($this->page) {
            'sales_summary' => $this->summary_screen($in),
            'sales_book' => $this->book_screen($in),
            'x_reading' => $this->x_screen($in),
            'z_reading' => $this->z_screen($in),
            'vat_return' => $this->vat_screen($in),
            'percentage_tax' => $this->percentage_screen($in),
            'certificates' => $this->certificates_screen($in),
            'inventory_list' => $this->inventory_screen($in),
        };

        return '<link rel="stylesheet" href="' . rpos_asset('css/rpos-bir.css') . '">'
            . '<div class="rpos-bir" data-rpos-bir="' . rpos_e($this->page) . '">'
            . '<p class="rpos-bir-back print_hide"><a href="' . rpos_e(rpos_url('reports')) . '"><span class="glyphicon glyphicon-chevron-left" aria-hidden="true"></span> ' . rpos_t('module_reports') . '</a></p>'
            . '<div id="page_title">' . rpos_e($this->title($in)) . '</div>'
            . '<div id="page_subtitle">' . rpos_e($this->subtitle($in)) . '</div>'
            . $body . '</div>';
    }

    /** The inputs above the form: a plain GET form (works without scripts, on any phone) */
    private function filters(array $in, bool $print = true, bool $csv = true): string
    {
        $field = static fn (string $label, string $control): string => '<div class="radiance-report-filter">' . $label . $control . '</div>';
        $html = '<form class="radiance-report-filters rpos-bir-filters print_hide" method="get" action="' . rpos_e(rpos_url('reports/bir/' . $this->page)) . '">';
        $machine = $this->machine($in);
        if ($this->uses_machines()) {
            $options = ['shop' => Lang::line('rpos_bir_machine_whole_shop')];
            foreach ($this->machines() as $id => $m) {
                $options[(string) $id] = $m['deleted'] === 1 ? Lang::line('rpos_bir_machine_removed_option', (string) $m['name']) : (string) $m['name'];
            }
            $html .= $field('<label for="rpos-bir-machine">' . rpos_t('rpos_bir_machine') . '</label>', $this->select('machine', 'rpos-bir-machine', $options, $machine !== null ? (string) $machine['machine_id'] : 'shop'));
        }
        if ($this->page === 'sales_book') {
            $html .= $field('<label for="rpos-bir-book">' . rpos_t('rpos_bir_book') . '</label>', $this->select('book', 'rpos-bir-book', array_map(static fn (array $b): string => Lang::line($b['title']), Bir_catalog::BOOKS), $in['book']));
        }
        if (isset($in['from'])) {
            $html .= $field('<label for="rpos-bir-from">' . rpos_t('rpos_bir_from') . '</label>', '<input type="date" id="rpos-bir-from" name="from" value="' . rpos_e($in['from']) . '" class="tw-input tw-input-sm" required>');
            $html .= $field('<label for="rpos-bir-to">' . rpos_t('rpos_bir_to') . '</label>', '<input type="date" id="rpos-bir-to" name="to" value="' . rpos_e($in['to']) . '" class="tw-input tw-input-sm" required>');
        }
        // a machine's Z is not of a day but since its last Z
        if (isset($in['day']) && !($machine !== null && $this->page === 'z_reading')) {
            $html .= $field('<label for="rpos-bir-day">' . rpos_t('rpos_bir_day') . '</label>', '<input type="date" id="rpos-bir-day" name="day" value="' . rpos_e($in['day']) . '" class="tw-input tw-input-sm" required>');
        }
        if (isset($in['as_of'])) {
            $html .= $field('<label for="rpos-bir-as-of">' . rpos_t('rpos_bir_as_of_label') . '</label>', '<input type="date" id="rpos-bir-as-of" name="as_of" value="' . rpos_e($in['as_of']) . '" class="tw-input tw-input-sm" required>');
        }
        if (isset($in['quarter'])) {
            $options = [];
            foreach (Bir_period::recent_quarters($this->today(), $this->start_month()) as $key => $q) {
                $options[$key] = $this->quarter_name($q);
            }
            $options[$in['quarter']['key']] ??= $this->quarter_name($in['quarter']);
            $html .= $field('<label for="rpos-bir-quarter">' . rpos_t('rpos_bir_quarter') . '</label>', $this->select('quarter', 'rpos-bir-quarter', $options, $in['quarter']['key']));
        }
        if (array_key_exists('location', $in) && count($this->locations()) > 1 && $machine === null) {
            $html .= $field('<label for="rpos-bir-location">' . rpos_t('rpos_bir_location') . '</label>',
                $this->select('location', 'rpos-bir-location', ['all' => Lang::line('rpos_bir_all_locations')] + $this->locations(), $in['location'] === null ? 'all' : (string) $in['location']));
        }
        $html .= '<button type="submit" class="tw-btn tw-btn-primary tw-btn-sm rpos-bir-show">' . rpos_icon('filter') . rpos_t('rpos_bir_show') . '</button></form>';
        $actions = '';
        if ($print) {
            $actions .= '<a class="btn btn-default btn-sm" href="' . rpos_e($this->url($in, ['format' => 'print'])) . '" target="_blank" rel="noopener" data-rpos-bir-print><span class="glyphicon glyphicon-print" aria-hidden="true"></span> ' . rpos_t('rpos_bir_print') . '</a>';
        }
        if ($csv) {
            $actions .= '<a class="btn btn-default btn-sm" href="' . rpos_e($this->url($in, ['format' => 'csv'])) . '" data-rpos-bir-csv><span class="glyphicon glyphicon-download-alt" aria-hidden="true"></span> ' . rpos_t('rpos_bir_csv') . '</a>';
        }

        // one row: the inputs on the left, Print and CSV on the right (owner, 2026-10-25: "move the print button at the
        // right."); stacked on phones
        return '<div class="rpos-bir-toolbar">' . $html . ($actions !== '' ? '<div class="rpos-bir-actions print_hide">' . $actions . '</div>' : '') . '</div>';
    }

    private function select(string $name, string $id, array $options, string $selected): string
    {
        $html = '<select name="' . rpos_e($name) . '" id="' . rpos_e($id) . '" class="tw-input tw-input-sm">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . rpos_e((string) $value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . rpos_e((string) $label) . '</option>';
        }

        return $html . '</select>';
    }

    /** Notes above the figures: [type (info / warning), HTML already escaped] */
    private function notes(array $notes): string
    {
        if ($notes === []) {
            return '';
        }
        $html = '<div class="rpos-bir-notes">';
        foreach ($notes as [$type, $text]) {
            $html .= '<div class="tw-alert tw-alert-' . ($type === 'warning' ? 'warning' : 'info') . ' rpos-bir-note" role="' . ($type === 'warning' ? 'alert' : 'note') . '">' . $text . '</div>';
        }

        return $html . '</div>';
    }

    /** The settings note: what Settings > Buwis still lacks for this form, with the way there */
    private function settings_note(array $keys): array
    {
        $missing = [];
        foreach ($keys as $key => $label) {
            if ($this->shop->get($key) === '') {
                $missing[] = Lang::line($label);
            }
        }
        if ($missing === []) {
            return [];
        }
        $link = !empty($this->context['settings']) ? ' <a href="' . rpos_e(rpos_url('config/tab/tax')) . '">' . rpos_t('rpos_bir_open_settings') . '</a>' : '';

        return [['warning', rpos_e(Lang::line('rpos_bir_note_settings', implode(', ', $missing))) . $link]];
    }

    /**
     * Where the readings' Opening Fund, Cash In Drawer and SHORT/OVER come from: the day's Cash count (owner,
     * 2026-10-25: "example opening fund. where do we set those up???"), with the way there for those who may open it
     */
    private function drawer_note(): array
    {
        $link = !empty($this->context['cashups']) ? ' <a href="' . rpos_e(rpos_url('cashups')) . '">' . rpos_t('rpos_bir_open_cashups') . '</a>' : '';

        return ['info', rpos_t('rpos_bir_note_drawer') . $link];
    }

    /** Big figures above a table (the reports' summary chips) */
    private function stats(array $stats): string
    {
        $html = '<div class="radiance-report-stats rpos-bir-stats">';
        foreach ($stats as [$label, $value]) {
            $html .= '<div class="radiance-stat"><span class="radiance-stat-label">' . rpos_e($label) . '</span><span class="radiance-stat-value">' . rpos_e($value) . '</span></div>';
        }

        return $html . '</div>';
    }

    /** A cell: amounts right-aligned, "—" marked as not recorded */
    private static function cell(string $text, bool $number = false, string $tag = 'td'): string
    {
        $class = [];
        if ($number) {
            $class[] = 'rpos-bir-num';
        }
        if ($text === Bir_format::NOT_RECORDED) {
            $class[] = 'rpos-bir-none';
        }

        return '<' . $tag . ($class !== [] ? ' class="' . implode(' ', $class) . '"' : '') . ($text === Bir_format::NOT_RECORDED ? ' title="' . rpos_t('rpos_bir_not_recorded') . '"' : '') . '>' . rpos_e($text) . '</' . $tag . '>';
    }

    private function empty_state(string $key): string
    {
        return '<div class="rpos-bir-empty">' . rpos_t($key) . '</div>';
    }

    // =========================================================================================================
    // The BIR Sales Summary Report (Annex E-1)
    // =========================================================================================================

    private function summary_rows(array $in): array
    {
        $sales = new Bir_sales($this->db, $this->config);
        $machine = $this->machine($in);
        if ($machine === null) {
            return $sales->days($in['from'], $in['to'], $in['location']);
        }
        // a machine's E-1 (BIR's is per MIN) from its own counters; the days before the shop's first machine invoice
        // are worked out for the whole shop, as before (#86)
        $first = $this->store()->first_day();
        $rows = [];
        $from = $in['from'];
        if ($first === null || $from < $first) {
            $until = $first === null || $in['to'] < $first ? $in['to'] : (new DateTimeImmutable($first))->modify('-1 day')->format('Y-m-d');
            foreach ($sales->days($from, $until) as $row) {
                $rows[] = ['worked_out' => true] + $row;
            }
            if ($first === null || $in['to'] < $first) {
                return $rows;
            }
            $from = $first;
        }

        return array_merge($rows, $this->machine_days($machine, $from, $in['to']));
    }

    /**
     * A machine's E-1 rows: one per day with its documents (numbered or voided that day), each document's figures as
     * it was issued, the grand total and reset counter from the machine's own (after each invoice), the Z-counter of
     * the Z the day's last document belongs to
     */
    private function machine_days(array $machine, string $from, string $to): array
    {
        $id = (int) $machine['machine_id'];
        $by_day = [];
        foreach ($this->store()->events($id, $from . ' 00:00:00', Bir_period::next_day($to) . ' 00:00:00') as $event) {
            $by_day[$event['day']][] = $event;
        }
        ksort($by_day);
        [$total, $reset] = $this->store()->totals_before($id, $from . ' 00:00:00');
        $rows = [];
        foreach ($by_day as $day => $list) {
            $row = Bir_sales::day_row($day, $list);
            $invoices = array_values(array_filter($list, static fn (array $e): bool => $e['kind'] === Bir_sales::SALE));
            usort($invoices, static fn (array $a, array $b): int => $a['seq'] <=> $b['seq']);
            if ($invoices !== []) {
                $first = $invoices[0];
                $before = $first['total_after'] - $first['added'];
                $row['acc_beg'] = $before < 0 ? $before + Bir_sales::GRAND_TOTAL_LIMIT : $before;
                $last = end($invoices);
                $total = $last['total_after'];
                $reset = $last['reset_after'];
            } else {
                $row['acc_beg'] = $total;
            }
            $row['acc_end'] = $total;
            $row['reset'] = $reset;
            $row['z'] = $this->store()->zs_before($id, (string) end($list)['time']) + 1;
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array{0: list<array<string, string>>, 1: array<string, string>, 2: bool} display rows, totals, any rounding */
    private function summary_display(array $rows, bool $csv): array
    {
        $fmt = $csv ? [Bir_format::class, 'csv'] : [Bir_format::class, 'amount'];
        $out = [];
        $totals = array_fill_keys(Bir_catalog::SUMMARY_TOTALS, 0);
        $rounding = false;
        foreach ($rows as $r) {
            $line = [];
            foreach (array_keys(Bir_catalog::SUMMARY_COLUMNS) as $key) {
                $line[$key] = match (true) {
                    $key === 'day' => Bir_format::date($r['day']),
                    $key === 'remarks' => $this->summary_remarks($r),
                    in_array($key, ['beg_si', 'end_si'], true) => (string) ($r[$key] ?? ''),
                    in_array($key, ['reset', 'z'], true) => (string) $r[$key],
                    default => $fmt($r[$key]),
                };
            }
            foreach (Bir_catalog::SUMMARY_TOTALS as $key) {
                $totals[$key] += $r[$key];
            }
            $rounding = $rounding || $r['residual'] !== 0;
            $out[] = $line;
        }
        $total_line = [];
        foreach (array_keys(Bir_catalog::SUMMARY_COLUMNS) as $key) {
            $total_line[$key] = $key === 'day' ? Lang::line('rpos_bir_total') : (isset($totals[$key]) ? $fmt($totals[$key]) : (in_array($key, ['manual', 'overrun', 'income'], true) ? $fmt(null) : ''));
        }

        return [$out, $total_line, $rounding];
    }

    private function summary_remarks(array $r): string
    {
        $parts = [];
        if ($r['void_count'] > 0) {
            $parts[] = Lang::line('rpos_bir_remark_voids', (string) $r['void_count']);
        }
        if ($r['return_count'] > 0) {
            $parts[] = Lang::line('rpos_bir_remark_returns', (string) $r['return_count']);
        }
        if ($r['residual'] !== 0) {
            $parts[] = Lang::line('rpos_bir_remark_rounding', Bir_format::amount($r['residual']));
        }
        if (!empty($r['worked_out'])) {
            $parts[] = Lang::line('rpos_bir_remark_worked_out');
        }

        return implode('; ', $parts);
    }

    private function summary_screen(array $in): string
    {
        $rows = $this->summary_rows($in);
        [$display, $totals, $rounding] = $this->summary_display($rows, false);
        $machine = $this->machine($in);
        if ($machine !== null) {
            $notes = array_merge($this->machine_note($machine), $this->settings_note(['bir_vat_status' => 'rpos_bir_setting_vat_status']));
            $notes[] = ['info', rpos_t('rpos_bir_note_machine_counters')];
            $first = $this->store()->first_day();
            if ($first === null || $in['from'] < $first) {
                $notes[] = ['info', rpos_t($first === null ? 'rpos_bir_note_no_machine_sales' : 'rpos_bir_note_before_machines', Bir_format::date($first))];
            }
        } else {
            $notes = $this->settings_note(['business_tin' => 'config_business_tin', 'business_min' => 'config_business_min', 'business_sn' => 'config_business_sn', 'bir_vat_status' => 'rpos_bir_setting_vat_status']);
            $notes[] = ['info', rpos_t('rpos_bir_note_computed')];
        }
        $notes[] = ['info', rpos_t('rpos_bir_note_not_recorded_summary')];
        $notes[] = ['info', rpos_t($machine !== null ? 'rpos_bir_note_machine_numbers' : 'rpos_bir_note_numbers')];
        if ($rounding) {
            $notes[] = ['info', rpos_t('rpos_bir_note_rounding')];
        }
        $html = $this->filters($in) . $this->notes($notes);
        if ($rows === []) {
            return $html . $this->empty_state('rpos_bir_no_sales');
        }
        $sum = static fn (string $key): int => array_sum(array_column($rows, $key));
        $html .= $this->stats([
            [Lang::line('rpos_bir_stat_gross'), Bir_format::amount($sum('gross'))],
            [Lang::line('rpos_bir_stat_vatable'), Bir_format::amount($sum('vatable'))],
            [Lang::line('rpos_bir_stat_vat'), Bir_format::amount($sum('vat_payable'))],
            [Lang::line('rpos_bir_stat_exempt'), Bir_format::amount($sum('exempt'))],
            [Lang::line('rpos_bir_stat_net'), Bir_format::amount($sum('net'))],
        ]);

        return $html . '<div class="rpos-bir-scroll" tabindex="0" role="region" aria-label="' . rpos_e($this->title($in)) . '">' . $this->summary_table($display, $totals) . '</div>';
    }

    private function summary_table(array $display, array $totals): string
    {
        $money = array_flip(Bir_catalog::SUMMARY_MONEY);
        $top = '';
        $sub = '';
        $groups_done = [];
        foreach (Bir_catalog::SUMMARY_COLUMNS as $key => [$label, $n, $group]) {
            $title = rpos_e($label) . ($n !== '' ? ' <span class="rpos-bir-colno">' . rpos_e(Bir_catalog::number($n)) . '</span>' : '');
            if ($group === '') {
                $top .= '<th rowspan="2" scope="col" class="rpos-bir-col-' . rpos_e($key) . '">' . $title . '</th>';
                continue;
            }
            if (!isset($groups_done[$group])) {
                $span = count(array_filter(Bir_catalog::SUMMARY_COLUMNS, static fn (array $c): bool => $c[2] === $group));
                $top .= '<th colspan="' . $span . '" scope="colgroup" class="rpos-bir-group">' . rpos_e($group) . '</th>';
                $groups_done[$group] = true;
            }
            $sub .= '<th scope="col">' . $title . '</th>';
        }
        $html = '<table class="rpos-bir-table rpos-bir-summary"><thead><tr>' . $top . '</tr><tr>' . $sub . '</tr></thead><tbody>';
        foreach ($display as $line) {
            $html .= '<tr>';
            foreach ($line as $key => $text) {
                $html .= self::cell($text, isset($money[$key]) || in_array($key, ['reset', 'z'], true), $key === 'day' ? 'th' : 'td');
            }
            $html .= '</tr>';
        }
        $html .= '</tbody><tfoot><tr>';
        foreach ($totals as $key => $text) {
            $html .= self::cell($text, isset($money[$key]), $key === 'day' ? 'th' : 'td');
        }

        return $html . '</tr></tfoot></table>';
    }

    // =========================================================================================================
    // The sales books (Annexes E-2 to E-5)
    // =========================================================================================================

    /**
     * The book's rows (amounts in centavos, null = not recorded): each sale and return of the book's buyers (the code
     * the sale keeps, else the customer's code now: Bir_sales), voids left out. SC, PWD and Solo Parent books show the
     * VAT-exempt arithmetic of E-2 ([5] the shelf value VAT included, [6] the VAT the prices lost, [7] = [5] - [6],
     * [9] = [7] - [8]); a sale that charged VAT (Settings > Tax: VAT-exempt off) shows the VAT inside its price, 0.00
     * exempt and a remark. The NAAC book (E-4, VAT kept: RR 13-2020) shows the shelf value, the discount and what the
     * buyer owed ([5] - [8]). Only the lines the code covered are the special sale (#99, Bir_sales 'special'): a sale
     * with other lines lists just the covered ones, remarked; one whose code covered none of its lines is not listed.
     * @return list<array<string, mixed>>
     */
    private function book_rows(array $in): array
    {
        $code = Bir_catalog::BOOKS[$in['book']]['code'];
        $rows = [];
        $sales = array_values(array_filter((new Bir_sales($this->db, $this->config))->sales($in['from'], $in['to'], $in['location']), static fn (array $s): bool => $s['code'] === $code));
        $documents = $this->book_documents(array_map(static fn (array $s): int => (int) $s['id'], $sales));
        foreach ($sales as $s) {
            // the standing sales only: a voided one is left out, its day's and its void's (#86) alike
            if ($s['code'] !== $code || $s['kind'] === Bir_sales::VOID || $s['kind'] === Bir_sales::VOIDED || !empty($s['canceled'])) {
                continue;
            }
            $x = $s['special'];
            if ($x['lines'] === 0) {
                continue; // the code covered none of its items: an ordinary sale (#99)
            }
            $remarks = [];
            if ($s['kind'] === Bir_sales::RETURN) {
                $remarks[] = Lang::line('rpos_bir_remark_return');
            }
            if (!empty($s['partial'])) {
                $remarks[] = Lang::line('rpos_bir_remark_partial', (string) $x['lines'], (string) ($s['lines'] - $x['lines']));
            }
            if ($code === 'NAAC') {
                $sales = $x['gross'];
                $vat = $x['vat'] + $x['disc_vat'];
                $exempt = 0;
                $net = $x['amount'];
            } elseif ($s['exempt_sale']) {
                $sales = $x['gross'];
                $vat = $x['exempt_vat'];
                $exempt = $x['base'];
                $net = $x['base'] - $x['discount'];
            } else {
                // VAT was charged (Settings > Tax: these sales VAT-exempt is off): the price holds its VAT
                $sales = $x['gross'];
                $vat = $x['vat'] + $x['disc_vat'];
                $exempt = 0;
                $net = $x['base'] - $x['discount'];
                $remarks[] = Lang::line('rpos_bir_remark_vat_charged');
            }
            if ($x['odd_discount']) {
                $remarks[] = Lang::line('rpos_bir_remark_odd_discount');
            }
            $rows[] = [
                'day' => $s['day'], 'name' => $s['buyer'], 'id_no' => $s['buyer_id'], 'tin' => $s['buyer_tin'] !== '' ? $s['buyer_tin'] : null,
                'child' => $s['child'] !== '' ? $s['child'] : null, 'child_birth' => $s['child_birth'] !== '' ? Bir_format::date($s['child_birth']) : null,
                'child_age' => $s['child_birth'] !== '' ? (string) self::age($s['child_birth'], $s['day']) : null,
                'number' => $documents[(int) $s['id']] ?? ($s['invoice_number'] !== '' ? $s['invoice_number'] : $s['number']),
                'sales' => $sales, 'vat' => $vat, 'exempt' => $exempt, 'disc5' => $x['disc5'], 'disc20' => $x['disc20'],
                'discount' => $x['discount'], 'net' => $net, 'remarks' => implode('; ', $remarks), 'exempt_sale' => $s['exempt_sale'] || $code === 'NAAC',
                'partial' => !empty($s['partial']),
            ];
        }

        return $rows;
    }

    /**
     * The SI / OR number of each sale of a book [4] (owner, 2026-10-25: no BIR penalty): the invoice number its machine
     * issued (#86), a return's own return number ("RETURN 000000004"); a sale from before the machines keeps its
     * stored invoice number, else "POS n" (book_rows)
     * @param list<int> $sale_ids
     * @return array<int, string>
     */
    private function book_documents(array $sale_ids): array
    {
        if ($sale_ids === [] || !Bir_machines::ready($this->db)) {
            return [];
        }
        $out = [];
        foreach (array_chunk($sale_ids, 500) as $chunk) {
            foreach ($this->db->select("SELECT e.sale_id, e.kind, e.number FROM {rpos_machine_sales} e
                WHERE e.sale_id IN (" . implode(', ', array_map('intval', $chunk)) . ") AND e.kind IN ('sale', 'return') ORDER BY e.entry_id") as $e) {
                $out[(int) $e['sale_id']] = ($e['kind'] === 'return' ? 'RETURN ' : '') . Bir_machines::number((int) $e['number']);
            }
        }

        return $out;
    }

    /** A child's age in whole years on the day of the sale (Annex E-5's "Age of child") */
    private static function age(string $birth, string $day): int
    {
        return (int) (new DateTimeImmutable($birth))->diff(new DateTimeImmutable($day))->y;
    }

    /** The book's column titles: BIR's, with the book's words ("Name of Senior Citizen (SC) [2]") */
    private function book_titles(string $book, bool $numbers = true): array
    {
        $titles = [];
        foreach (Bir_catalog::book_columns($book) as $key => [$label, $n]) {
            $titles[$key] = $label . ($numbers && $n !== '' ? ' ' . Bir_catalog::number($n) : '');
        }

        return $titles;
    }

    /** The book's rows as shown (screen) or written (CSV), in its own columns, and its totals line */
    private function book_display(string $book, array $rows, bool $csv): array
    {
        $fmt = $csv ? [Bir_format::class, 'csv'] : [Bir_format::class, 'amount'];
        $none = $csv ? '' : Bir_format::NOT_RECORDED;
        $keys = array_keys(Bir_catalog::book_columns($book));
        $money = array_values(array_intersect($keys, Bir_catalog::BOOK_MONEY));
        $out = [];
        $totals = array_fill_keys($money, 0);
        foreach ($rows as $r) {
            $line = [];
            foreach ($keys as $key) {
                $line[$key] = match (true) {
                    $key === 'day' => Bir_format::date($r['day']),
                    in_array($key, $money, true) => $fmt($r[$key]),
                    in_array($key, ['id_no', 'tin', 'child', 'child_birth', 'child_age'], true) => $r[$key] ?? $none,
                    default => (string) $r[$key],
                };
            }
            $out[] = $line;
            foreach ($money as $key) {
                $totals[$key] += $r[$key];
            }
        }
        $total_line = [];
        foreach ($keys as $key) {
            $total_line[$key] = $key === 'day' ? Lang::line('rpos_bir_total') : (isset($totals[$key]) ? $fmt($totals[$key]) : '');
        }

        return [$out, $total_line];
    }

    /** The book's notes: where its buyers and IDs come from, and what its figures mean */
    private function book_notes(string $book, array $rows): array
    {
        $notes = [['info', rpos_t('rpos_bir_note_book_ids')], ['info', rpos_t('rpos_bir_note_customer_code')]];
        if ($book === 'naac') {
            $notes[] = ['info', rpos_t('rpos_bir_note_naac_vat')];
        }
        if ($book === 'sp') {
            $notes[] = ['info', rpos_t('rpos_bir_note_sp_columns')];
        }
        $charged = count(array_filter($rows, static fn (array $r): bool => !$r['exempt_sale']));
        if ($charged > 0) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_vat_charged', (string) $charged)];
        }
        if (array_filter($rows, static fn (array $r): bool => $r['partial']) !== []) {
            // #99: the items the code does not cover are not in the book
            $notes[] = ['info', rpos_t('rpos_bir_note_partial')];
        }

        return $notes;
    }

    private function book_screen(array $in): string
    {
        $rows = $this->book_rows($in);
        $html = $this->filters($in) . $this->notes($this->book_notes($in['book'], $rows));
        if ($rows === []) {
            return $html . $this->empty_state('rpos_bir_no_book_sales');
        }
        [$display, $totals] = $this->book_display($in['book'], $rows, false);
        $html .= $this->stats([
            [Lang::line('rpos_bir_stat_transactions'), (string) count($rows)],
            [Lang::line('rpos_bir_stat_discount'), Bir_format::amount(array_sum(array_column($rows, 'discount')))],
            [Lang::line('rpos_bir_stat_net'), Bir_format::amount(array_sum(array_column($rows, 'net')))],
        ]);

        return $html . '<div class="rpos-bir-scroll" tabindex="0" role="region" aria-label="' . rpos_e($this->title($in)) . '">' . $this->plain_table($this->book_titles($in['book']), $display, $totals, Bir_catalog::BOOK_MONEY) . '</div>';
    }

    /** A table of titles, rows and a totals line; $numbers: the right-aligned columns */
    private function plain_table(array $titles, array $rows, ?array $totals, array $numbers, string $class = ''): string
    {
        $numbers = array_flip($numbers);
        $first = array_key_first($titles);
        $html = '<table class="rpos-bir-table' . ($class !== '' ? ' ' . $class : '') . '"><thead><tr>';
        foreach ($titles as $key => $title) {
            $html .= '<th scope="col"' . (isset($numbers[$key]) ? ' class="rpos-bir-num"' : '') . '>' . rpos_e($title) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach (array_keys($titles) as $key) {
                $html .= self::cell((string) ($row[$key] ?? ''), isset($numbers[$key]), $key === $first ? 'th' : 'td');
            }
            $html .= '</tr>';
        }
        $html .= '</tbody>';
        if ($totals !== null) {
            $html .= '<tfoot><tr>';
            foreach (array_keys($titles) as $key) {
                $html .= self::cell((string) ($totals[$key] ?? ''), isset($numbers[$key]), $key === $first ? 'th' : 'td');
            }
            $html .= '</tr></tfoot>';
        }

        return $html . '</table>';
    }

    // =========================================================================================================
    // X-Reading and Z-Reading (Annexes D-1, D-2)
    // =========================================================================================================

    // ---- the BIR machine a reading is for (#86)

    /** The shop's machines, the removed ones too (their readings stay): Bir_machines::all(true), from the context */
    private function machines(): array
    {
        return $this->context['machines'] ?? [];
    }

    /** How many machines the shop has (not removed) */
    private function active_machines(): int
    {
        return count(array_filter($this->machines(), static fn (array $m): bool => $m['deleted'] === 0));
    }

    /** The machine of the inputs, or null: the whole shop, worked out from the sales history */
    private function machine(array $in): ?array
    {
        return isset($in['machine']) ? ($this->machines()[$in['machine']] ?? null) : null;
    }

    private function store(): Bir_machines
    {
        return $this->machine_store ??= new Bir_machines($this->db);
    }

    /** A reading or the E-1 asks for a machine: the shop has machines and the form is one of a machine's */
    private function uses_machines(): bool
    {
        return in_array($this->page, ['sales_summary', 'x_reading', 'z_reading'], true) && $this->machines() !== [];
    }

    /** The readings open on this device's machine, else the shop's first machine */
    private function default_machine(): ?int
    {
        $device = $this->context['device'] ?? null;
        if ($device !== null && isset($this->machines()[$device])) {
            return (int) $device;
        }
        foreach ($this->machines() as $id => $m) {
            if ($m['deleted'] === 0) {
                return (int) $id;
            }
        }

        return array_key_first($this->machines());
    }

    /** The header a reading prints (Annex D-1 / D-2): business, operator, address, TIN, then the machine's MIN and S/N */
    private function head_values(?array $machine): array
    {
        $s = $this->shop;

        return [
            'name' => $s->get('company'),
            'operated' => $s->trade_name() !== '' || $s->get('bir_registered_name') !== '' ? $s->registered_name() : '',
            'address' => $s->address(),
            'tin_label' => $s->tin_label(),
            'tin' => $s->tin(),
            'min' => $machine !== null ? (string) $machine['min'] : $s->get('business_min'),
            'sn' => $machine !== null ? (string) $machine['serial_no'] : $s->get('business_sn'),
            'terminal' => $machine !== null ? (string) $machine['name'] : '',
        ];
    }

    /** A reading's top lines from head_values() (a closed Z: as it was when it was closed) */
    private static function tape_head(array $h): string
    {
        $h += ['name' => '', 'operated' => '', 'address' => '', 'tin_label' => 'TIN', 'tin' => '', 'min' => '', 'sn' => '', 'terminal' => ''];
        $none = static fn (string $v): string => rpos_e($v !== '' ? $v : Bir_format::NOT_RECORDED);
        $html = '<div class="rpos-bir-tape-head"><strong>' . rpos_e((string) $h['name']) . '</strong>';
        if ((string) $h['operated'] !== '') {
            $html .= '<div>Operated by: ' . rpos_e((string) $h['operated']) . '</div>';
        }
        $html .= '<div>' . rpos_e((string) $h['address']) . '</div>'
            . '<div>' . rpos_e((string) $h['tin_label']) . ': ' . $none((string) $h['tin']) . '</div>'
            . '<div>MIN: ' . $none((string) $h['min']) . '</div>'
            . '<div>S/N: ' . $none((string) $h['sn']) . '</div>';
        if ((string) $h['terminal'] !== '') {
            $html .= '<div>POS Terminal No.: ' . rpos_e((string) $h['terminal']) . '</div>';
        }

        return $html . '</div>';
    }

    /** What Settings still lacks for a machine's reading (its MIN, its serial number), with the way there */
    private function machine_note(array $machine): array
    {
        $missing = [];
        foreach (['min' => 'rpos_bir_machine_min', 'serial_no' => 'rpos_bir_machine_serial_no'] as $field => $label) {
            if ((string) $machine[$field] === '') {
                $missing[] = Lang::line($label);
            }
        }
        $notes = $this->settings_note(['business_tin' => 'config_business_tin']);
        if ($missing !== []) {
            $link = !empty($this->context['settings']) ? ' <a href="' . rpos_e(rpos_url('config/tab/tax') . '#rpos-machines') . '">' . rpos_t('rpos_bir_open_settings') . '</a>' : '';
            $notes[] = ['warning', rpos_e(Lang::line('rpos_bir_note_machine_settings', (string) $machine['name'], implode(', ', $missing))) . $link];
        }
        if ($machine['deleted'] === 1) {
            $notes[] = ['info', rpos_t('rpos_bir_note_machine_removed', (string) $machine['name'])];
        }

        return $notes;
    }

    /** [first, last] number of these documents (by 'seq', the machine's own number, else the sale id), null without */
    private static function first_last(array $list): array
    {
        $first = null;
        $last = null;
        foreach ($list as $s) {
            $n = $s['seq'] ?? $s['id'];
            if ($first === null || $n < ($first['seq'] ?? $first['id'])) {
                $first = $s;
            }
            if ($last === null || $n > ($last['seq'] ?? $last['id'])) {
                $last = $s;
            }
        }

        return [$first['number'] ?? null, $last['number'] ?? null];
    }

    // ---- the Z-Reading

    /** The Z-Reading's figures for the day, worked out from the sales history, or null without transactions */
    private function z_data(array $in): ?array
    {
        $sales = new Bir_sales($this->db, $this->config);
        $list = $sales->sales($in['day'], $in['day'], $in['location']);
        if ($list === []) {
            return null;
        }
        $row = $sales->days($in['day'], $in['day'], $in['location'], $list)[0];
        $cashups = $in['location'] === null ? $sales->cashups($in['day']) : [];

        return ['row' => $row, 'sales' => $list, 'payments' => $sales->payments($list), 'cashups' => $cashups,
            'start' => $list[0]['time'], 'end' => end($list)['time'], 'machine' => null];
    }

    /**
     * A machine's Z-Reading since its last one (Bir_machines::open): each document's figures as it was issued, the
     * numbers and grand totals from the machine's own counters, the payments of its sales; the drawer from the cash-ups
     * only when the shop has one machine (a cash-up is the shop's, not a machine's)
     */
    private function machine_z_data(array $open): array
    {
        $sales = new Bir_sales($this->db, $this->config);
        $list = $open['events'];
        $row = Bir_sales::day_row(substr($open['to'], 0, 10), $list);
        $number = static fn (?int $n): ?string => $n === null ? null : Bir_machines::number($n);
        foreach (['si' => 'invoice', 'void' => 'void', 'return' => 'return'] as $key => $counter) {
            $row['beg_' . $key] = $number($open['beg_' . $counter]);
            $row['end_' . $key] = $open['beg_' . $counter] !== null ? $number($open['end_' . $counter]) : null;
        }
        $row['acc_beg'] = $open['beg_total'];
        $row['acc_end'] = $open['end_total'];
        $row['reset'] = $open['end_reset'];
        $row['z'] = $open['z'];

        return ['row' => $row, 'sales' => $list, 'payments' => $sales->payments($list),
            'cashups' => $this->active_machines() === 1 ? $sales->cashups_between($open['from'], $open['to']) : [],
            'start' => $open['from'], 'end' => $open['to'], 'machine' => $open['machine'], 'open' => $open];
    }

    /** One X-Reading per cashier of the day (in the order they first sold), of the machine when one is chosen */
    private function x_data(array $in): array
    {
        $sales = new Bir_sales($this->db, $this->config);
        $machine = $this->machine($in);
        $list = $machine !== null
            ? $this->store()->events((int) $machine['machine_id'], $in['day'] . ' 00:00:00', Bir_period::next_day($in['day']) . ' 00:00:00')
            : $sales->sales($in['day'], $in['day'], $in['location']);
        $drawer = $machine !== null ? $this->active_machines() === 1 : $in['location'] === null;
        $by = [];
        $only = $this->context['employee'] ?? null;
        foreach ($list as $s) {
            // #96: a person who may not see the whole shop's sales has their own reading only
            if ($only === null || (int) $s['employee_id'] === (int) $only) {
                $by[$s['employee_id']][] = $s;
            }
        }
        $out = [];
        foreach ($by as $employee => $list) {
            $voids = array_filter($list, static fn (array $s): bool => $s['kind'] === Bir_sales::VOID || $s['kind'] === Bir_sales::VOIDED);
            $returns = array_filter($list, static fn (array $s): bool => $s['kind'] === Bir_sales::RETURN);
            $issued = array_filter($list, static fn (array $s): bool => $s['kind'] === Bir_sales::SALE || $s['kind'] === Bir_sales::VOID);
            [$beg, $end] = self::first_last($issued);
            $out[] = [
                'cashier' => $list[0]['cashier'],
                'start' => $list[0]['time'], 'end' => end($list)['time'],
                'beg' => $beg, 'end_si' => $end,
                'payments' => $sales->payments($list),
                'void' => array_sum(array_column($voids, 'amount')),
                'voids' => array_values($voids),
                'refund' => -array_sum(array_column($returns, 'amount')),
                'cashups' => $drawer ? $sales->cashups($in['day'], (int) $employee) : [],
                'machine' => $machine,
            ];
        }

        return $out;
    }

    private function z_screen(array $in): string
    {
        $machine = $this->machine($in);
        if ($machine !== null) {
            return $this->machine_z_screen($in, $machine);
        }
        $data = $this->z_data($in);
        $notes = $this->settings_note(['business_tin' => 'config_business_tin', 'business_min' => 'config_business_min', 'business_sn' => 'config_business_sn']);
        $notes[] = ['info', rpos_t('rpos_bir_note_reading_computed')];
        $notes[] = $this->drawer_note();
        if ($in['location'] !== null) {
            $notes[] = ['info', rpos_t('rpos_bir_note_cashup_shop')];
        }
        $html = $this->filters($in, $data !== null, false) . $this->notes($notes);

        return $html . ($data === null ? $this->empty_state('rpos_bir_no_sales_day') : '<div class="rpos-bir-tapes">' . $this->z_tape($in, $data) . '</div>');
    }

    /**
     * A machine's Z page: the reading open since its last Z with "Close the day", or a closed one as it was printed,
     * and the machine's closed Z-Readings to reprint
     */
    private function machine_z_screen(array $in, array $machine): string
    {
        $notes = $this->machine_note($machine);
        if ($in['z'] === null) {
            $notes[] = ['info', rpos_t('rpos_bir_note_z_machine')];
        }
        if ($this->active_machines() > 1) {
            $notes[] = ['info', rpos_t('rpos_bir_note_cashup_machines')];
        }
        if ($in['z'] !== null) {
            $z = $this->store()->z($in['z']);
            $notes[] = ['info', rpos_t($z['printed_at'] !== null ? 'rpos_bir_note_z_printed' : 'rpos_bir_note_z_not_printed', Bir_format::date_time($z['printed_at']))];
            $back = '<p class="rpos-bir-more print_hide"><a href="' . rpos_e($this->url(['z' => null] + $in)) . '">' . rpos_t('rpos_bir_z_back_to_open') . '</a></p>';

            return $this->filters($in, true, false) . $this->notes($notes) . $back . '<div class="rpos-bir-tapes">' . $this->stored_z_tape($z, false) . '</div>' . $this->closed_list($in, $machine);
        }
        $open = $this->store()->open((int) $machine['machine_id'], $this->now());

        return $this->filters($in, true, false) . $this->notes($notes)
            . '<div class="rpos-bir-tapes">' . $this->z_tape($in, $this->machine_z_data($open)) . $this->close_form($open) . '</div>' . $this->closed_list($in, $machine);
    }

    /** "Close the day" (POST reports/close_z, with the CSRF token and the Z-counter it closes, so a second click closes nothing) */
    private function close_form(array $open): string
    {
        $machine = $open['machine'];
        if ($machine['deleted'] === 1) {
            return '';
        }
        $html = '<section class="rpos-bir-close print_hide" aria-labelledby="rpos-bir-close-title"><h2 id="rpos-bir-close-title" class="rpos-bir-close-title">' . rpos_t('rpos_bir_z_close_title', (string) $open['z']) . '</h2>'
            . '<p>' . rpos_t('rpos_bir_z_close_help', Bir_format::date_time($open['from']), (string) ($open['z'] + 1)) . '</p>';
        if (empty($this->context['can_close'])) {
            return $html . '<p class="rpos-bir-close-refused">' . rpos_t('rpos_bir_z_close_grant') . '</p></section>';
        }
        $action = rpos_url('reports/close_z');
        $empty = $open['events'] === [] ? ' ' . Lang::line('rpos_bir_z_close_empty') : '';

        return $html . '<form method="post" action="' . rpos_e($action) . '" hx-post="' . rpos_e($action) . '" hx-swap="none" hx-disabled-elt="find button"'
            . ' hx-confirm="' . rpos_e(Lang::line('rpos_bir_z_close_confirm', (string) $open['z'], (string) $machine['name']) . $empty) . '">'
            . rpos_csrf_field()
            . '<input type="hidden" name="machine" value="' . (int) $machine['machine_id'] . '">'
            . '<input type="hidden" name="z" value="' . (int) $open['z'] . '">'
            . '<button type="submit" class="tw-btn tw-btn-primary tw-btn-sm" data-rpos-bir-close><span class="glyphicon glyphicon-lock" aria-hidden="true"></span> ' . rpos_t('rpos_bir_z_close') . '</button>'
            . '</form></section>';
    }

    /** The machine's closed Z-Readings, the latest first, each to see and to print again */
    private function closed_list(array $in, array $machine): string
    {
        $zs = $this->store()->zs((int) $machine['machine_id']);
        $html = '<h2 class="rpos-bir-part">' . rpos_t('rpos_bir_z_closed_list') . '</h2>';
        if ($zs === []) {
            return $html . $this->empty_state('rpos_bir_z_none_closed');
        }
        $titles = ['z' => 'Z Counter No.', 'from' => 'Start Date & Time', 'to' => 'End Date & Time', 'si' => 'Beg. SI # - End. SI #', 'sales' => 'Sales', 'by' => Lang::line('rpos_bir_z_closed_by'), 'open' => ''];
        $rows = [];
        foreach ($zs as $z) {
            $see = $this->url(['z' => (int) $z['z_id']] + $in);
            $print = $this->url(['z' => (int) $z['z_id']] + $in, ['format' => 'print']);
            $rows[] = [
                'z' => (string) $z['z_counter'], 'from' => Bir_format::date_time((string) $z['from_time']), 'to' => Bir_format::date_time((string) $z['to_time']),
                'si' => $z['beg_invoice'] !== null ? Bir_machines::number((int) $z['beg_invoice']) . ' - ' . Bir_machines::number((int) $z['end_invoice']) : Bir_format::NOT_RECORDED,
                'sales' => Bir_format::amount((int) $z['sales']), 'by' => (string) $z['closed_by'],
                'open' => ['<a href="' . rpos_e($see) . '">' . rpos_t('rpos_bir_z_see') . '</a> · <a href="' . rpos_e($print) . '" target="_blank" rel="noopener">' . rpos_t('rpos_bir_print') . '</a>'],
            ];
        }
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr' . ((int) $row['z'] === (int) ($in['z_counter'] ?? 0) ? ' aria-current="true"' : '') . '>';
            foreach ($titles as $key => $title) {
                $cell = $row[$key];
                $body .= is_array($cell) ? '<td class="print_hide">' . $cell[0] . '</td>' : self::cell($cell, in_array($key, ['z', 'sales'], true), $key === 'z' ? 'th' : 'td');
            }
            $body .= '</tr>';
        }
        $head = '';
        foreach ($titles as $key => $title) {
            $head .= '<th scope="col"' . (in_array($key, ['z', 'sales'], true) ? ' class="rpos-bir-num"' : '') . '>' . rpos_e($title) . '</th>';
        }

        return $html . '<div class="rpos-bir-scroll" tabindex="0" role="region" aria-label="' . rpos_t('rpos_bir_z_closed_list') . '"><table class="rpos-bir-table rpos-bir-zs"><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>';
    }

    /**
     * "Close the day" on a machine (POST reports/close_z): in one transaction (BEGIN IMMEDIATE, so no sale comes in
     * between) the reading since the machine's last Z is worked out from its counters, stored as it prints, and the
     * machine's Z-counter steps. Sales after it belong to the next Z. $expected: the Z-counter the page offered to close
     * (a second click, or another manager first, closes nothing: refused, 409).
     * @return int the closed Z's id
     */
    public function close_z(int $machine_id, int $expected, int $by): int
    {
        return (int) $this->db->transaction(function () use ($machine_id, $expected, $by): int {
            $open = $this->store()->open($machine_id, $this->now());
            if ($open === null || $open['machine']['deleted'] === 1) {
                throw new Bir_refusal(Lang::line('rpos_bir_z_no_machine'), 404);
            }
            if ($open['z'] !== $expected) {
                throw new Bir_refusal(Lang::line('rpos_bir_z_already_closed', (string) $expected), 409);
            }
            $in = ['page' => 'z_reading', 'machine' => $machine_id, 'z' => null, 'day' => $this->today(), 'location' => null];
            $figures = ['head' => $this->head_values($open['machine']), 'lines' => $this->z_lines($in, $this->machine_z_data($open))];
            $id = $this->store()->store_z($open, $by, $this->now(), $figures);
            \Radiance\Activity::log($this->db, 'z.closed', 'rpos_z_readings', $id, $open['machine']['name'] . ' · Z ' . $open['z'] . ' · ' . $open['from'] . ' – ' . $this->now(), null,
                ['machine_id' => (int) $open['machine']['machine_id'], 'z_counter' => $open['z'], 'end_invoice' => $open['end_invoice'], 'end_void' => $open['end_void'], 'end_return' => $open['end_return'], 'end_total' => $open['end_total']], $by);
            $this->z_alert($open, $by);

            return $id;
        });
    }

    /**
     * The phone alert of a day closed (#175, core/Push): "Lacson closed the day", "Sales ₱18,450.00 · Z-Reading 12 ·
     * PC 1" (the machine's grand total since its last Z), to the people with Reports, not the one who closed it
     */
    private function z_alert(array $open, int $by): void
    {
        $to = \Radiance\Push::with_grant($this->db, 'reports', [$by]);
        if ($to === []) {
            return;
        }
        $machine = (string) $open['machine']['name'];
        $branch = (string) ($this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = :l', ['l' => (int) ($open['machine']['location_id'] ?? 0)]) ?? '') ?: $machine;
        $sales = \Radiance\Money::format((int) $open['end_total'] - (int) $open['beg_total']);
        $z = (string) $open['z'];
        \Radiance\Push::add($this->db, $to, 'day_closed', static fn (string $l): array => [
            Lang::in($l, 'rpos_push', 'rpos_push_z_title', $branch), Lang::in($l, 'rpos_push', 'rpos_push_z_body', $sales, $z, $machine),
        ], 'reports', 'day_closed-' . (int) $open['machine']['machine_id'], $this->now());
    }

    private function x_screen(array $in): string
    {
        $data = $this->x_data($in);
        $machine = $this->machine($in);
        $notes = $machine !== null ? $this->machine_note($machine) : $this->settings_note(['business_tin' => 'config_business_tin', 'business_min' => 'config_business_min', 'business_sn' => 'config_business_sn']);
        $notes[] = ['info', rpos_t($machine !== null ? 'rpos_bir_note_x_machine' : 'rpos_bir_note_x_cashier')];
        if (($this->context['employee'] ?? null) !== null) {
            $notes[] = ['info', rpos_t('rpos_bir_note_x_own')];
        }
        $notes[] = $this->drawer_note();
        $html = $this->filters($in, $data !== [], false) . $this->notes($notes);
        if ($data === []) {
            return $html . $this->empty_state('rpos_bir_no_sales_day');
        }
        $tapes = '';
        foreach ($data as $x) {
            $tapes .= $this->x_tape($in, $x);
        }

        return $html . '<div class="rpos-bir-tapes">' . $tapes . '</div>';
    }

    /** label / value lines of a reading; a heading is [label, null] */
    private static function tape_lines(array $lines): string
    {
        $html = '<dl class="rpos-bir-tape-lines">';
        foreach ($lines as $line) {
            if ($line === '-') {
                $html .= '<hr>';
                continue;
            }
            [$label, $value] = $line;
            if ($value === null) {
                $html .= '<dt class="rpos-bir-tape-heading">' . rpos_e($label) . '</dt>';
                continue;
            }
            $none = $value === Bir_format::NOT_RECORDED;
            $html .= '<div class="rpos-bir-tape-line"><dt>' . rpos_e($label) . '</dt><dd' . ($none ? ' class="rpos-bir-none" title="' . rpos_t('rpos_bir_not_recorded') . '"' : '') . '>' . rpos_e($value) . '</dd></div>';
        }

        return $html . '</dl>';
    }

    /** The readings' payment lines: CASH, CHEQUE, CREDIT CARD, then any other tender by its own name */
    private static function payment_lines(array $payments): array
    {
        $names = ['Cash' => 'CASH', 'Check' => 'CHEQUE', 'Credit Card' => 'CREDIT CARD', 'Debit Card' => 'DEBIT CARD', \Radiance\Pos\Payment::GIFT_CARD => 'GIFT CERTIFICATE', \Radiance\Pos\Payment::CASH_ADJUSTMENT => 'CASH ROUNDING'];
        $lines = [];
        foreach (['Cash', 'Check', 'Credit Card'] as $type) {
            $lines[] = [$names[$type], Bir_format::amount($payments[$type] ?? 0)];
        }
        foreach ($payments as $type => $amount) {
            if (!in_array($type, ['Cash', 'Check', 'Credit Card'], true)) {
                $lines[] = [$names[$type] ?? strtoupper((string) $type), Bir_format::amount($amount)];
            }
        }
        $lines[] = ['Total Payments:', Bir_format::amount(array_sum($payments))];

        return $lines;
    }

    /** TRANSACTION SUMMARY and SHORT/OVER from the day's closed cash-ups (Bir_sales::drawer), "—" without one */
    private static function drawer_lines(?array $drawer, array $payments, bool $z): array
    {
        $none = Bir_format::NOT_RECORDED;
        $lines = [['TRANSACTION SUMMARY', null]];
        $lines[] = ['Cash In Drawer:', $drawer !== null ? Bir_format::amount($drawer['cash']) : $none];
        $lines[] = ['CHEQUE', $drawer !== null ? Bir_format::amount($drawer['check']) : $none];
        $lines[] = ['CREDIT CARD', $drawer !== null ? Bir_format::amount($drawer['card']) : $none];
        if ($z) {
            $lines[] = ['GIFT CERTIFICATE', Bir_format::amount($payments[\Radiance\Pos\Payment::GIFT_CARD] ?? 0)];
        }
        $lines[] = ['Opening Fund:', $drawer !== null ? Bir_format::amount($drawer['opening']) : $none];
        $lines[] = ['Less Withdrawal:', $drawer !== null ? Bir_format::amount($drawer['withdrawal']) : $none];
        $lines[] = ['Payments Received:', $drawer !== null ? Bir_format::amount($drawer['payments']) : $none];
        $lines[] = '-';
        $lines[] = ['SHORT/OVER:', $drawer !== null ? Bir_format::short_over($drawer['short_over']) : $none];

        return $lines;
    }

    /** The Z-Reading's lines, in Annex D-2's order (a machine's: as they are stored when it is closed) */
    private function z_lines(array $in, array $d): array
    {
        $r = $d['row'];
        $a = [Bir_format::class, 'amount'];
        $none = Bir_format::NOT_RECORDED;
        $discounts = $r['sc_disc'] + $r['pwd_disc'] + $r['naac_disc'] + $r['sp_disc'] + $r['other_disc'];
        $lines = [
            ['Report Date:', Bir_format::date($this->now())], ['Report Time:', substr(Bir_format::date_time($this->now()), 11)],
            ['Start Date & Time:', Bir_format::date_time($d['start'])], ['End Date & Time:', Bir_format::date_time($d['end'])],
            '-',
            ['Beg. SI #:', $r['beg_si'] ?? $none], ['End. SI #:', $r['end_si'] ?? $none],
            ['Beg. VOID #:', $r['beg_void'] ?? '—'], ['End. VOID #:', $r['end_void'] ?? '—'],
            ['Beg. RETURN #:', $r['beg_return'] ?? '—'], ['End. RETURN #:', $r['end_return'] ?? '—'],
            '-',
            ['Reset Counter No.', (string) $r['reset']], ['Z Counter No. :', (string) $r['z']],
            '-',
            ['Present Accumulated Sales:', $a($r['acc_end'])], ['Previous Accumulated Sales:', $a($r['acc_beg'])], ['Sales for the Day:', $a($r['gross'])],
            '-',
            ['BREAKDOWN OF SALES', null],
            ['VATABLE SALES :', $a($r['vatable'])], ['VAT AMOUNT:', $a($r['vat_payable'])], ['VAT EXEMPT SALES:', $a($r['exempt'])], ['ZERO RATED SALES:', $a($r['zero'])],
            '-',
            ['Gross Amount:', $a($r['gross'])], ['Less Discount:', $a($discounts)], ['Less Return:', $a($r['returns'])],
            ['Less Void:', $a($r['voids'])], ['Less VAT Adjustment:', $a($r['vat_adjustment'])],
            ['Net Amount:', $a($r['gross'] - $discounts - $r['returns'] - $r['voids'] - $r['vat_adjustment'])],
            '-',
            ['DISCOUNT SUMMARY', null],
            ['SC Disc. :', $a($r['sc_disc'])], ['PWD Disc. :', $a($r['pwd_disc'])], ['NAAC Disc. :', $a($r['naac_disc'])], ['Solo Parent Disc. :', $a($r['sp_disc'])], ['Other Disc. :', $a($r['other_disc'])],
            '-',
            ['SALES ADJUSTMENT', null], ['VOID :', $a($r['voids'])], ['RETURN :', $a($r['returns'])],
            '-',
            ['VAT ADJUSTMENT', null],
            ['SC TRANS. :', $a($r['sc_vat'])], ['PWD TRANS :', $a($r['pwd_vat'])], ['REG.Disc. TRANS :', $a($r['other_vat'])], ['ZERO-RATED TRANS.:', $a(0)],
            ['VAT on Return:', $a($r['return_vat'])], ['Other VAT Adjustments', $a($r['others_vat'])],
            '-',
        ];

        return array_merge($lines, self::drawer_lines($in['location'] === null ? Bir_sales::drawer($d['cashups']) : null, $d['payments'], true),
            ['-', ['PAYMENTS RECEIVED', null]], self::payment_lines($d['payments']), $this->void_lines($d['sales']));
    }

    /**
     * Under a reading, after BIR's own lines (Annex D-1 / D-2 keep their order and words), each void it counts (#97):
     * its void number (a machine's VOID No., else the sale's POS number), the invoice it voids, the amount, and why
     * (the reason recorded with it; "—" for a void from before the reasons were kept). Nothing when there is none.
     * @param list<array<string, mixed>> $list the reading's sales (Bir_sales / Bir_machines::events)
     */
    private function void_lines(array $list): array
    {
        $voids = array_values(array_filter($list, static fn (array $s): bool => $s['kind'] === Bir_sales::VOIDED || $s['kind'] === Bir_sales::VOID));
        if ($voids === []) {
            return [];
        }
        Lang::load('rpos_void');
        $lines = ['-', ['VOID DETAILS', null]];
        foreach ($voids as $s) {
            $void = $s['kind'] === Bir_sales::VOIDED ? \Radiance\Pos\Voids::latest($this->db, (int) $s['id']) : null;
            $label = isset($s['invoice']) ? 'VOID # ' . $s['number'] . ' / SI # ' . Bir_machines::number((int) $s['invoice']) : 'VOID · ' . $s['number'];
            $lines[] = [$label, Bir_format::amount((int) $s['amount'])];
            $lines[] = ['  Reason:', $void !== null && $void['reason_code'] !== null
                ? Lang::line('rpos_void_reason_' . $void['reason_code']) . ($void['reason_text'] !== '' ? ': ' . $void['reason_text'] : '')
                : Bir_format::NOT_RECORDED];
        }

        return $lines;
    }

    private function z_tape(array $in, array $d): string
    {
        $open = isset($d['open']);

        return '<article class="rpos-bir-tape" aria-label="Z-READING REPORT">' . self::tape_head($this->head_values($d['machine'])) . '<h2 class="rpos-bir-tape-title">Z-READING REPORT</h2>'
            . ($open ? '<p class="rpos-bir-tape-mark">' . rpos_t('rpos_bir_z_open_mark') . '</p>' : '')
            . self::tape_lines($this->z_lines($in, $d))
            . '<p class="rpos-bir-tape-foot">' . rpos_t($open ? 'rpos_bir_tape_machine' : 'rpos_bir_tape_computed') . '</p></article>';
    }

    /** A closed Z as it was printed when it was closed; $reprint: this print is a reprint (Annex F: "REPRINT" on it) */
    private function stored_z_tape(array $z, bool $reprint): string
    {
        $f = $z['figures'];
        $lines = array_map(static fn ($line): array|string => is_array($line) ? [(string) $line[0], $line[1] === null ? null : (string) $line[1]] : '-', $f['lines'] ?? []);

        return '<article class="rpos-bir-tape" aria-label="Z-READING REPORT">' . self::tape_head($f['head'] ?? []) . '<h2 class="rpos-bir-tape-title">Z-READING REPORT</h2>'
            . ($reprint ? '<p class="rpos-bir-tape-mark">REPRINT ' . rpos_e(Bir_format::date_time($this->now())) . '</p>' : '')
            . self::tape_lines($lines)
            . '<p class="rpos-bir-tape-foot">' . rpos_t('rpos_bir_tape_closed', Bir_format::date_time((string) $z['closed_at']), trim($z['first_name'] . ' ' . $z['last_name'])) . '</p></article>';
    }

    private function x_tape(array $in, array $x): string
    {
        $none = Bir_format::NOT_RECORDED;
        $drawer = Bir_sales::drawer($x['cashups']);
        $lines = [
            ['Report Date:', Bir_format::date($this->now())], ['Report Time:', substr(Bir_format::date_time($this->now()), 11)],
            ['Start Date & Time:', Bir_format::date_time($x['start'])], ['End Date & Time:', Bir_format::date_time($x['end'])],
            '-',
            ['Cashier:', $x['cashier']],
            ['Beg. SI #:', $x['beg'] ?? $none], ['End. SI #:', $x['end_si'] ?? $none],
            ['Opening Fund:', $drawer !== null ? Bir_format::amount($drawer['opening']) : $none],
            '-',
            ['PAYMENTS RECEIVED', null],
        ];
        $lines = array_merge($lines, self::payment_lines($x['payments']), [
            '-',
            ['VOID', Bir_format::amount($x['void'])],
            ['REFUND', Bir_format::amount($x['refund'])],
            ['WITHDRAWAL', $drawer !== null ? Bir_format::amount($drawer['withdrawal']) : $none],
            '-',
        ], self::drawer_lines($drawer, $x['payments'], false), $this->void_lines($x['voids'] ?? []));

        return '<article class="rpos-bir-tape" aria-label="X-READING REPORT">' . self::tape_head($this->head_values($x['machine'])) . '<h2 class="rpos-bir-tape-title">X-READING REPORT</h2>' . self::tape_lines($lines)
            . '<p class="rpos-bir-tape-foot">' . rpos_t($x['machine'] !== null ? 'rpos_bir_tape_machine_x' : 'rpos_bir_tape_computed') . '</p></article>';
    }

    // =========================================================================================================
    // 2550Q and 2551Q worksheets
    // =========================================================================================================

    /** The quarter's sales added up as one E-1 day (Bir_sales::day_row), and how many there were */
    private function quarter_sales(array $q): array
    {
        $list = (new Bir_sales($this->db, $this->config))->sales($q['from'], $q['to']);

        return [Bir_sales::day_row($q['from'], $list), $list];
    }

    /** Part I of both returns (items 1 to 14 / 1 to 13): [item, label, value, source] */
    private function part_one(array $q, bool $vat): array
    {
        $s = $this->shop;
        $set = static fn (string $value): array => $value !== '' ? [$value, 'set'] : ['', 'unset'];
        $calendar = $this->start_month() === 1 ? 'Calendar' : 'Fiscal';
        $class = $s->get('bir_taxpayer_class') !== '' ? Lang::line(Bir_shop::CLASSES[$s->get('bir_taxpayer_class')] ?? 'rpos_bir_not_set') : '';
        $lines = [
            ['1', 'For the: Calendar / Fiscal', $calendar, 'set'],
            ['2', 'Year Ended (MM/YYYY)', $q['year_end'], 'pos'],
            ['3', 'Quarter', ['1st', '2nd', '3rd', '4th'][$q['number'] - 1], 'pos'],
        ];
        if ($vat) {
            $lines[] = ['4', 'Return Period (MM/DD/YYYY) From / To', Bir_format::date($q['from']) . ' – ' . Bir_format::date($q['to']), 'pos'];
            $lines[] = ['5', 'Amended Return?', '', 'type'];
            $lines[] = ['6', 'Short Period Return?', '', 'type'];
            $n = 7;
        } else {
            $lines[] = ['4', 'Amended Return?', '', 'type'];
            $lines[] = ['5', 'Number of Sheet/s Attached', '', 'type'];
            $n = 6;
        }
        foreach ([
            ['Taxpayer Identification Number (TIN)', $set($s->tin())],
            ['RDO Code', $set($s->get('bir_rdo_code'))],
            ["Taxpayer's Name", $set($s->registered_name())],
            ['Registered Address', $set($s->address())],
        ] as [$label, [$value, $source]]) {
            $lines[] = [(string) $n++, $label, $value, $source];
        }
        $lines[] = [($n - 1) . 'A', 'ZIP Code', ...$set($s->get('bir_zip_code'))];
        $lines[] = [(string) $n++, 'Contact Number', ...$set($s->get('phone'))];
        $lines[] = [(string) $n++, 'Email Address', ...$set($s->get('email'))];
        if ($vat) {
            $lines[] = [(string) $n++, 'Taxpayer Classification: Micro / Small / Medium / Large', ...$set($class)];
        }
        $lines[] = [(string) $n++, 'Are you availing of tax relief under Special Law or International Tax Treaty?', '', 'type'];
        if (!$vat) {
            $option = $s->get('bir_income_tax_option');
            $lines[] = [(string) $n, 'Income tax rate (individuals, initial quarter only): Graduated income tax rate on net taxable income / 8% income tax rate on gross sales/receipts/others',
                $option !== '' ? Lang::line(Bir_shop::INCOME_TAX[$option] ?? 'rpos_bir_not_set') : '', $option !== '' ? 'set' : 'unset'];
        }

        return $lines;
    }

    /** 2550Q Part II and Part IV: [item, label, A, B, source] (amounts in centavos, null = to type) */
    private function vat_lines(array $q): array
    {
        [$r] = $this->quarter_sales($q);
        $vatable = $r['vatable'];
        $output = \Radiance\Money::round_div($vatable * 12, 100);
        $zero = $r['zero'];
        $exempt = $r['exempt'];
        $total_sales = $vatable + $zero + $exempt;
        $purchases = !empty($this->context['receivings']) ? (new Bir_purchases($this->db))->quarter($q['from'], $q['to']) : null;
        $input = $purchases['vat']['input'] ?? null;
        $lines = [
            ['31', 'VATable Sales / Output Tax Due', $vatable, $output, 'pos'],
            ['32', 'Zero-Rated Sales', $zero, null, 'pos'],
            ['33', 'Exempt Sales', $exempt, null, 'pos'],
            ['34', 'Total Sales & Output Tax Due (Sum of Items 31A to 33A) / (Item 31B)', $total_sales, $output, 'calc'],
            ['35', 'Less: Output VAT on Uncollected Receivables', null, null, 'type'],
            ['36', 'Add: Output VAT on Recovered Uncollected Receivables Previously Deducted', null, null, 'type'],
            ['37', 'Total Adjusted Output Tax Due (Item 34B Less Item 35B Add Item 36B)', null, $output, 'calc'],
            ['38', 'Input Tax Carried Over from Previous Quarter', null, null, 'type'],
            ['39', 'Input Tax Deferred on Capital Goods Exceeding P1 Million from Previous Quarter', null, null, 'type'],
            ['40', 'Transitional Input Tax', null, null, 'type'],
            ['41', 'Presumptive Input Tax', null, null, 'type'],
            ['42', 'Others (Specify)', null, null, 'type'],
            ['43', 'Total (Sum of Items 38B to 42B)', null, 0, 'calc'],
            ['44', 'Domestic Purchases', $purchases['vat']['net'] ?? null, $input, $purchases !== null ? 'pos' : 'hidden'],
            ['45', 'Services Rendered by Non-Residents', null, null, 'type'],
            ['46', 'Importations', null, null, 'type'],
            ['47', 'Others (Specify)', null, null, 'type'],
            ['48', 'Domestic Purchases with No Input Tax', $purchases['non_vat']['amount'] ?? null, null, $purchases !== null ? 'pos' : 'hidden'],
            ['49', 'VAT-Exempt Importations', null, null, 'type'],
            ['50', 'Total Current Purchases/Input Tax (Sum of Items 44A to 49A) / (Sum of Items 44B to 47B)', $purchases !== null ? $purchases['vat']['net'] + $purchases['non_vat']['amount'] : null, $input, 'calc'],
            ['51', 'Total Available Input Tax (Sum of Items 43B and 50B)', null, $input, 'calc'],
        ];
        // Schedule 2: the exempt share of all sales x the input tax, as if none of it were directly attributable
        $attributable = $input !== null && $total_sales > 0 ? \Radiance\Money::round_div($input * $exempt, $total_sales) : null;
        $lines[] = ['52', 'Importation/Purchase of Capital Goods exceeding P1 Million deferred for the succeeding period', null, null, 'type'];
        $lines[] = ['53', 'Input Tax Attributable to VAT Exempt Sales (From Part V - Schedule 2)', null, $attributable, $attributable !== null ? 'suggested' : 'type'];
        $lines[] = ['54', 'VAT Refund/TCC Claimed', null, null, 'type'];
        $lines[] = ['55', 'Input VAT on Unpaid Payables', null, null, 'type'];
        $lines[] = ['56', 'Others (Specify)', null, null, 'type'];
        $lines[] = ['57', 'Total Deductions from Input Tax (Sum of Items 52B to 56B)', null, $attributable ?? 0, 'calc'];
        $lines[] = ['58', 'Add: Input VAT on Settled Unpaid Payables Previously Deducted', null, null, 'type'];
        $lines[] = ['59', 'Adjusted Deductions from Input Tax (Sum of Items 57B and 58B)', null, $attributable ?? 0, 'calc'];
        $allowable = $input !== null ? $input - ($attributable ?? 0) : null;
        $lines[] = ['60', 'Total Allowable Input Tax (Item 51B Less Item 59B)', null, $allowable, 'calc'];
        $lines[] = ['61', 'Net VAT Payable/(Excess Input Tax) (Item 37B Less Item 60B)', null, $allowable !== null ? $output - $allowable : null, 'calc'];

        $net = $allowable !== null ? $output - $allowable : null;
        $part_two = [
            ['15', 'Net VAT Payable/(Excess Input Tax) (From Part IV, Item 61)', null, $net, 'calc'],
            ['16', 'Creditable VAT Withheld (From Part V - Schedule 3, Column D)', null, null, 'type'],
            ['17', 'Advance VAT Payments (From Part V - Schedule 4)', null, null, 'type'],
            ['18', 'VAT paid in return previously filed, if this is an amended return', null, null, 'type'],
            ['19', 'Other Credits/Payment (Specify)', null, null, 'type'],
            ['20', 'Total Tax Credits/Payment (Sum of Items 16 to 19)', null, 0, 'calc'],
            ['21', 'Tax Still Payable/(Excess Credits) (Item 15 Less Item 20)', null, $net, 'calc'],
            ['22', 'Surcharge', null, null, 'type'],
            ['23', 'Interest', null, null, 'type'],
            ['24', 'Compromise', null, null, 'type'],
            ['25', 'Total Penalties (Sum of Items 22 to 24)', null, null, 'type'],
            ['26', 'TOTAL AMOUNT PAYABLE/(Excess Credits) (Sum of Items 21 and 25)', null, $net, 'calc'],
        ];

        return ['lines' => $lines, 'part_two' => $part_two, 'row' => $r, 'purchases' => $purchases, 'output' => $output, 'net' => $net];
    }

    private function vat_screen(array $in): string
    {
        $q = $in['quarter'];
        $data = $this->vat_lines($q);
        $r = $data['row'];
        $notes = $this->settings_note(['business_tin' => 'config_business_tin', 'bir_rdo_code' => 'rpos_bir_setting_rdo_code', 'bir_zip_code' => 'rpos_bir_setting_zip_code', 'bir_taxpayer_class' => 'rpos_bir_setting_taxpayer_class']);
        if ($this->shop->vat_status() === Bir_shop::NON_VAT) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_not_vat_shop')];
        }
        $notes[] = ['info', rpos_t('rpos_bir_note_worksheet')];
        $notes[] = ['info', rpos_t('rpos_bir_note_output_vat', Bir_format::amount($data['output']), Bir_format::amount($r['vat_payable']))];
        $notes = array_merge($notes, $this->purchase_notes($data['purchases']));
        $html = $this->filters($in) . $this->notes($notes);
        $html .= $this->stats([
            [Lang::line('rpos_bir_stat_vatable'), Bir_format::amount($r['vatable'])],
            [Lang::line('rpos_bir_stat_output'), Bir_format::amount($data['output'])],
            [Lang::line('rpos_bir_stat_input'), $data['purchases'] !== null ? Bir_format::amount($data['purchases']['vat']['input']) : Bir_format::NOT_RECORDED],
            [Lang::line('rpos_bir_stat_payable'), $data['net'] !== null ? Bir_format::amount($data['net']) : Bir_format::NOT_RECORDED],
        ]);

        return $html . $this->return_tables($this->part_one($q, true), $data['lines'], true, $data['part_two']);
    }

    /** What the 2550Q's purchases cannot say: no permission, linked mode, unclassified receivings */
    private function purchase_notes(?array $p): array
    {
        if ($p === null) {
            return [['warning', rpos_t('rpos_bir_note_purchases_grant')]];
        }
        $notes = [['info', rpos_t('rpos_bir_note_purchases_vat')]];
        if (!empty($this->context['linked'])) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_linked')];
        }
        if ($p['unclassified']['amount'] !== 0) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_unclassified', Bir_format::amount($p['unclassified']['amount']), (string) count($p['unclassified']['suppliers']),
                Bir_format::amount($p['unclassified']['no_supplier']), (string) $p['unclassified']['no_supplier_count'])];
        }

        return $notes;
    }

    /** Where a worksheet line comes from, in words: this POS, Configuration, calculated, suggested, or to type */
    private static function source_text(string $source): string
    {
        return Lang::line(match ($source) {
            'pos' => 'rpos_bir_source_pos',
            'set' => 'rpos_bir_source_set',
            'unset' => 'rpos_bir_source_unset',
            'calc' => 'rpos_bir_source_calc',
            'suggested' => 'rpos_bir_source_suggested',
            'hidden' => 'rpos_bir_source_hidden',
            default => 'rpos_bir_source_type',
        });
    }

    /** Part I, then the amounts (2550Q: Part II's summary, then Part IV's A / B columns), as tables */
    private function return_tables(array $part_one, array $lines, bool $vat, array $part_two = []): string
    {
        $source = static fn (string $s): string => '<span class="rpos-bir-source rpos-bir-source-' . rpos_e($s) . '">' . rpos_e(self::source_text($s)) . '</span>';
        $html = '<h3 class="rpos-bir-part">Part I – Background Information</h3><div class="rpos-bir-scroll"><table class="rpos-bir-table rpos-bir-return"><thead><tr><th scope="col">' . rpos_t('rpos_bir_item')
            . '</th><th scope="col">' . rpos_t('rpos_bir_description') . '</th><th scope="col">' . rpos_t('rpos_bir_value') . '</th><th scope="col">' . rpos_t('rpos_bir_source') . '</th></tr></thead><tbody>';
        foreach ($part_one as [$item, $label, $value, $s]) {
            $html .= '<tr><th scope="row">' . rpos_e($item) . '</th><td>' . rpos_e($label) . '</td><td>' . rpos_e($value) . '</td><td>' . $source($s) . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
        $table = static function (string $title, array $lines, bool $two) use ($source): string {
            $html = '<h3 class="rpos-bir-part">' . rpos_e($title) . '</h3><div class="rpos-bir-scroll"><table class="rpos-bir-table rpos-bir-return"><thead><tr><th scope="col">'
                . rpos_t('rpos_bir_item') . '</th><th scope="col">' . rpos_t('rpos_bir_description') . '</th>'
                . ($two ? '<th scope="col" class="rpos-bir-num">A</th><th scope="col" class="rpos-bir-num">B</th>' : '<th scope="col" class="rpos-bir-num">' . rpos_t('rpos_bir_amount') . '</th>')
                . '<th scope="col">' . rpos_t('rpos_bir_source') . '</th></tr></thead><tbody>';
            foreach ($lines as [$item, $label, $a, $b, $s]) {
                $html .= '<tr><th scope="row">' . rpos_e($item) . '</th><td>' . rpos_e($label) . '</td>';
                foreach ($two ? [$a, $b] : [$b] as $value) {
                    $html .= '<td class="rpos-bir-num">' . ($value === null ? '' : rpos_e(Bir_format::amount($value))) . '</td>';
                }
                $html .= '<td>' . $source($s) . '</td></tr>';
            }

            return $html . '</tbody></table></div>';
        };
        if ($part_two !== []) {
            $html .= $table('Part II – Total Tax Payable', $part_two, false);
        }

        return $html . $table($vat ? 'Part IV – Details of VAT Computation' : 'Part II – Total Tax Payable', $lines, $vat);
    }

    /** 2551Q: Schedule 1 (ATC PT010 per rate in force) and Part II, with the taxable amount the sales give */
    private function percentage_lines(array $q): array
    {
        [$r, $list] = $this->quarter_sales($q);
        // the gross sales the 3% is on: what the customers owed after every discount on the receipts, less returns
        // (SC, PWD and Solo Parent discounts come off, RR 7-2010 Sec. 7(3), RR 5-2017, RR 1-2023; an NAAC sale's
        // discount does not: "shall be included for purposes of computing the three percent (3%) Percentage Tax",
        // RR 13-2020)
        $by_rate = [];
        foreach ($list as $s) {
            if ($s['kind'] === Bir_sales::VOID) {
                continue;
            }
            // a recorded void (#86) takes back what its sale owed, on the day it was voided
            $rate = $s['day'] >= '2020-07-01' && $s['day'] <= '2023-06-30' ? 100 : 300;
            // only the NAAC discount on the lines its code covered (#99): a discount on the others is an ordinary one
            $owed = $s['amount'] + (($s['code'] ?? '') === 'NAAC' ? ($s['special']['discount'] ?? $s['discount']) : 0);
            $by_rate[$rate] = ($by_rate[$rate] ?? 0) + ($s['kind'] === Bir_sales::VOIDED ? -$owed : $owed);
        }
        if ($by_rate === []) {
            $by_rate[$q['from'] >= '2020-07-01' && $q['from'] <= '2023-06-30' ? 100 : 300] = 0;
        }
        krsort($by_rate);
        $schedule = [];
        $due = 0;
        foreach ($by_rate as $rate => $taxable) {
            $tax = \Radiance\Money::round_div($taxable * $rate, 10000);
            $schedule[] = ['atc' => 'PT010', 'taxable' => $taxable, 'rate' => $rate, 'due' => $tax];
            $due += $tax;
        }
        $lines = [
            ['14', 'Total Tax Due (From Schedule 1 Item 7)', null, $due, 'calc'],
            ['15', 'Creditable Percentage Tax Withheld per BIR Form No. 2307', null, null, 'type'],
            ['16', 'Tax Paid in Return Previously Filed, if this is an Amended Return', null, null, 'type'],
            ['17', 'Other Tax Credit/Payment (specify)', null, null, 'type'],
            ['18', 'Total Tax Credits/Payments (Sum of Items 15 to 17)', null, 0, 'calc'],
            ['19', 'Tax Still Payable/(Overpayment) (Item 14 Less Item 18)', null, $due, 'calc'],
            ['20', 'Surcharge', null, null, 'type'],
            ['21', 'Interest', null, null, 'type'],
            ['22', 'Compromise', null, null, 'type'],
            ['23', 'Total Penalties (Sum of Items 20 to 22)', null, null, 'type'],
            ['24', 'TOTAL AMOUNT PAYABLE/(Overpayment) (Sum of Items 19 and 23)', null, $due, 'calc'],
        ];

        return ['schedule' => $schedule, 'lines' => $lines, 'due' => $due, 'row' => $r, 'vat_rows' => $r['vat'] !== 0];
    }

    private function percentage_screen(array $in): string
    {
        $q = $in['quarter'];
        $data = $this->percentage_lines($q);
        $notes = $this->settings_note(['business_tin' => 'config_business_tin', 'bir_rdo_code' => 'rpos_bir_setting_rdo_code', 'bir_zip_code' => 'rpos_bir_setting_zip_code']);
        if ($this->shop->vat_status() === Bir_shop::VAT) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_vat_shop')];
        } elseif ($data['vat_rows']) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_vat_rows')];
        }
        if ($this->shop->get('bir_income_tax_option') === 'eight_percent') {
            $notes[] = ['warning', rpos_t('rpos_bir_note_eight_percent')];
        }
        $notes[] = ['info', rpos_t('rpos_bir_note_worksheet')];
        $notes[] = ['info', rpos_t('rpos_bir_note_percentage_base')];
        $html = $this->filters($in) . $this->notes($notes);
        $html .= $this->stats([
            [Lang::line('rpos_bir_stat_taxable'), Bir_format::amount(array_sum(array_column($data['schedule'], 'taxable')))],
            [Lang::line('rpos_bir_stat_tax_due'), Bir_format::amount($data['due'])],
        ]);
        $schedule = [];
        foreach ($data['schedule'] as $row) {
            $schedule[] = ['atc' => $row['atc'], 'taxable' => Bir_format::amount($row['taxable']), 'rate' => rtrim(rtrim(number_format($row['rate'] / 100, 2), '0'), '.') . '%', 'due' => Bir_format::amount($row['due'])];
        }
        $total = ['atc' => '7 Total Tax Due (Sum of Items 1 to 6)', 'taxable' => '', 'rate' => '', 'due' => Bir_format::amount($data['due'])];

        return $html . '<h3 class="rpos-bir-part">Schedule 1 – Computation of Tax</h3><div class="rpos-bir-scroll">'
            . $this->plain_table(['atc' => 'Alphanumeric Tax Code (ATC)', 'taxable' => 'Taxable Amount', 'rate' => 'Tax Rate', 'due' => 'Tax Due'], $schedule, $total, ['taxable', 'rate', 'due'])
            . '</div>' . $this->return_tables($this->part_one($q, false), $data['lines'], false);
    }

    // =========================================================================================================
    // 2307 for suppliers
    // =========================================================================================================

    private function certificates_data(array $in): array
    {
        $since = $this->shop->get('bir_twa_since');

        return (new Bir_purchases($this->db))->certificates($in['quarter'], Bir_period::day($since) ?? '', $in['supplier']);
    }

    private function certificates_screen(array $in): string
    {
        $list = $this->certificates_data($in);
        $notes = $this->settings_note(['business_tin' => 'config_business_tin', 'bir_zip_code' => 'rpos_bir_setting_zip_code', 'bir_signatory_name' => 'rpos_bir_setting_signatory_name']);
        if (!$this->shop->withholding_agent()) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_not_twa')];
        } elseif (Bir_period::day($this->shop->get('bir_twa_since')) !== null) {
            $notes[] = ['info', rpos_t('rpos_bir_note_twa_since', Bir_format::date($this->shop->get('bir_twa_since')))];
        }
        $notes[] = ['info', rpos_t('rpos_bir_note_2307_base')];
        if (!empty($this->context['linked'])) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_linked')];
        }
        $missing = count(array_filter($list, static fn (array $c): bool => $c['missing'] !== []));
        if ($missing > 0) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_2307_missing', (string) $missing)];
        }
        $html = $this->filters($in, $list !== []) . $this->notes($notes);
        if ($list === []) {
            return $html . $this->empty_state('rpos_bir_no_receivings');
        }
        $html .= $this->stats([
            [Lang::line('rpos_bir_stat_suppliers'), (string) count($list)],
            [Lang::line('rpos_bir_stat_payments'), Bir_format::amount(array_sum(array_column($list, 'total')))],
            [Lang::line('rpos_bir_stat_withheld'), Bir_format::amount(array_sum(array_column($list, 'tax')))],
        ]);
        [$titles, $rows, $totals] = $this->certificates_display($in, $list, false);

        return $html . '<div class="rpos-bir-scroll" tabindex="0" role="region" aria-label="' . rpos_e($this->title()) . '">' . $this->certificates_table($in, $titles, $rows, $totals, $list) . '</div>';
    }

    /** @return array{0: array<string, string>, 1: list<array<string, string>>, 2: array<string, string>} */
    private function certificates_display(array $in, array $list, bool $csv): array
    {
        $fmt = $csv ? [Bir_format::class, 'csv'] : [Bir_format::class, 'amount'];
        $months = array_map(static fn (string $m): string => (new DateTimeImmutable($m . '-01'))->format('M Y'), $in['quarter']['months']);
        $titles = ['name' => "Payee's Name", 'tin' => 'TIN', 'payee' => Lang::line('rpos_bir_payee_type'), 'atc' => 'ATC',
            'm1' => '1st Month of the Quarter (' . $months[0] . ')', 'm2' => '2nd Month of the Quarter (' . $months[1] . ')', 'm3' => '3rd Month of the Quarter (' . $months[2] . ')',
            'total' => 'Total', 'tax' => 'Tax Withheld for the Quarter', 'regular' => Lang::line('rpos_bir_regular'), 'missing' => Lang::line('rpos_bir_missing')];
        $rows = [];
        $totals = ['name' => Lang::line('rpos_bir_total'), 'm1' => 0, 'm2' => 0, 'm3' => 0, 'total' => 0, 'tax' => 0];
        foreach ($list as $c) {
            foreach ($c['rows'] as $i => $row) {
                $rows[] = [
                    'supplier_id' => (string) $c['supplier_id'],
                    'name' => $i === 0 ? $c['name'] : '',
                    'tin' => $i === 0 ? ($c['tin'] !== '' ? $c['tin'] : ($csv ? '' : Bir_format::NOT_RECORDED)) : '',
                    'payee' => $i === 0 ? match ($c['supplier']['payee_type']) {
                        'I' => Lang::line('rpos_bir_payee_individual'),
                        'C' => Lang::line('rpos_bir_payee_corporation'),
                        default => $csv ? '' : Bir_format::NOT_RECORDED,
                    } : '',
                    'atc' => $row['atc'] !== '' ? $row['atc'] . ' (' . Bir_atc::rate_text($row['atc']) . ')' : ($csv ? '' : Bir_format::NOT_RECORDED),
                    'm1' => $fmt($row['months'][0]), 'm2' => $fmt($row['months'][1]), 'm3' => $fmt($row['months'][2]),
                    'total' => $fmt($row['total']), 'tax' => $fmt($row['tax']),
                    'regular' => $i === 0 ? Lang::line($c['regular'] ? 'rpos_bir_yes' : 'rpos_bir_no') . ' (' . Lang::line('rpos_bir_regular_counts', (string) $c['year_count'], (string) $c['last_year_count']) . ')' : '',
                    'missing' => $i === 0 ? implode(', ', array_map(static fn (string $k): string => Lang::line($k), $c['missing'])) : '',
                ];
                $totals['m1'] += $row['months'][0];
                $totals['m2'] += $row['months'][1];
                $totals['m3'] += $row['months'][2];
                $totals['total'] += $row['total'];
                $totals['tax'] += $row['tax'];
            }
        }
        foreach (['m1', 'm2', 'm3', 'total', 'tax'] as $key) {
            $totals[$key] = $fmt($totals[$key]);
        }

        return [$titles, $rows, $totals];
    }

    private function certificates_table(array $in, array $titles, array $rows, array $totals, array $list): string
    {
        $numbers = array_flip(['m1', 'm2', 'm3', 'total', 'tax']);
        $html = '<table class="rpos-bir-table rpos-bir-certificates"><thead><tr>';
        foreach ($titles as $key => $title) {
            $html .= '<th scope="col"' . (isset($numbers[$key]) ? ' class="rpos-bir-num"' : '') . '>' . rpos_e($title) . '</th>';
        }
        $html .= '<th scope="col"><span class="sr-only">' . rpos_t('rpos_bir_print') . '</span></th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach (array_keys($titles) as $key) {
                $html .= self::cell((string) $row[$key], isset($numbers[$key]), $key === 'name' ? 'th' : 'td');
            }
            $html .= '<td>' . ($row['name'] !== '' ? '<a class="btn btn-default btn-sm rpos-bir-row-print" href="' . rpos_e($this->url($in, ['format' => 'print', 'supplier' => $row['supplier_id']])) . '" target="_blank" rel="noopener"><span class="glyphicon glyphicon-print" aria-hidden="true"></span> 2307</a>' : '') . '</td></tr>';
        }
        $html .= '</tbody><tfoot><tr>';
        foreach (array_keys($titles) as $key) {
            $html .= self::cell((string) ($totals[$key] ?? ''), isset($numbers[$key]), $key === 'name' ? 'th' : 'td');
        }

        return $html . '<td></td></tr></tfoot></table>';
    }

    // =========================================================================================================
    // The annual inventory list (RMC 8-2023 Annex A)
    // =========================================================================================================

    private function inventory_rows(array $in): array
    {
        return (new Bir_inventory($this->db))->rows($in['as_of'], $in['location']);
    }

    private function method_name(): string
    {
        $method = $this->shop->get('bir_inventory_method');
        if ($method === '' && ($this->config['receiving_calculate_average_price'] ?? '0') === '1') {
            // the shop averages the cost of what it receives (Settings > Pangkalahatan): weighted average
            $method = 'weighted_average';
        }

        return Bir_catalog::METHOD_NAMES[$method] ?? '';
    }

    /** @return array{0: list<array<string, string>>, 1: array<string, string>} */
    private function inventory_display(array $rows, bool $csv): array
    {
        $fmt = $csv ? [Bir_format::class, 'csv'] : [Bir_format::class, 'amount'];
        $none = $csv ? '' : Bir_format::NOT_RECORDED;
        $method = $this->method_name();
        $address = $this->shop->address();
        $out = [];
        $total = 0;
        foreach ($rows as $r) {
            $out[] = [
                'code' => $r['code'], 'name' => $r['name'], 'address' => $address !== '' ? $address : $none, 'location_code' => 'O',
                // an archived branch's stock, marked so (#123: "mark archive")
                'remarks' => !empty($r['archived']) ? Lang::line('rpos_bir_location_archived', $r['location']) : $r['location'],
                'method' => $method !== '' ? $method : $none, 'cost' => $fmt($r['cost']),
                'quantity' => $csv ? \Radiance\Money::to_decimal($r['quantity'], 3) : Bir_format::quantity($r['quantity']),
                'unit' => $r['unit'] !== '' ? $r['unit'] : $none, 'weight' => $none, 'total' => $fmt($r['total']),
            ];
            $total += $r['total'];
        }

        return [$out, ['code' => Lang::line('rpos_bir_total'), 'total' => $fmt($total)]];
    }

    private function inventory_screen(array $in): string
    {
        $rows = $this->inventory_rows($in);
        $notes = [];
        if ($this->method_name() === '') {
            $notes = $this->settings_note(['bir_inventory_method' => 'rpos_bir_setting_inventory_method']);
        }
        $notes[] = ['info', rpos_t('rpos_bir_note_inventory')];
        // #123: the stock an archived branch still holds is on the list and in its totals
        $archived = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['location'], array_filter($rows, static fn (array $r): bool => !empty($r['archived'])))));
        if ($archived !== []) {
            $notes[] = ['info', rpos_t('rpos_bir_note_archived_stock', implode(', ', $archived))];
        }
        $negative = count(array_filter($rows, static fn (array $r): bool => $r['quantity'] < 0));
        if ($negative > 0) {
            $notes[] = ['warning', rpos_t('rpos_bir_note_negative_stock', (string) $negative)];
        }
        $html = $this->filters($in, $rows !== [], $rows !== []) . $this->notes($notes);
        if ($rows === []) {
            return $html . $this->empty_state('rpos_bir_no_stock');
        }
        [$display, $totals] = $this->inventory_display($rows, false);
        $html .= $this->stats([
            [Lang::line('rpos_bir_stat_items'), (string) count($rows)],
            [Lang::line('rpos_bir_stat_total_cost'), $totals['total']],
        ]);
        $shown = array_slice($display, 0, 100);
        if (count($display) > 100) {
            $html .= '<p class="rpos-bir-more">' . rpos_t('rpos_bir_first_rows', '100', (string) count($display)) . '</p>';
        }

        return $html . '<div class="rpos-bir-scroll" tabindex="0" role="region" aria-label="' . rpos_e($this->title()) . '">' . $this->plain_table(Bir_catalog::INVENTORY_COLUMNS, $shown, $totals, ['cost', 'quantity', 'total']) . '</div>';
    }

    // =========================================================================================================
    // Prints
    // =========================================================================================================

    /** The print view: BIR's header lines and the form, A4 (E-1 landscape), with a Print button for the screen */
    public function print_html(array $in): string
    {
        [$body, $landscape] = match ($this->page) {
            'sales_summary' => [$this->summary_print($in), true],
            'sales_book' => [$this->book_print($in), true],
            'x_reading' => [$this->x_print($in), false],
            'z_reading' => [$this->z_print($in), false],
            'vat_return' => [$this->return_print($in, true), false],
            'percentage_tax' => [$this->return_print($in, false), false],
            'certificates' => [$this->certificates_print($in), false],
            'inventory_list' => [$this->inventory_print($in), true],
        };
        $reading = in_array($this->page, ['x_reading', 'z_reading'], true);
        $theme = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/views/theme_boot.php');
        $theme = (string) preg_replace('/<\?php.*?\?>/s', '', $theme);

        return '<!doctype html><html lang="' . rpos_e(Lang::code()) . '" id="rpos"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">' . $theme
            . '<title>' . rpos_e($this->shop->get('company') . ' | ' . $this->title($in)) . '</title>'
            . '<link rel="stylesheet" href="' . rpos_asset('css/radiance-base.css') . '">'
            . '<link rel="stylesheet" href="' . rpos_asset('css/rpos-icons.css') . '">'
            . '<link rel="stylesheet" href="' . rpos_asset('css/tailwind.css') . '">'
            . '<link rel="stylesheet" href="' . rpos_asset('css/rpos-bir.css') . '">'
            . '<style>@page { size: A4 ' . ($landscape ? 'landscape' : 'portrait') . '; margin: 10mm; }</style>'
            . '</head><body class="rpos-bir-print' . ($landscape ? ' rpos-bir-print-wide' : '') . '" data-rpos-bir-print="' . rpos_e($this->page) . '">'
            . '<div class="rpos-bir-print-bar print_hide"><a class="btn btn-default btn-sm" href="' . rpos_e($this->url($in)) . '">' . rpos_icon('arrow-left') . rpos_t('rpos_bir_back') . '</a>'
            . '<button type="button" class="tw-btn tw-btn-primary tw-btn-sm rpos-bir-print-now" onclick="' . ($reading ? '(window.RposPrinter ? window.RposPrinter.print(true) : window.print())' : 'window.print()') . '">'
            . '<span class="glyphicon glyphicon-print" aria-hidden="true"></span> ' . rpos_t('rpos_bir_print') . '</button></div>'
            // an X or Z reading goes to a thermal printer too, when this device has one (#383, ts/rpos-printer.ts)
            . '<main class="rpos-bir-paper"' . ($reading ? ' data-rpos-escpos="reading" data-rpos-direct-failed="' . rpos_t('common_direct_print_failed') . '"' : '') . '>' . $body . '</main>'
            . ($reading ? '<script src="' . rpos_asset('js/rpos-escpos.js') . '" defer></script><script src="' . rpos_asset('js/rpos-printer.js') . '" defer></script>' : '')
            . '</body></html>';
    }

    /** The header's machine lines: [Serial No., MIN, POS Terminal No.], a machine's own or the shop's settings */
    private function machine_lines(?array $machine): array
    {
        $s = $this->shop;

        return $machine !== null ? [(string) $machine['serial_no'], (string) $machine['min'], (string) $machine['name']] : [$s->get('business_sn'), $s->get('business_min'), $s->get('bir_terminal_no')];
    }

    /** Annex E-1's nine header lines (also on E-2 to E-5), then the title; $machine: the E-1 of one machine (#86) */
    private function print_head(string $title, string $period, ?array $machine = null): string
    {
        $s = $this->shop;
        [$serial, $min, $terminal] = $this->machine_lines($machine);
        $value = static fn (string $v): string => $v !== '' ? rpos_e($v) : '<span class="rpos-bir-none">' . Bir_format::NOT_RECORDED . '</span>';
        $html = '<header class="rpos-bir-print-head">'
            . '<div class="rpos-bir-print-name">' . $value($s->registered_name()) . '</div>'
            . ($s->trade_name() !== '' ? '<div>' . rpos_e($s->trade_name()) . '</div>' : '')
            . '<div>' . $value($s->address()) . '</div>'
            . '<div>' . rpos_e($s->tin_label()) . ': ' . $value($s->tin()) . '</div>'
            . '<div>' . $value($s->software()) . '</div>'
            . '<div>Serial No.: ' . $value($serial) . '</div>'
            . '<div>Machine Identification Number: ' . $value($min) . '</div>'
            . '<div>POS Terminal No.: ' . $value($terminal) . '</div>'
            . '<div>Date and Time Generated: ' . rpos_e(Bir_format::date_time($this->now())) . '</div>'
            . '<div>User ID: ' . $value((string) ($this->context['user'] ?? '')) . '</div>'
            . '</header>';

        return $html . '<h1 class="rpos-bir-print-title">' . rpos_e($title) . '</h1><p class="rpos-bir-print-period">' . rpos_e($period) . '</p>';
    }

    private function legend(): string
    {
        return '<p class="rpos-bir-legend">' . Bir_format::NOT_RECORDED . ' ' . rpos_t('rpos_bir_not_recorded') . '. ' . rpos_t('rpos_bir_print_computed') . '</p>';
    }

    private function summary_print(array $in): string
    {
        [$display, $totals] = $this->summary_display($this->summary_rows($in), false);

        return $this->print_head('BIR SALES SUMMARY  REPORT', $this->subtitle($in), $this->machine($in)) . $this->summary_table($display, $totals)
            . '<p class="rpos-bir-legend">22 = 17+18+19+20+21 · 23 = 8-22 · 24 = 6-16-8</p>' . $this->legend();
    }

    private function book_print(array $in): string
    {
        $book = Bir_catalog::BOOKS[$in['book']];
        [$display, $totals] = $this->book_display($in['book'], $this->book_rows($in), false);

        return $this->print_head($book['bir'], $this->subtitle($in)) . $this->plain_table($this->book_titles($in['book']), $display, $totals, Bir_catalog::BOOK_MONEY) . $this->legend();
    }

    private function z_print(array $in): string
    {
        $machine = $this->machine($in);
        if ($machine !== null) {
            if ($in['z'] !== null) {
                // the first print of a closed Z is its own; every later one says REPRINT, with when (Annex F). Only a
                // print this site asked for counts as the first: a link from another site (CSRF) shows it as a REPRINT
                // and records nothing, so it cannot use up the first print
                $reprint = self::asked_from_another_site() || $this->store()->printed($in['z'], $this->now());

                return '<div class="rpos-bir-tapes">' . $this->stored_z_tape((array) $this->store()->z($in['z']), $reprint) . '</div>';
            }

            return '<div class="rpos-bir-tapes">' . $this->z_tape($in, $this->machine_z_data((array) $this->store()->open((int) $machine['machine_id'], $this->now()))) . '</div>';
        }
        $data = $this->z_data($in);

        return '<div class="rpos-bir-tapes">' . ($data !== null ? $this->z_tape($in, $data) : $this->empty_state('rpos_bir_no_sales_day')) . '</div>';
    }

    /** The browser says another site sent this request (Sec-Fetch-Site; a browser without it is taken as this site) */
    private static function asked_from_another_site(): bool
    {
        return in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', ['cross-site', 'same-site'], true);
    }

    private function x_print(array $in): string
    {
        $html = '';
        foreach ($this->x_data($in) as $x) {
            $html .= $this->x_tape($in, $x);
        }

        return '<div class="rpos-bir-tapes">' . ($html !== '' ? $html : $this->empty_state('rpos_bir_no_sales_day')) . '</div>';
    }

    private function return_print(array $in, bool $vat): string
    {
        $q = $in['quarter'];
        $title = $vat ? 'BIR Form No. 2550Q – Quarterly Value-Added Tax (VAT) Return (worksheet)' : 'BIR Form No. 2551Q – Quarterly Percentage Tax Return (worksheet)';
        $html = '<h1 class="rpos-bir-print-title">' . rpos_e($title) . '</h1><p class="rpos-bir-print-period">' . rpos_e($this->def['source'] . ' · ' . $this->quarter_name($q)) . '</p>'
            . '<p class="rpos-bir-legend">' . rpos_t('rpos_bir_note_worksheet') . '</p>';
        if ($vat) {
            $data = $this->vat_lines($q);

            return $html . $this->return_tables($this->part_one($q, true), $data['lines'], true, $data['part_two']);
        }
        $data = $this->percentage_lines($q);
        $schedule = [];
        foreach ($data['schedule'] as $row) {
            $schedule[] = ['atc' => $row['atc'], 'taxable' => Bir_format::amount($row['taxable']), 'rate' => rtrim(rtrim(number_format($row['rate'] / 100, 2), '0'), '.') . '%', 'due' => Bir_format::amount($row['due'])];
        }

        return $html . '<h3 class="rpos-bir-part">Schedule 1 – Computation of Tax</h3>'
            . $this->plain_table(['atc' => 'Alphanumeric Tax Code (ATC)', 'taxable' => 'Taxable Amount', 'rate' => 'Tax Rate', 'due' => 'Tax Due'], $schedule,
                ['atc' => '7 Total Tax Due (Sum of Items 1 to 6)', 'due' => Bir_format::amount($data['due'])], ['taxable', 'rate', 'due'])
            . $this->return_tables($this->part_one($q, false), $data['lines'], false);
    }

    private function inventory_print(array $in): string
    {
        [$display, $totals] = $this->inventory_display($this->inventory_rows($in), false);
        $s = $this->shop;

        return '<header class="rpos-bir-print-head"><div class="rpos-bir-print-name">' . rpos_e($s->registered_name()) . '</div></header>'
            . '<h1 class="rpos-bir-print-title">MERCHANDISE/ RAW MATERIALS / GOODS IN PROCESS / FINISHED GOODS INVENTORY</h1>'
            . '<p class="rpos-bir-print-period">As of ' . rpos_e((new DateTimeImmutable($in['as_of']))->format('F j, Y')) . '</p>'
            . $this->plain_table(Bir_catalog::INVENTORY_COLUMNS, $display, $totals, ['cost', 'quantity', 'total'])
            . '<p class="rpos-bir-legend">Note 1: CH = goods on consignment held by the taxpayer; P = parked or related-party goods; O = owned; CO = goods out on consignment.</p>'
            . $this->declaration() . $this->legend();
    }

    /** The inventory list's footer: the perjury declaration and the authorized representative */
    private function declaration(): string
    {
        $s = $this->shop;

        return '<section class="rpos-bir-sign"><p>I declare, under the penalties of perjury, that this list has been made in good faith, verified by me, and to the best of my knowledge and belief, is true and correct.</p>'
            . '<div class="rpos-bir-sign-line">' . rpos_e($s->get('bir_signatory_name') . ($s->get('bir_signatory_title') !== '' ? ', ' . $s->get('bir_signatory_title') : '')) . '</div>'
            . '<div class="rpos-bir-sign-label">Name and Signature of Authorized Representative</div>'
            . '<div class="rpos-bir-sign-line">' . rpos_e(Bir_shop::format_tin($s->get('bir_signatory_tin'))) . '</div><div class="rpos-bir-sign-label">TIN</div></section>';
    }

    /** One 2307 per supplier (each on its own A4 page), or the one asked for */
    private function certificates_print(array $in): string
    {
        $html = '';
        foreach ($this->certificates_data($in) as $c) {
            $html .= $this->certificate($in['quarter'], $c);
        }

        return $html !== '' ? $html : $this->empty_state('rpos_bir_no_receivings');
    }

    /** TIN boxes as the form draws them: 3-3-3-5 */
    private static function tin_boxes(?string $nine, ?string $branch): string
    {
        $groups = $nine !== null ? [substr($nine, 0, 3), substr($nine, 3, 3), substr($nine, 6, 3), $branch ?? '     '] : ['   ', '   ', '   ', '     '];
        $html = '<span class="rpos-bir-tin">';
        foreach ($groups as $i => $group) {
            $html .= ($i > 0 ? '<span class="rpos-bir-tin-dash">-</span>' : '') . '<span class="rpos-bir-boxes">';
            foreach (str_split($group) as $digit) {
                $html .= '<span class="rpos-bir-box">' . rpos_e(trim($digit)) . '</span>';
            }
            $html .= '</span>';
        }

        return $html . '</span>';
    }

    /** BIR Form 2307 (January 2018 ENCS), the shop as payor */
    private function certificate(array $q, array $c): string
    {
        $s = $this->shop;
        [$nine, $branch] = $s->own_tin_parts();
        $field = static fn (string $n, string $label, string $value, string $class = ''): string => '<div class="rpos-bir-field' . ($class !== '' ? ' ' . $class : '') . '"><span class="rpos-bir-field-no">' . rpos_e($n) . '</span><span class="rpos-bir-field-label">' . rpos_e($label) . '</span><span class="rpos-bir-field-value">' . $value . '</span></div>';
        $rows = '';
        $count = 0;
        foreach ($c['rows'] as $row) {
            $rows .= '<tr><td>' . rpos_e($row['atc'] !== '' ? Bir_atc::CODES[$row['atc']]['bir'] : '') . '</td><td>' . rpos_e($row['atc']) . '</td>';
            foreach ($row['months'] as $m) {
                $rows .= '<td class="rpos-bir-num">' . rpos_e($m !== 0 ? Bir_format::amount($m) : '') . '</td>';
            }
            $rows .= '<td class="rpos-bir-num">' . rpos_e(Bir_format::amount($row['total'])) . '</td><td class="rpos-bir-num">' . rpos_e($row['atc'] !== '' ? Bir_format::amount($row['tax']) : '') . '</td></tr>';
            $count++;
        }
        for (; $count < 6; $count++) {
            $rows .= '<tr class="rpos-bir-blank"><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>';
        }
        $months = [0, 0, 0];
        foreach ($c['rows'] as $row) {
            foreach ($row['months'] as $i => $m) {
                $months[$i] += $m;
            }
        }
        $total_row = '<tr class="rpos-bir-total"><th scope="row">Total</th><td></td>';
        foreach ($months as $m) {
            $total_row .= '<td class="rpos-bir-num">' . rpos_e(Bir_format::amount($m)) . '</td>';
        }
        $total_row .= '<td class="rpos-bir-num">' . rpos_e(Bir_format::amount($c['total'])) . '</td><td class="rpos-bir-num">' . rpos_e(Bir_format::amount($c['tax'])) . '</td></tr>';
        $blank_block = str_repeat('<tr class="rpos-bir-blank"><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>', 3)
            . '<tr class="rpos-bir-total"><th scope="row">Total</th><td></td><td></td><td></td><td></td><td></td><td></td></tr>';
        $head = '<thead><tr><th scope="col" class="rpos-bir-wide">%s</th><th scope="col">ATC</th><th scope="col">1st Month of the Quarter</th><th scope="col">2nd Month of the Quarter</th><th scope="col">3rd Month of the Quarter</th><th scope="col">Total</th><th scope="col">Tax Withheld for the Quarter</th></tr></thead>';
        $signatory = trim($s->get('bir_signatory_name') . ($s->get('bir_signatory_title') !== '' ? ', ' . $s->get('bir_signatory_title') : '') . ($s->get('bir_signatory_tin') !== '' ? ' (TIN ' . Bir_shop::format_tin($s->get('bir_signatory_tin')) . ')' : ''));
        $sign = static fn (string $who, string $name): string => '<div class="rpos-bir-sign-block"><div class="rpos-bir-sign-line">' . rpos_e($name) . '</div>'
            . '<div class="rpos-bir-sign-label">Signature over Printed Name of ' . $who . '/' . $who . "'s Authorized Representative/Tax Agent (Indicate Title/Designation and TIN)</div>"
            . '<div class="rpos-bir-sign-row"><span>Tax Agent Accreditation No./Attorney\'s Roll No. (if applicable)</span><span>Date of Issue (MM/DD/YYYY)</span><span>Date of Expiry (MM/DD/YYYY)</span></div></div>';

        return '<article class="rpos-bir-2307">'
            . '<header class="rpos-bir-2307-head"><div class="rpos-bir-2307-form">For BIR Use Only<br>BCS/Item:</div>'
            . '<div class="rpos-bir-2307-agency">Republic of the Philippines<br>Department of Finance<br>Bureau of Internal Revenue</div><div class="rpos-bir-2307-form">BIR Form No.<br><strong>2307</strong><br>January 2018 (ENCS)</div></header>'
            . '<h1 class="rpos-bir-2307-title">Certificate of Creditable Tax Withheld At Source</h1>'
            . $field('1', 'For the Period From (MM/DD/YYYY)', rpos_e(Bir_format::date($q['from'])) . ' <span class="rpos-bir-field-label">To (MM/DD/YYYY)</span> ' . rpos_e(Bir_format::date($q['to'])))
            . '<h2 class="rpos-bir-2307-part">Part I – Payee Information</h2>'
            . $field('2', 'Taxpayer Identification Number (TIN)', self::tin_boxes($c['tin_parts'][0], $c['tin_parts'][1]))
            . $field('3', "Payee's Name (Last Name, First Name, Middle Name for Individual OR Registered Name for Non-Individual)", rpos_e($c['name']), 'rpos-bir-field-stack')
            . '<div class="rpos-bir-field-pair">' . $field('4', 'Registered Address', rpos_e($c['address']), 'rpos-bir-field-stack') . $field('4A', 'ZIP Code', rpos_e($c['zip']), 'rpos-bir-field-stack') . '</div>'
            . $field('5', 'Foreign Address, if applicable', '', 'rpos-bir-field-stack')
            . '<h2 class="rpos-bir-2307-part">Part II – Payor Information</h2>'
            . $field('6', 'Taxpayer Identification Number (TIN)', self::tin_boxes($nine, $branch))
            . $field('7', "Payor's Name (Last Name, First Name, Middle Name for Individual OR Registered Name for Non-Individual)", rpos_e($s->registered_name()), 'rpos-bir-field-stack')
            . '<div class="rpos-bir-field-pair">' . $field('8', 'Registered Address', rpos_e($s->address()), 'rpos-bir-field-stack') . $field('8A', 'ZIP Code', rpos_e($s->get('bir_zip_code')), 'rpos-bir-field-stack') . '</div>'
            . '<h2 class="rpos-bir-2307-part">Part III – Details of Monthly Income Payments and Taxes Withheld</h2>'
            . '<table class="rpos-bir-table rpos-bir-2307-table">' . sprintf($head, 'Income Payments Subject to Expanded Withholding Tax') . '<tbody>' . $rows . $total_row . '</tbody></table>'
            . '<table class="rpos-bir-table rpos-bir-2307-table">' . sprintf($head, 'Money Payments Subject to Withholding of Business Tax (Government &amp; Private)') . '<tbody>' . $blank_block . '</tbody></table>'
            . '<p class="rpos-bir-2307-declare">We declare under the penalties of perjury that this certificate has been made in good faith, verified by us, and to the best of our knowledge and belief, is true and correct, pursuant to the provisions of the National Internal Revenue Code, as amended, and the regulations issued under authority thereof. Further, we give our consent to the processing of our information as contemplated under the *Data Privacy Act of 2012 (R.A. No. 10173) for legitimate and lawful purposes.</p>'
            . $sign('Payor', $signatory)
            . '<p class="rpos-bir-2307-conforme">CONFORME:</p>'
            . $sign('Payee', '')
            . '<p class="rpos-bir-legend print_hide">' . rpos_t('rpos_bir_note_2307_base') . '</p>'
            . '</article>';
    }

    // =========================================================================================================
    // CSV
    // =========================================================================================================

    /** @return array{0: string, 1: string} the file's name and bytes */
    public function csv(array $in): array
    {
        $s = $this->shop;
        [$serial, $min, $terminal] = $this->machine_lines($this->machine($in));
        $head = static fn (): array => [[$s->registered_name()], [$s->address()], [$s->tin_label() . ': ' . $s->tin()], [$s->software()],
            ['Serial No.: ' . $serial], ['Machine Identification Number: ' . $min], ['POS Terminal No.: ' . $terminal]];
        $generated = fn (): array => [['Date and Time Generated: ' . Bir_format::date_time($this->now())], ['User ID: ' . (string) ($this->context['user'] ?? '')]];
        switch ($this->page) {
            case 'sales_summary':
                [$display, $totals] = $this->summary_display($this->summary_rows($in), true);
                $titles = [];
                foreach (Bir_catalog::SUMMARY_COLUMNS as [$label, $n, $group]) {
                    $titles[] = ($group !== '' ? $group . ' - ' : '') . $label . ($n !== '' ? ' ' . Bir_catalog::number($n) : '');
                }
                $rows = array_merge($head(), $generated(), [['BIR SALES SUMMARY  REPORT'], [$this->subtitle($in)], $titles], array_map('array_values', $display), [array_values($totals)]);
                $name = 'bir-sales-summary-' . $in['from'] . '-' . $in['to'];
                break;
            case 'sales_book':
                $book = Bir_catalog::BOOKS[$in['book']];
                [$display, $totals] = $this->book_display($in['book'], $this->book_rows($in), true);
                $rows = array_merge($head(), $generated(), [[$book['bir']], [$this->subtitle($in)], array_values($this->book_titles($in['book']))], array_map('array_values', $display), [array_values($totals)]);
                $name = 'bir-' . $in['book'] . '-sales-book-' . $in['from'] . '-' . $in['to'];
                break;
            case 'vat_return':
            case 'percentage_tax':
                $vat = $this->page === 'vat_return';
                $q = $in['quarter'];
                $rows = [[$vat ? 'BIR Form No. 2550Q (worksheet)' : 'BIR Form No. 2551Q (worksheet)'], [$this->quarter_name($q)], ['Item', 'Description', 'A', 'B', 'Source']];
                foreach ($this->part_one($q, $vat) as [$item, $label, $value, $source]) {
                    $rows[] = [$item, $label, $value, '', self::source_text($source)];
                }
                if (!$vat) {
                    foreach ($this->percentage_lines($q)['schedule'] as $i => $row) {
                        $rows[] = ['Schedule 1 - ' . ($i + 1), $row['atc'] . ' ' . rtrim(rtrim(number_format($row['rate'] / 100, 2), '0'), '.') . '%', Bir_format::csv($row['taxable']), Bir_format::csv($row['due']), self::source_text('pos')];
                    }
                }
                $data = $vat ? $this->vat_lines($q) : $this->percentage_lines($q);
                foreach (array_merge($data['part_two'] ?? [], $data['lines']) as [$item, $label, $a, $b, $source]) {
                    $rows[] = [$item, $label, Bir_format::csv($a), Bir_format::csv($b), self::source_text($source)];
                }
                $name = 'bir-' . ($vat ? '2550q' : '2551q') . '-' . $q['key'];
                break;
            case 'certificates':
                [$titles, $display, $totals] = $this->certificates_display($in, $this->certificates_data($in), true);
                $rows = [['BIR Form No. 2307'], [$this->quarter_name($in['quarter'])], array_values($titles)];
                foreach ($display as $line) {
                    $rows[] = array_map(static fn (string $k): string => (string) ($line[$k] ?? ''), array_keys($titles));
                }
                $rows[] = array_map(static fn (string $k): string => (string) ($totals[$k] ?? ''), array_keys($titles));
                $name = 'bir-2307-' . $in['quarter']['key'];
                break;
            case 'inventory_list':
                [$display, $totals] = $this->inventory_display($this->inventory_rows($in), true);
                $rows = [['NAME OF COMPANY', $s->registered_name()], ['MERCHANDISE/ RAW MATERIALS / GOODS IN PROCESS / FINISHED GOODS INVENTORY'],
                    ['As of ' . (new DateTimeImmutable($in['as_of']))->format('F j, Y')], array_values(Bir_catalog::INVENTORY_COLUMNS)];
                foreach ($display as $line) {
                    $rows[] = array_values($line);
                }
                $rows[] = array_map(static fn (string $k): string => (string) ($totals[$k] ?? ''), array_keys(Bir_catalog::INVENTORY_COLUMNS));
                $rows[] = ['I declare, under the penalties of perjury, that this list has been made in good faith, verified by me, and to the best of my knowledge and belief, is true and correct.'];
                $rows[] = ['Name and Signature of Authorized Representative', trim($s->get('bir_signatory_name') . ' ' . $s->get('bir_signatory_title'))];
                $rows[] = ['TIN', Bir_shop::format_tin($s->get('bir_signatory_tin'))];
                $name = 'bir-inventory-list-' . $in['as_of'];
                break;
            default:
                throw new Bir_refusal(Lang::line('rpos_bir_bad_input'), 404);
        }

        return [$name . '.csv', Bir_format::csv_text($rows)];
    }
}
