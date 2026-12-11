<?php
require_once __DIR__ . '/Report_expenses.php';

use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;

/** A report that cannot be shown for this request: the HTTP status and the person's message */
final class Report_refusal extends RuntimeException
{
    public function __construct(string $message, public int $status = 400)
    {
        parent::__construct($message);
    }
}

/**
 * One report for one person: its inputs (the lists the person may choose from, the values of the URL), the
 * engine's answer, and the page drawn for it: the title and dates, the inputs above the report, the table (Report_table) or the
 * chart (Chartist, ts/rpos-reports.ts), the totals under it with "After tax" under Profit (17ace1a).
 * Needs a database (Db, or any object with select/row/value), the shop's settings (AppConfig) and wording (Lang).
 */
final class Report_page
{
    private array $def;
    private string $kind;
    private Report_format $format;
    private ?array $options = null;
    /** the engine's own time for the last answer (ms), on the page as data-rpos-report-ms */
    private ?float $engine_ms = null;
    /** #211: whether this person sees the shop's expenses in Reports (read once) */
    private ?bool $sees_expenses = null;

    /**
     * @param object $db modules/db Db
     * @param array{db?: string, binary?: string, timeout?: int, snapshots?: string, now?: string} $engine tests: the
     *   engine's database and binary, the snapshot folder, the time
     * @param int|null $own #96: the person (the signed-in one) whose sales alone this report may show, when they may not
     *   see the whole shop's sales (core/Grants::shop_sales): the employee report is theirs, its list holds only them, an
     *   address naming anyone else is refused (403), and a report of the shop's sales is refused; null: no limit
     */
    public function __construct(private string $report, private object $db, private int $person_id, private array $engine = [], private ?int $own = null)
    {
        $def = Report_catalog::get($report);
        if ($def === null) {
            throw new InvalidArgumentException('radiance-pos reports: no report ' . $report);
        }
        $this->def = $def;
        $this->kind = (string) $def['kind'];
        $this->format = Report_format::from_app_config();
    }

    // =========================================================================================================
    // Inputs
    // =========================================================================================================

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->engine['now'] ?? 'now');
    }

    private function date_and_time(): bool
    {
        return AppConfig::get('date_or_time_format', '') !== '';
    }

    /** report_filter_options(): every list this report's inputs offer (the person's own locations only) */
    public function options(): array
    {
        if ($this->options !== null) {
            return $this->options;
        }
        $line = static fn (string $key): string => Lang::line($key);
        $options = [];
        $types = Report_filters::type_options($this->kind, AppConfig::enabled('invoice_enable'), AppConfig::enabled('work_order_enable'), $line);
        if ($types !== []) {
            $options['type'] = $types;
        }
        $module = Report_filters::location_module($this->kind);
        if ($module !== null) {
            $options['location'] = Report_filters::location_options($this->allowed_locations($module), Lang::line('reports_all'));
        }
        if (in_array($this->kind, ['discounts', 'specific_discount'], true)) {
            $options['discount_type'] = ['0' => Lang::line('reports_discount_percent'), '1' => Lang::line('reports_discount_fixed')];
        }
        $entity = $this->def['entity'] ?? null;
        if ($entity !== null) {
            $options['entity'] = $this->entities($entity);
        }
        if ($this->kind === 'customer') {
            $options['payment_type'] = array_map($line, Report_filters::PAYMENT_TYPES);
        }
        if ($this->kind === 'inventory') {
            $options['item_count'] = array_map($line, Report_filters::ITEM_COUNTS);
        }

        return $this->options = $options;
    }

    /**
     * Stock_location::get_allowed_locations($module): the person's locations of that module; an archived one too
     * (#123: its reports stay, for whoever held it), named "(archived)"
     */
    private function allowed_locations(string $module): array
    {
        return self::person_locations($this->db, $this->person_id, $module);
    }

    /**
     * A person's locations of a module for reading (the reports, the BIR forms): granted, the active ones and the
     * archived ones (#123) named "%1 (archived)", by id
     * @return array<int, string>
     */
    public static function person_locations(object $db, int $person_id, string $module): array
    {
        $out = [];
        foreach ($db->select(
            'SELECT DISTINCT s.location_id, s.location_name, s.deleted FROM {stock_locations} s
             JOIN {permissions} p ON p.location_id = s.location_id
             JOIN {grants} g ON g.permission_id = p.permission_id
             WHERE g.person_id = :person AND p.permission_id LIKE :module ORDER BY s.location_id',
            ['person' => $person_id, 'module' => $module . '%']
        ) as $row) {
            $name = (string) $row['location_name'];
            $out[(int) $row['location_id']] = (int) $row['deleted'] !== 0 ? Lang::line('rpos_reports_location_archived', $name) : $name;
        }

        return $out;
    }

    /**
     * Whether a person holds every active stock location of a module that can be granted (Radiance support always
     * does): their "All" of its reports is the whole shop
     */
    public static function holds_every_location(object $db, int $person_id, string $module): bool
    {
        if (\Radiance\Support::is($db, $person_id)) {
            return true;
        }

        return (int) $db->value(
            'SELECT COUNT(*) FROM {permissions} p JOIN {stock_locations} s ON s.location_id = p.location_id AND s.deleted = 0
             WHERE p.permission_id LIKE :module AND NOT EXISTS (SELECT 1 FROM {permissions} q
             JOIN {grants} g ON g.permission_id = q.permission_id
             WHERE q.location_id = p.location_id AND q.permission_id LIKE :held AND g.person_id = :person)',
            ['module' => $module . '%', 'held' => $module . '%', 'person' => $person_id]
        ) === 0;
    }

    /**
     * The engine's `locations` for a report of stock or receivings: someone who holds only some of the shop's
     * locations of its module reads those only, their "All" being all of theirs (the sales reports' "All" is the whole
     * shop's, for whoever may see the whole shop's sales, #96)
     * @return array{locations?: string}
     */
    private function own_locations(string $report, string $kind): array
    {
        $module = str_starts_with($report, 'inventory_') ? 'items' : ($kind === 'receivings' ? 'receivings' : null);
        if ($module === null || self::holds_every_location($this->db, $this->person_id, $module)) {
            return [];
        }

        return ['locations' => implode(',', array_keys($this->allowed_locations($module)))];
    }

    /** The specific reports' first list: customers / employees / suppliers by name (their get_all()), or 0% .. 100% */
    private function entities(string $entity): array
    {
        $out = [];
        if ($entity === 'discount') {
            for ($i = 0; $i <= 100; $i += 10) {
                $out[(string) $i] = $i . '%';
            }

            return $out;
        }
        $sql = match ($entity) {
            'customer' => 'SELECT p.person_id, p.first_name, p.last_name, c.company_name FROM {customers} c JOIN {people} p ON p.person_id = c.person_id WHERE c.deleted = 0 ORDER BY p.last_name, p.person_id',
            'employee' => 'SELECT p.person_id, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.deleted = 0'
                . ($this->own !== null ? ' AND e.person_id = :own' : '') . ' ORDER BY p.last_name, p.person_id',
            default => 'SELECT p.person_id, p.first_name, p.last_name, s.company_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.category = 0 AND s.deleted = 0 ORDER BY s.company_name, p.person_id',
        };
        foreach ($this->db->select($sql, $entity === 'employee' && $this->own !== null ? ['own' => $this->own] : []) as $row) {
            $out[(string) $row['person_id']] = self::entity_name($entity, $row);
        }

        return $out;
    }

    /** "First Last [ Company ]" (customers), "Company (First Last)" (suppliers), "First Last" (employees) */
    public static function entity_name(string $entity, array $row): string
    {
        $name = (string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '');

        return match ($entity) {
            'customer' => $name . (isset($row['company_name']) ? ' [ ' . $row['company_name'] . ' ]' : ''),
            'supplier' => (string) ($row['company_name'] ?? '') . ' (' . $name . ')',
            default => $name,
        };
    }

    /** @return array<string, string> */
    public function defaults(): array
    {
        return Report_filters::defaults($this->kind, $this->options(), Report_filters::today($this->now(), $this->date_and_time()), (int) AppConfig::get('default_sales_discount_type', '0'));
    }

    /** The report's URL path for today (_open_report) */
    public function default_path(): string
    {
        return Report_filters::path($this->report, $this->kind, $this->defaults());
    }

    /**
     * The URL's values, checked
     * @param list<string> $segments
     * @return array<string, string>
     */
    public function values(array $segments): array
    {
        $checked = Report_filters::values($this->kind, $segments, $this->defaults(), $this->options(), $this->date_and_time());
        if ($checked['error'] !== null) {
            throw new Report_refusal(Lang::line($checked['error']), $checked['error'] === 'rpos_reports_location_refused' ? 403 : 400);
        }
        // #96: only their own sales (Reports refuses the shop's reports before this; here again, whoever builds the page)
        if ($this->own !== null) {
            $scope = Report_catalog::sales_scope($this->report);
            if ($scope === 'shop' || ($scope === 'own' && $checked['values']['entity'] !== (string) $this->own)) {
                throw new Report_refusal(Lang::line('rpos_reports_own_sales_only'), 403);
            }
        }
        return $checked['values'];
    }

    /**
     * Whether the report shows "After expenses" under its Profit (#211; owner, 2026-11-02: "kagaya ng tax na suggestive,
     * gumawa den ng parang suggestive minus yung expenses"): a report of the shop's profit (Report_catalog::
     * AFTER_EXPENSES_REPORTS) of completed sales, or completed sales and returns (not quotes, work orders, cancelled
     * sales or returns alone), opened by someone who sees the whole shop's sales (#96) and holds the Expenses report's
     * grant (the shop's expenses are shown in Reports only with it)
     */
    public function shows_after_expenses(array $values): bool
    {
        if (!Report_catalog::shows_after_expenses($this->report) || $this->own !== null
            || !in_array((string) ($values['type'] ?? ''), Report_catalog::AFTER_EXPENSES_TYPES, true)) {
            return false;
        }

        return $this->sees_expenses ??= Grants::has($this->db, $this->person_id, Report_catalog::EXPENSES_PERMISSION);
    }

    /**
     * The expenses taken off for "After expenses" (#211, Report_expenses): the report's dates, its branch (My Dashboard:
     * the whole shop, as its figures are; each of its rows its own branch's, after_expenses_rows)
     * @return array{amount: int, count: int}
     */
    private function expenses(array $values): array
    {
        $location = $this->report === 'summary_dashboards' ? 'all' : (string) ($values['location'] ?? 'all');

        return (new Report_expenses($this->db))->total((string) $values['start'], (string) $values['end'], $this->date_and_time(), $location === '' ? 'all' : $location);
    }

    /**
     * My Dashboard (#211): each branch's row its own "After expenses" (its profit less the expenses recorded for it), kept
     * on the row (_after_expenses, at the profit's scale); the shop-wide expenses come off the total only. A row's branch
     * is found by its name (the engine's rows carry the location's name)
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function after_expenses_rows(array $answer, array $values): array
    {
        $by = (new Report_expenses($this->db))->by_branch((string) $values['start'], (string) $values['end'], $this->date_and_time());
        $named = [];
        foreach ($this->db->select('SELECT location_id, location_name FROM {stock_locations}') as $l) {
            $named[(string) $l['location_name']] = ($named[(string) $l['location_name']] ?? 0) + (int) ($by[(int) $l['location_id']] ?? 0);
        }
        $scale = (int) ($this->profit_column($answer)['scale'] ?? 2);
        foreach ($answer['rows'] ?? [] as $i => $row) {
            if (is_array($row) && isset($row['profit']) && is_numeric($row['profit'])) {
                $answer['rows'][$i]['_after_expenses'] = (int) $row['profit'] - Report_expenses::at_scale($named[(string) ($row['stock_location'] ?? '')] ?? 0, $scale);
            }
        }

        return $answer;
    }

    /** The Profit column of an answer (its scale and format), as the totals write it */
    private function profit_column(array $answer): array
    {
        foreach ($answer['summary_columns'] ?? $answer['columns'] ?? [] as $c) {
            if (($c['key'] ?? '') === 'profit') {
                return $c;
            }
        }

        return ['key' => 'profit', 'kind' => 'money', 'scale' => 2, 'format' => 'currency'];
    }

    // =========================================================================================================
    // The engine
    // =========================================================================================================

    /**
     * The engine's answer for these values (Reports::run: 2 threads, roll-ups on). A failure becomes a refusal
     * with the person's wording; a report too large for PHP's memory a page saying so (the shutdown handler)
     * @return array<string, mixed>
     */
    public function run(array $values): array
    {
        $params = Report_filters::engine_params($this->report, $this->kind, $values, $this->now()->format('Y-m-d H:i:s'))
            + $this->own_locations($this->report, $this->kind);
        self::room_for_big_answers();
        try {
            $answer = \Radiance\Reports::run($this->report, $params, $this->engine['db'] ?? null, $this->engine['binary'] ?? null, $this->engine['timeout'] ?? null);
            $this->engine_ms = is_numeric($answer['timing_ms'] ?? null) ? (float) $answer['timing_ms'] : null;
            // #211: "After expenses": the expenses of the same dates and branch go with the answer (and so with its snapshot:
            // the table's pages and the print read the same figure)
            if ($this->shows_after_expenses($values)) {
                $answer['_expenses'] = $this->expenses($values);
                if ($this->report === 'summary_dashboards') {
                    $answer = $this->after_expenses_rows($answer, $values);
                }
            }

            return $answer;
        } catch (\RuntimeException $e) {
            error_log('radiance-pos reports ' . $this->report . ': ' . $e->getMessage());
            throw new Report_refusal(self::failure_message($e->getMessage()), 503);
        }
    }

    /** The person's wording of an engine failure (core/Reports.php's messages) */
    public static function failure_message(string $message): string
    {
        $reason = match (true) {
            str_contains($message, 'exec() is disabled') => Lang::line('rpos_reports_exec_disabled'),
            str_contains($message, 'not installed'), str_contains($message, 'could not start') => Lang::line('rpos_reports_engine_missing'),
            str_contains($message, 'no shop database') => Lang::line('rpos_reports_no_database'),
            str_contains($message, 'took longer than') => Lang::line('rpos_reports_timeout', (string) \Radiance\Reports::TIMEOUT_SECONDS),
            default => Lang::line('rpos_reports_engine_error', (string) preg_replace('/^radiance-pos reports: [a-z_]+ failed \(exit \d+\): /', '', $message)),
        };

        return Lang::line('rpos_reports_failed') . ' ' . $reason;
    }

    /**
     * A detailed report of a big shop decodes to a few hundred MB in PHP (a year of hss: 323 MB): the limit is raised
     * for the report (where the host allows it), and running out still ends in a page that says so
     */
    private static function room_for_big_answers(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit !== -1 && $limit < 1536 * 1048576 && function_exists('ini_set')) {
            @ini_set('memory_limit', '1536M');
        }
        // room for the page below: at the limit the last allocation fails wherever it falls, so the handler starts by
        // giving back memory kept for it (inside PHP's own chunks, so the page's small strings fit without a new one)
        $reserve = str_repeat("\0", 256 * 1024);
        register_shutdown_function(static function () use (&$reserve): void {
            $reserve = null;
            $error = error_get_last();
            if ($error === null || !in_array($error['type'], [E_ERROR, E_CORE_ERROR], true) || !str_contains((string) $error['message'], 'memory size')) {
                return;
            }
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            if (!headers_sent()) {
                http_response_code(507);
                header('Content-Type: text/html; charset=utf-8');
            }
            echo '<!doctype html><html lang="' . rpos_e(Lang::code()) . '"><head><meta charset="utf-8"><title>' . rpos_t('module_reports') . '</title>'
                . '<link rel="stylesheet" href="' . rpos_asset('css/radiance-base.css') . '"><link rel="stylesheet" href="' . rpos_asset('css/tailwind.css') . '"></head>'
                . '<body id="rpos"><div class="tw-container"><div class="tw-alert tw-alert-danger" style="margin:24px 0">' . rpos_t('rpos_reports_too_large')
                . '</div><p><a href="' . rpos_e(rpos_url('reports')) . '">' . rpos_t('module_reports') . '</a></p></div></body></html>';
        });
    }

    private static function bytes(string $text): int
    {
        $text = trim($text);
        if ($text === '' || $text === '-1') {
            return -1;
        }
        $unit = strtolower(substr($text, -1));
        $n = (int) $text;

        return match ($unit) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    // =========================================================================================================
    // Pages
    // =========================================================================================================

    /** The title the layout puts in the window's title bar */
    public function title_for_layout(): string
    {
        return Lang::line('module_reports');
    }

    /** The report's own title (the specific reports: the customer's, employee's or supplier's name, or "10% Discount Report") */
    public function title(array $values): string
    {
        $entity = $this->def['entity'] ?? null;
        if ($entity === null) {
            return Lang::line((string) $this->def['title']);
        }
        $report = Lang::line('reports_report');
        if ($entity === 'discount') {
            return $values['entity'] . '% ' . Lang::line('reports_discount') . ' ' . $report;
        }
        $table = $entity === 'customer' ? '{customers}' : ($entity === 'employee' ? '{employees}' : '{suppliers}');
        $company = $entity === 'employee' ? 'NULL AS company_name' : 'x.company_name';
        $row = $this->db->row("SELECT p.first_name, p.last_name, $company FROM {people} p JOIN $table x ON x.person_id = p.person_id WHERE p.person_id = :id", ['id' => (int) $values['entity']]) ?? [];

        return match ($entity) {
            'supplier' => self::entity_name('supplier', $row) . ' ' . $report,
            default => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')) . ' ' . $report,
        };
    }

    /** _get_subtitle_report(): the dates in the shop's format; Item ratings its week; the other inventory reports none */
    public function subtitle(array $values): string
    {
        if ($this->report === 'inventory_rating') {
            $now = $this->now();

            return Lang::line('rpos_reports_rating_subtitle', $now->modify('-7 days')->format('Y-m-d'), $now->format('Y-m-d'));
        }
        if (!in_array('start', Report_filters::layout($this->kind), true)) {
            return '';
        }
        $format = AppConfig::get('dateformat', 'm/d/Y') . ($this->date_and_time() ? ' ' . AppConfig::get('timeformat', 'h:i:s A') : '');
        $show = static fn (string $d): string => date($format, strtotime($d) ?: 0);

        return $show($values['start']) . ' - ' . $show($values['end']);
    }

    /**
     * The whole page for a request's segments: the report, or (with the same title and inputs) what went wrong
     * @param list<string> $segments
     */
    public function html(array $segments): string
    {
        try {
            $values = $this->values($segments);
        } catch (Report_refusal $e) {
            http_response_code($e->status);

            return $this->failure_html($this->defaults(), $e->getMessage(), $this->def['view'] === 'graphical');
        }
        try {
            $answer = $this->run($values);
        } catch (Report_refusal $e) {
            http_response_code($e->status);

            return $this->failure_html($values, $e->getMessage(), $this->def['view'] === 'graphical');
        }
        if ($this->def['view'] === 'graphical') {
            return $this->graphical_html($values, $answer);
        }
        try {
            [$token, $snapshot] = $this->keep($answer, $values);
        } catch (Report_refusal $e) {
            http_response_code($e->status);

            return $this->failure_html($values, $e->getMessage(), false);
        }
        unset($answer);
        $snapshot['_token'] = $token;

        return $this->tabular_html($values, $snapshot);
    }

    /**
     * The answer kept for its page (Report_snapshot); a cache folder that cannot be written is a refusal with a reason
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function keep(array $answer, array $values): array
    {
        try {
            return $this->snapshots()->save($answer, $this->meta($values, $answer));
        } catch (\RuntimeException $e) {
            error_log('radiance-pos reports ' . $this->report . ': ' . $e->getMessage());
            throw new Report_refusal(Lang::line('rpos_reports_failed') . ' ' . $e->getMessage(), 503);
        }
    }

    private function snapshots(): Report_snapshot
    {
        return new Report_snapshot($this->engine['snapshots'] ?? Report_snapshot::default_dir());
    }

    private function meta(array $values, array $answer): array
    {
        return [
            'report' => $this->report,
            'person' => $this->person_id,
            'values' => $values,
            'path' => Report_filters::path($this->report, $this->kind, $values),
            'any_rewards' => !empty($answer['rewards']),
        ];
    }

    /**
     * A snapshot of this person for this report, with its token
     * @return array<string, mixed>|null
     */
    public function load_snapshot(mixed $token): ?array
    {
        $snapshot = $this->snapshots()->load($token, $this->person_id);
        if ($snapshot === null || ($snapshot['_meta']['report'] ?? '') !== $this->report) {
            return null;
        }
        // #96: a snapshot made before the person was limited to their own sales (of someone else's) is not used
        if ($this->own !== null && (Report_catalog::sales_scope($this->report) === 'shop'
            || (Report_catalog::sales_scope($this->report) === 'own' && (string) ($snapshot['_meta']['values']['entity'] ?? '') !== (string) $this->own))) {
            return null;
        }
        $snapshot['_token'] = (string) $token;

        return $snapshot;
    }

    /**
     * The report again from the engine, kept as a new snapshot (a rows request whose snapshot is gone, or a refresh
     * after the sale or receiving was edited from the report)
     * @param list<string> $segments
     */
    public function snapshot_for(array $segments): array
    {
        $values = $this->values($segments);
        $answer = $this->run($values);
        [$token, $snapshot] = $this->keep($answer, $values);
        $snapshot['_token'] = $token;

        return $snapshot;
    }

    private function table(array $snapshot): Report_table
    {
        $line = static fn (string $key): string => Lang::line($key);
        $locations = [];
        if (!empty($this->def['location_columns'])) {
            foreach (is_array($snapshot['locations'] ?? null) ? $snapshot['locations'] : [] as $id => $name) {
                $locations[(string) $id] = (string) $name;
            }
        }
        $columns = Report_table::resolve($this->def['columns'], $snapshot['columns'] ?? [], $line, $locations);
        $details = null;
        if (isset($this->def['details'])) {
            $by_key = [];
            foreach ($snapshot['detail_columns'] ?? [] as $column) {
                $by_key[(string) $column['key']] = $column;
            }
            $details = [];
            foreach ($this->def['details'] as [$key, $title]) {
                $details[] = ['key' => $key, 'title_text' => Lang::line($title), 'engine' => $by_key[$key] ?? ['key' => $key, 'kind' => 'text']]
                    + ($key === 'quantity' && isset($by_key['receiving_quantity']) ? ['pack_engine' => $by_key['receiving_quantity']] : []);
            }
            if (isset($this->def['attributes'])) {
                foreach ($this->attribute_definitions((int) $this->def['attributes']) as $id => $name) {
                    $details[] = ['key' => 'attribute_' . $id, 'attribute' => (string) $id, 'title_text' => $name, 'engine' => ['key' => 'attribute_' . $id, 'kind' => 'text']];
                }
            }
        }
        $edit = null;
        if (($this->def['edit'] ?? null) === 'sales' && Grants::has($this->db, $this->person_id, 'reports_sales')) {
            $edit = static fn (array $row): string => Table_list::dialog_link(rpos_url('sales/edit/' . (int) $row['id']), Lang::line('sales_update'), '<span class="glyphicon glyphicon-edit"></span>',
                ['submit' => Lang::line('common_submit')] + ((int) ($row['sale_status'] ?? 0) === 2 ? ['restore' => Lang::line('common_restore')] : ['delete' => Lang::line('common_delete')]), 'a', 'modal-dlg print_hide');
        } elseif (($this->def['edit'] ?? null) === 'receivings' && Grants::has($this->db, $this->person_id, 'receivings_edit')) {
            // a receiving's Edit / Delete: "Change or delete receivings" (#199), not the report's own grant
            $edit = static fn (array $row): string => Table_list::dialog_link(rpos_url('receivings/edit/' . (int) $row['id']), Lang::line('receivings_update'), '<span class="glyphicon glyphicon-edit"></span>',
                ['submit' => Lang::line('common_submit'), 'delete' => Lang::line('common_delete')], 'a', 'modal-dlg print_hide');
        }
        $links = null;
        if ($this->report === 'detailed_receivings') {
            // each receiving's DR (#205): its number after the reference, opening its draft
            require_once dirname(__DIR__) . '/receiving_drafts/lib/Dr_links.php';
            Lang::load('rpos_drafts');
            $dr = new Dr_links($this->db);
            $title = Lang::line('rpos_drafts_panel_open');
            $links = ['reference', static function (array $rows) use ($dr, $title): array {
                $out = [];
                try {
                    $numbers = $dr->numbers(array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $rows));
                } catch (\Throwable $e) {
                    // the report never fails for its DR links: the rows show without them
                    error_log('radiance-pos reports detailed_receivings: the DR links were not read: ' . $e->getMessage());
                    $numbers = [];
                }
                foreach ($numbers as $id => $drs) {
                    $out[(string) $id] = implode('', array_map(static fn (array $d): string => ' <a href="' . rpos_e(rpos_url('receiving_drafts/show/' . $d['draft_id'])) . '" class="rpos-report-dr" title="' . rpos_e($title) . '">'
                        . rpos_e('DR ' . (trim($d['dr_no']) !== '' ? $d['dr_no'] : '#' . $d['draft_id'])) . '</a>', $drs));
                }

                return $out;
            }];
        }

        // #211: My Dashboard, each branch's row its own "After expenses" under its profit
        $after = null;
        if (isset($snapshot['_expenses']) && $this->report === 'summary_dashboards') {
            $column = $this->profit_column($snapshot);
            $title = Lang::line('rpos_reports_after_expenses_row_title');
            $after = ['profit', fn (array $row): string => isset($row['_after_expenses'])
                ? '<small class="rpos-after-expenses" title="' . rpos_e($title) . '">' . rpos_t('rpos_reports_after_expenses') . ' ' . rpos_e($this->format->summary($column, $row['_after_expenses'])) . '</small>' : ''];
        }

        return new Report_table([
            'id' => 'report_' . $this->report,
            'url' => rpos_url('reports/rows'),
            'export_url' => rpos_url('reports/export'),
            'storage_key' => (string) $this->person_id,
            'page_size' => (int) AppConfig::get('lines_per_page', '25'),
            'columns' => $columns,
            'details' => $details,
            'edit' => $edit,
            'no_rows' => Lang::line('reports_no_reports_to_display'),
            'rewards' => AppConfig::enabled('customer_reward_enable'),
            'any_rewards' => !empty($snapshot['_meta']['any_rewards']),
            'uniqueid' => isset($this->def['details']) || $this->report === 'specific_supplier' ? 'id' : '',
        ] + ($links !== null ? ['links' => $links] : []) + ($after !== null ? ['after' => $after] : []), $this->format);
    }

    /** Attribute::get_definitions_by_flags(): the attributes a detailed report shows after its lines' columns */
    private function attribute_definitions(int $flag): array
    {
        $out = [];
        foreach ($this->db->select("SELECT definition_id, definition_name FROM {attribute_definitions} WHERE (definition_flags & $flag) <> 0 AND deleted = 0 AND definition_type <> 'GROUP' ORDER BY definition_id") as $row) {
            $out[(int) $row['definition_id']] = (string) $row['definition_name'];
        }

        return $out;
    }

    /** One page of the table's rows from a snapshot */
    private function table_page(Report_table $table, array $snapshot, array $get): array
    {
        $page = $table->page($snapshot['rows'] ?? [], $get);
        $page['details'] = [];
        if (isset($this->def['details'])) {
            $ids = array_map(static fn (array $r): string => (string) ($r['id'] ?? ''), $page['rows']);
            $page['details'] = $this->snapshots()->details((string) $snapshot['_token'], $snapshot, $ids);
        }

        return $page;
    }

    private function tabular_html(array $values, array $snapshot): string
    {
        $table = $this->table($snapshot);
        $page = $this->table_page($table, $snapshot, $_GET);
        $hidden = ['snapshot' => (string) $snapshot['_token'], 'path' => (string) $snapshot['_meta']['path']];
        $html = $this->head_html($values)
            . '<div id="table_holder" class="radiance-report-table">' . $table->render($this->filters_html($values), $hidden, $page) . '</div>'
            . $this->summary_html($snapshot, 'report_summary', false)
            . $this->default_columns_script($table);

        return $this->wrap($html, $values);
    }

    /** The rows request's answer: the body, the state, and (out of band) the new snapshot's token and totals */
    public function rows_html(array $snapshot, array $get, bool $fresh): string
    {
        $table = $this->table($snapshot);
        $html = $table->rows_response($this->table_page($table, $snapshot, $get));
        if ($fresh) {
            $html .= '<input type="hidden" name="snapshot" id="' . $table->id() . '-snapshot" value="' . rpos_e((string) $snapshot['_token']) . '" hx-swap-oob="true">'
                . $this->summary_html($snapshot, 'report_summary', true);
        }

        return $html;
    }

    /**
     * Every row in the order asked, the columns the person shows ($get['columns'], else the visible ones), as the
     * page prints them
     * @return array{0: list<string>, 1: iterable<list<string>>}
     */
    public function export_rows(array $snapshot, array $get): array
    {
        $table = $this->table($snapshot);
        $columns = $this->shown_columns($table, $get);
        $rows = $snapshot['rows'] ?? [];
        $state = $table->state($get, count($rows));
        $positions = $table->order($rows, $state);
        $titles = array_map(static fn (array $c): string => (string) $c['title_text'], $columns);
        $lines = (static function () use ($positions, $rows, $columns, $table): Generator {
            foreach ($positions as $p) {
                $line = [];
                foreach ($columns as $column) {
                    $line[] = $table->cell($column, $rows[$p]);
                }
                yield $line;
            }
        })();

        // a report without rows exports bootstrap-table's message row; a detailed report's message cell goes
        // with the detail column (a row of empty cells), so it exports no row
        $no_rows = $rows === [] && ($this->def['view'] ?? '') !== 'details' ? Lang::line('reports_no_reports_to_display') : null;

        return [$titles, $lines, $no_rows];
    }

    /** @return list<array<string, mixed>> */
    private function shown_columns(Report_table $table, array $get): array
    {
        $wanted = is_string($get['columns'] ?? null) && $get['columns'] !== '' ? explode(',', $get['columns']) : null;

        return array_values(array_filter($table->columns(), static fn (array $c): bool => $wanted === null ? (bool) $c['visible'] : in_array($c['key'], $wanted, true)));
    }

    /** The table to print: every row in the order asked, the columns shown, the totals; prints itself */
    public function printable_html(array $snapshot, array $get): string
    {
        $values = $snapshot['_meta']['values'] ?? $this->defaults();
        [$titles, $lines] = $this->export_rows($snapshot, $get);
        $e = static fn (string $t): string => rpos_e($t);
        ob_start(); ?>
<!doctype html>
<html lang="<?= $e(Lang::code()) ?>" id="rpos">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $e(AppConfig::get('company') . ' | ' . $this->title($values)) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght;500;600;700&display=swap">
    <link rel="stylesheet" href="<?= rpos_asset('css/radiance-base.css') ?>">
    <link rel="stylesheet" href="<?= rpos_asset('css/tailwind.css') ?>">
    <link rel="stylesheet" href="<?= rpos_asset('css/rpos-reports.css') ?>">
</head>
<body class="rpos-report-print">
    <div class="wrapper"><div class="tw-container">
    <p class="rpos-report-print-company"><?= $e(AppConfig::get('company')) ?></p>
    <div id="page_title"><?= $e($this->title($values)) ?></div>
    <div id="page_subtitle"><?= $e($this->subtitle($values)) ?></div>
    <table class="table table-bordered rpos-report-print-table">
        <thead><tr><?php foreach ($titles as $title) : ?><th><?= $e($title) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($lines as $line) : ?>
            <tr><?php foreach ($line as $cell) : ?><td><?= $e($cell) ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= $this->summary_html($snapshot, 'report_summary', false) ?>
    <p class="print_hide rpos-report-print-actions"><button type="button" class="tw-btn tw-btn-info tw-btn-sm" onclick="window.print()"><?= rpos_icon('print') ?><?= rpos_t('common_print') ?></button></p>
    </div></div>
    <script>window.addEventListener('load', function () { window.print(); });</script>
</body>
</html>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * A graphical report: its totals, then its dashboard (Report_dashboard: a few charts that each answer one question,
     * owner 2026-10-25 "all graphical reports."), with a link to the same report as a table
     */
    private function graphical_html(array $values, array $answer): string
    {
        $name = substr($this->report, strlen('graphical_summary_'));
        $table = 'summary_' . $name;
        $table_url = '';
        if (Report_catalog::get($table) !== null && $name !== 'payments') {
            $segments = array_map(static fn (string $k): string => rawurlencode((string) ($values[$k] ?? '')), Report_filters::layout($this->kind));
            $table_url = rpos_url('reports/' . $table . '/' . implode('/', $segments));
        }
        // #114, #211: the expenses report is the whole shop's, every branch's and the shop-wide ones together: said once,
        // where a comparison would be (each branch's own come off its profit in the sales reports' "After expenses")
        $no_branch = $name === 'expenses_categories' && $this->branch_plan() !== null
            ? '<p class="rpos-rd-note">' . rpos_t('rpos_reports_chart_expenses_no_branch') . '</p>' : '';
        $html = $this->head_html($values)
            . '<div class="rpos-report-filters-box" id="report_filters_box" data-rpos-table="report_filters_box">' . $this->filters_html($values) . '</div>'
            . $this->summary_html($answer, 'chart_report_summary', false) . $no_branch
            . (new Report_dashboard($name, $answer, $this->format, $table_url, $this->branches($name, $values, $answer)))->html();

        return $this->wrap($html, $values, true);
    }

    /**
     * #114 (owner, 2026-10-25: "pede ba na ma compare ko ito sa ibang branch??? kapag naka pili ang lahat. accumalated +
     * yung isa isa branch"): with every location chosen, each of the person's own selling branches beside the
     * accumulated report (Report_branches). For a person who sees the whole shop's sales (#96: anyone else never opens
     * these reports), with two or more of their own locations that have ever sold, and only when every location that
     * sold in the period is theirs (owner, 2026-10-26, of someone holding only some: "no comparison at all"; a deleted
     * location that sold in the period is no one's):
     * - the reports of sales: the engine once more per branch, for that location, as the report shows it when the branch
     *   is chosen; only when the page's figures are the same whole as the sales report's (what the branches add up to);
     * - taxes, sales taxes and payment types: the engine's own split by location (by_location, one run), as the
     *   engine's reports/branches.rs gives it; an engine without it leaves the page as it was.
     * A branch that cannot be read leaves the page as it was (logged).
     */
    private function branches(string $name, array $values, array $answer): ?Report_branches
    {
        if (!in_array($name, Report_branches::REPORTS, true) || ($values['location'] ?? '') !== 'all' || Report_filters::location_module($this->kind) !== 'sales') {
            return null;
        }
        $plan = $this->branch_plan();
        if ($plan === null) {
            return null;
        }
        $ids = array_column($plan['branches'], 'id');
        $has_rows = static fn (?array $answer): bool => is_array($answer) && array_filter($answer['rows'] ?? [], static fn ($r): bool => is_array($r) && empty($r['_separator'])) !== [];
        $split = in_array($name, Report_branches::SPLIT, true);
        try {
            $located = [];
            if (in_array($name, Report_branches::BY_LOCATION, true)) {
                $by = $this->run_as($this->report, $values, ['by_location' => true]);
                if (!is_array($by['by_location'] ?? null) || !Report_branches::same_whole(is_array($answer['summary'] ?? null) ? $answer['summary'] : [], is_array($by['summary'] ?? null) ? $by['summary'] : [])) {
                    return null;
                }
                foreach ($by['by_location'] as $id => $part) {
                    if (!in_array((int) $id, $ids, true)) {
                        if (($part['rows'] ?? []) !== []) {
                            return null;
                        }
                        continue;
                    }
                    $located[(int) $id] = ['columns' => $by['columns'] ?? [], 'rows' => $part['rows'] ?? [], 'summary' => $part['summary'] ?? null];
                }
            }
            $all = [];
            $sales = [];
            $own = [];
            if (in_array($name, Report_branches::SALES, true)) {
                $all = $name === 'sales' ? $answer : $this->run_as('graphical_summary_sales', $values);
                if (!Report_branches::same_whole(is_array($answer['summary'] ?? null) ? $answer['summary'] : [], is_array($all['summary'] ?? null) ? $all['summary'] : [])) {
                    return null;
                }
                foreach ($plan['others'] as $id) {
                    $other = $this->run_as('graphical_summary_sales', ['location' => (string) $id] + $values);
                    if (($other['rows'] ?? []) !== []) {
                        return null;
                    }
                }
                foreach ($plan['branches'] as $b) {
                    $at = ['location' => (string) $b['id']] + $values;
                    $sales[$b['id']] = $this->run_as('graphical_summary_sales', $at);
                    if ($split) {
                        $own[$b['id']] = $this->run_as($this->report, $at);
                    }
                }
            }
        } catch (\RuntimeException $e) {
            error_log('radiance-pos reports ' . $this->report . ' by branch: ' . $e->getMessage());

            return null;
        }
        // an archived branch only where it sold in the period (#123)
        $branches = array_values(array_filter($plan['branches'], static fn (array $b): bool => !$b['archived']
            || $has_rows($sales[$b['id']] ?? null) || $has_rows($located[$b['id']] ?? null)));
        if (count($branches) < 2) {
            return null;
        }
        $kept = array_flip(array_column($branches, 'id'));
        // #211: "After expenses": each branch's profit less its own expenses, the shop-wide ones a line of their own
        // (Transactions and the breakdowns, the reports whose branches are the sales report's)
        $expenses = $all !== [] && $this->shows_after_expenses($values)
            ? (new Report_expenses($this->db))->by_branch((string) $values['start'], (string) $values['end'], $this->date_and_time()) : null;

        return new Report_branches($branches, $all, array_intersect_key($sales, $kept), array_intersect_key($own, $kept), array_intersect_key($located, $kept), $expenses);
    }

    /**
     * The person's selling branches (Report_branches::plan): their own sales locations that have ever sold, two or more,
     * and the shop's other locations that have; null: no comparison (fewer, or not the whole shop's sales, #96)
     */
    private function branch_plan(): ?array
    {
        if ($this->own !== null) {
            return null;
        }
        return Report_branches::plan($this->allowed_locations('sales'), $this->sold_locations(), Grants::shop_sales($this->db, $this->person_id));
    }

    /**
     * Every location id a sale line has, with whether it is deleted (an id no longer among the stock locations counts as
     * deleted): one index seek per location (sales_items__item_location), not a read of every line
     * @return list<array{location_id: int|string, deleted: int|string}>
     */
    private function sold_locations(): array
    {
        return $this->db->select('WITH RECURSIVE sold(id) AS (SELECT MIN(item_location) FROM {sales_items}
                UNION ALL SELECT (SELECT MIN(si.item_location) FROM {sales_items} si WHERE si.item_location > sold.id) FROM sold WHERE sold.id IS NOT NULL)
            SELECT sold.id AS location_id, COALESCE(l.deleted, 1) AS deleted, l.location_name FROM sold LEFT JOIN {stock_locations} l ON l.location_id = sold.id
            WHERE sold.id IS NOT NULL ORDER BY sold.id');
    }

    /** The engine's answer of another report (or this one) for these values, as run() asks it, with $more params */
    private function run_as(string $report, array $values, array $more = []): array
    {
        $kind = (string) (Report_catalog::get($report)['kind'] ?? $this->kind);
        $params = $more + Report_filters::engine_params($report, $kind, $values, $this->now()->format('Y-m-d H:i:s')) + $this->own_locations($report, $kind);

        return \Radiance\Reports::run($report, $params, $this->engine['db'] ?? null, $this->engine['binary'] ?? null, $this->engine['timeout'] ?? null);
    }

    private function failure_html(array $values, string $message, bool $graphical): string
    {
        $html = $this->head_html($values)
            . '<div class="rpos-report-filters-box" id="report_filters_box" data-rpos-table="report_filters_box">' . $this->filters_html($values) . '</div>'
            . '<div class="tw-alert tw-alert-danger rpos-report-failed" role="alert" data-rpos-report-failed>' . rpos_e($message) . '</div>';

        return $this->wrap($html, $values, $graphical);
    }

    private function head_html(array $values): string
    {
        // a report with the date range field shows its dates there; the line under the title stays for paper only
        // (owner, 2026-10-23: "its already displayyed in saklaw ng petsa its redundant")
        $paper_only = in_array('dates', Report_filters::visible($this->kind), true) ? ' radiance-print-only' : '';

        // the way back to the Reports page above every report's title, as the BIR forms have it (owner, 2026-10-25:
        // "pls add back to report to all reports."; #88); not on paper. Beside the title, the report's other views (#187)
        return '<p class="rpos-report-back print_hide phone:tw-px-[15px]"><a href="' . rpos_e(rpos_url('reports')) . '"><span class="glyphicon glyphicon-chevron-left" aria-hidden="true"></span> ' . rpos_t('module_reports') . '</a></p>'
            . '<div class="rpos-report-titlebar"><div id="page_title" class="phone:tw-px-[15px] phone:tw-leading-tight">' . rpos_e($this->title($values)) . '</div>'
            . $this->views_html($values) . '</div>'
            . '<div id="page_subtitle" class="phone:tw-px-[15px] phone:tw-leading-tight' . $paper_only . '">' . rpos_e($this->subtitle($values)) . '</div>';
    }

    /**
     * The Graph / Table / Detail toggle (#187): this report's other views this person opens (Report_catalog::views), each
     * opening with the same dates, branch and inputs where it has them (else its own defaults: the first customer of a
     * Detail, as a bare link opens it); this one marked as the one shown. Nothing when the report has one view.
     */
    public function views_html(array $values): string
    {
        $views = Report_catalog::views($this->report, $this->grants(), $this->own === null);
        if (count($views) < 2 || !in_array($this->report, $views, true)) {
            return '';
        }
        $icons = ['graph' => 'chart-column', 'table' => 'th', 'detail' => 'list'];
        $html = '<nav class="rpos-rx-views print_hide" aria-label="' . rpos_t('rpos_reports_views') . '">';
        foreach ($views as $view => $report) {
            $face = rpos_icon($icons[$view]) . '<span>' . rpos_t('rpos_reports_view_' . $view) . '</span>';
            $html .= $report === $this->report
                ? '<span class="rpos-rx-view is-on" aria-current="page">' . $face . '</span>'
                : '<a class="rpos-rx-view" href="' . rpos_e(rpos_url($this->view_path($report, $values))) . '">' . $face . '</a>';
        }

        return $html . '</nav>';
    }

    /**
     * Another view's address with this one's inputs (#187): the dates, the branch, the kind of sale and the rest that both
     * show (Report_filters::visible); what only the other shows takes its own default (its first customer, employee,
     * supplier or discount, today's dates where this one has none)
     */
    public function view_path(string $report, array $values): string
    {
        $def = Report_catalog::get($report);
        if ($def === null) {
            return 'reports/' . $report;
        }
        $kind = (string) $def['kind'];
        $fields = static function (string $kind): array {
            $out = [];
            foreach (Report_filters::visible($kind) as $field) {
                array_push($out, ...($field === 'dates' ? ['start', 'end'] : [$field]));
            }

            return $out;
        };
        $next = (new self($report, $this->db, $this->person_id, $this->engine, $this->own))->defaults();
        foreach (array_intersect($fields($this->kind), $fields($kind)) as $field) {
            if (isset($values[$field])) {
                $next[$field] = (string) $values[$field];
            }
        }
        return Report_filters::path($report, $kind, $next);
    }

    /** @return list<string> the person's permission ids (Report_catalog::may_open) */
    private function grants(): array
    {
        // a report of a feature the admin has off for the shop (#326, core/Features: Expenses) is no one's while it's off
        return array_values(array_filter(array_map(static fn (array $r): string => (string) $r['permission_id'],
            $this->db->select('SELECT permission_id FROM {grants} WHERE person_id = :person ORDER BY permission_id', ['person' => $this->person_id])),
            static fn (string $permission): bool => \Radiance\Features::permission_on($permission)));
    }

    /** The page's stylesheets and scripts around its content (the dialogs' own scripts where the report edits) */
    private function wrap(string $html, array $values, bool $graphical = false): string
    {
        $head = '<link rel="stylesheet" href="' . rpos_asset('css/rpos-reports.css') . '">';
        $tail = '';
        if (($this->def['edit'] ?? null) === 'sales') {
            $head .= '<link rel="stylesheet" href="' . rpos_asset('css/rpos-sales.css') . '">';
            $tail .= '<script src="' . rpos_asset('js/rpos-sales-manage.js') . '" defer></script>';
        } elseif (($this->def['edit'] ?? null) === 'receivings') {
            $head .= '<link rel="stylesheet" href="' . rpos_asset('css/rpos-receivings.css') . '">';
            $tail .= '<script src="' . rpos_asset('js/rpos-receivings.js') . '" defer></script>';
        }
        $tail .= '<script src="' . rpos_asset('js/rpos-reports.js') . '" defer></script>';

        $ms = $this->engine_ms !== null ? ' data-rpos-report-ms="' . round($this->engine_ms, 1) . '"' : '';

        return $head . '<div class="rpos-report-page" data-rpos-report-page="' . rpos_e($this->report) . '"' . $ms . '>' . $html . '</div>' . $tail;
    }

    /**
     * The totals under the report (tabular.php / tabular_details.php / graphical.php): each summary figure, and under
     * Profit the smaller After tax figure as the engine gives it (none where the page printed none)
     */
    private function summary_html(array $answer, string $id, bool $oob): string
    {
        $summary = is_array($answer['summary'] ?? null) ? $answer['summary'] : [];
        $html = '<div id="' . $id . '" class="radiance-report-stats"' . ($oob ? ' hx-swap-oob="true"' : '') . '>';
        foreach ($answer['summary_columns'] ?? [] as $column) {
            $key = (string) $column['key'];
            if ($key === 'profit_after_tax' || !array_key_exists($key, $summary)) {
                continue;
            }
            $html .= '<div class="radiance-stat"><span class="radiance-stat-label">' . rpos_t('reports_' . $key) . '</span><span class="radiance-stat-value">'
                . rpos_e($this->format->summary($column, $summary[$key])) . '</span>';
            if ($key === 'profit' && isset($summary['profit_after_tax'])) {
                $after = ['key' => 'profit_after_tax', 'kind' => 'money', 'scale' => (int) ($column['scale'] ?? 2), 'format' => 'currency'];
                foreach ($answer['summary_columns'] as $c) {
                    if ($c['key'] === 'profit_after_tax') {
                        $after = $c;
                    }
                }
                $html .= '<span class="radiance-stat-sub">' . rpos_t('radiance_profit_after_tax') . ' ' . rpos_e($this->format->summary($after, $summary['profit_after_tax'])) . '</span>';
            }
            if ($key === 'profit' && ($line = $this->after_expenses($answer)) !== null) {
                $html .= '<span class="radiance-stat-sub rpos-after-expenses" title="' . rpos_e($line['title']) . '">' . rpos_t('rpos_reports_after_expenses') . ' ' . rpos_e($line['value']) . '</span>';
            }
            $html .= '</div>';
        }

        return $html . '</div>';
    }

    /**
     * "After expenses" under Profit (#211), a guide as "After tax" is: Profit less the expenses of the same dates and branch
     * (Report_expenses), written as the report writes its Profit; never with the tax, and Profit itself is the engine's
     * (sales - cost). null where it is not shown (shows_after_expenses) or the report has no Profit
     * @return array{value: string, title: string, amount: int}|null
     */
    public function after_expenses(array $answer): ?array
    {
        $expenses = $answer['_expenses'] ?? null;
        $summary = is_array($answer['summary'] ?? null) ? $answer['summary'] : [];
        if (!is_array($expenses) || !array_key_exists('profit', $summary)) {
            return null;
        }
        $column = $this->profit_column($answer);
        $amount = Report_expenses::at_scale((int) $expenses['amount'], (int) ($column['scale'] ?? 2));
        $net = (int) $summary['profit'] - $amount;

        return ['value' => $this->format->summary($column, $net), 'amount' => $net,
            'title' => Lang::line('rpos_reports_after_expenses_title', $this->format->summary($column, $amount))];
    }

    /**
     * The report's inputs above it: the date range with its presets, then each list,
     * holding this report's values; changing one opens the report with it (ts/rpos-reports.ts builds the URL
     * from the layout). One stock location: no location list.
     */
    private function filters_html(array $values): string
    {
        $visible = Report_filters::visible($this->kind);
        if ($visible === []) {
            return '';
        }
        $options = $this->options();
        $entity_label = ['customer' => 'reports_customer', 'employee' => 'reports_employee', 'supplier' => 'reports_supplier', 'discount' => 'reports_discount'];
        $labels = [
            'type' => Lang::line($this->kind === 'receivings' ? 'reports_receiving_type' : 'reports_sale_type'),
            'entity' => isset($this->def['entity']) ? Lang::line($entity_label[$this->def['entity']]) : '',
            'discount_type' => Lang::line('reports_discount_type'),
            'payment_type' => Lang::line('reports_payment_type'),
            'location' => Lang::line('reports_stock_location'),
            'item_count' => Lang::line('reports_item_count'),
        ];
        $html = '<form id="report_filters" class="radiance-report-filters print_hide" onsubmit="return false" aria-label="' . rpos_t('reports_report_input') . '"'
            . ' data-rpos-report-filters data-base="' . rpos_e(rpos_url('reports/' . $this->report)) . '"'
            . ' data-layout="' . rpos_e((string) json_encode(Report_filters::layout($this->kind))) . '"'
            . ' data-values="' . rpos_e((string) json_encode($values, JSON_UNESCAPED_UNICODE)) . '">';
        foreach ($visible as $name) {
            if ($name === 'dates') {
                $html .= '<div class="radiance-report-filter radiance-report-filter-dates"><label for="daterangepicker">' . rpos_t('reports_date_range') . '</label>'
                    . $this->date_range($values['start'], $values['end']) . '</div>';
            } elseif ($name === 'location' && count($options['location'] ?? []) <= 2) {
                continue;
            } elseif (!empty($options[$name])) {
                $html .= '<div class="radiance-report-filter"><label for="report_filter_' . $name . '">' . rpos_e($labels[$name]) . '</label>'
                    . '<select name="' . $name . '" id="report_filter_' . $name . '" class="tw-input tw-input-sm" data-rpos-local="1">';
                foreach ($options[$name] as $value => $text) {
                    $html .= '<option value="' . rpos_e((string) $value) . '"' . ((string) $value === (string) ($values[$name] ?? '') ? ' selected="selected"' : '') . '>' . rpos_e($text) . '</option>';
                }
                $html .= '</select></div>';
            }
        }
        return $html . '</form>';
    }

    /**
     * The date range field (modules/table's: the daterangepicker with its preset ranges and two calendars); with
     * the shop reporting by date and time the ranges run from 00:00:00 to 23:59:59 and the calendars take a time
     */
    private function date_range(string $start, string $end): string
    {
        $with_time = $this->date_and_time();
        $ranges = [];
        foreach (Items_list::date_ranges($this->now()->setTime(0, 0), (int) AppConfig::get('financial_year', '1')) as $key => [$from, $to]) {
            $ranges[Lang::line($key)] = $with_time ? [$from . ' 00:00:00', $to . ' 23:59:59'] : [$from, $to];
        }

        return Table_list::date_range($start, $end, $ranges, AppConfig::get('dateformat', 'm/d/Y'), $with_time ? AppConfig::get('timeformat', 'h:i:s A') : '',
            ['local' => true, 'aria' => Lang::line('reports_date_range'), 'width' => null]);
    }

    /**
     * Comments starts hidden (8496173): before modules/table's script reads the column choices, a column hidden by
     * default that the person never chose is written as hidden (localStorage[employee]["rpos-table:<list>"][field])
     */
    private function default_columns_script(Report_table $table): string
    {
        $hidden = [];
        foreach ($table->columns() as $column) {
            if (!$column['visible']) {
                $hidden[] = $column['key'];
            }
        }
        if ($hidden === []) {
            return '';
        }

        return '<script>(function () { try { var key = ' . json_encode((string) $this->person_id) . ', list = ' . json_encode('rpos-table:' . $table->id())
            . ', hidden = ' . json_encode($hidden) . '; var all = JSON.parse(localStorage.getItem(key) || "{}"); all[list] = all[list] || {};'
            . ' hidden.forEach(function (f) { if (!(f in all[list])) { all[list][f] = false; } }); localStorage.setItem(key, JSON.stringify(all)); } catch (e) {} })();</script>';
    }
}
