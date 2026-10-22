<?php
require_once dirname(__DIR__, 2) . '/table/Table_query.php';
require_once dirname(__DIR__, 2) . '/table/Table_list.php';
require_once __DIR__ . '/Office_rules.php';

/**
 * What the four office screens share (RadOSPOS Secure_Controller.php and the manage/form pattern of Giftcards,
 * Expenses, Expenses_categories and Cashups): the list page, its rows (HTMX) and its CSV, and the plumbing every
 * handler runs first: the module's grant (Employee::has_module_grant: the module or one of its permissions), POST for
 * a write (modules/guard has already checked its CSRF token). Not a module of its own (no Office_screen.php route):
 * modules/giftcards, expenses, expenses_categories and cashups extend it.
 */
abstract class Office_screen extends Trongate
{
    protected ?Db $db = null;
    protected int $person_id = 0;
    /** the CSV export is running (a list leaves its Total row out) */
    protected bool $exporting = false;

    /** giftcards | expenses | expenses_categories | cashups: the URL, the grant, the language prefix */
    abstract protected function module_id(): string;

    /** The language files the screen reads, in OSPOS's load order (a later file's line wins) */
    abstract protected function language_files(): array;

    /** The list for a request (modules/table) */
    abstract protected function list(array $get): Table_list;

    /** The page around the list: the title bar, the list with its toolbar, what sits under it, the dialog */
    abstract protected function page(Table_list $list, array $result): array;

    public function index(): void
    {
        $this->open();
        $list = $this->list($_GET);
        $result = $list->fetch($this->db(), $_GET);
        $this->templates->radiance(['title' => \Radiance\Lang::line('module_' . $this->module_id())] + $this->page($list, $result) + [
            'view_module' => $this->module_id(),
            'view_file' => 'manage',
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    /** GET: the rows again (search, sort, page, filters) */
    public function search(): void
    {
        $this->open();
        $this->rows($_GET);
    }

    /** GET: every row of the current filter as CSV */
    public function export(): void
    {
        $this->open();
        $this->exporting = true;
        $this->list($_GET)->csv($this->db(), $_GET);
    }

    /** The rows for $get (the list's own request, or a toolbar POST that sent the list's form along) */
    protected function rows(array $get): void
    {
        $list = $this->list($get);
        echo $list->body($list->fetch($this->db(), $get), true);
    }

    // ------------------------------------------------------------------ plumbing

    /** Every request: the module's grant (Secure_Controller), a POST for a write. Loads the wording. */
    protected function open(bool $write = false): void
    {
        foreach (array_merge(['common', 'error', 'bootstrap_tables', 'datepicker', 'rpos_table'], $this->language_files(), ['rpos_office']) as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!\Radiance\Grants::has_module($this->db(), $this->person_id, $this->module_id())) {
            $this->refuse(\Radiance\Lang::line('error_no_permission_module') . ' ' . \Radiance\Lang::line('module_' . $this->module_id()));
        }
    }

    /** 403 with a reason: a toast for HTMX, plain text otherwise */
    protected function refuse(string $message, int $status = 403): never
    {
        http_response_code($status);
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
            header('HX-Reswap: none');
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo $message;
        }
        exit;
    }

    protected function db(): Db
    {
        return $this->db ??= new Db();
    }

    /** The id in <module>/<method>/{id} (Trongate keeps the query string on the last segment) */
    protected function segment_id(): ?int
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];

        return ctype_digit($segment) && (int) $segment > 0 ? (int) $segment : null;
    }

    /** @return list<int> the ticked rows (ids[]) */
    protected function posted_ids(array $source): array
    {
        $ids = [];
        foreach (is_array($source['ids'] ?? null) ? $source['ids'] : [] as $id) {
            if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** HTMX events (HX-Trigger), plain ASCII JSON: a header is read as Latin-1 */
    protected function trigger(array $events): void
    {
        header('HX-Trigger: ' . json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP));
    }

    /** A success: the toast, the list again with the row lit up, the dialog closed */
    protected function saved(string $message, int $id): void
    {
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => $message],
            'rpos-table-refresh' => ['table' => $this->module_id(), 'highlight' => (string) $id],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    /** After a delete from the toolbar: the toast, then the list again with the filters the button sent */
    protected function deleted(bool $success, string $message): void
    {
        $this->trigger(['rpos-toast' => ['type' => $success ? 'success' : 'danger', 'message' => $message]]);
        $this->rows($_POST);
    }

    /** A view of the module (modules/<module>/views/<view>.php) */
    protected function render(string $view, array $data): string
    {
        return $this->include_view(dirname(__DIR__, 2) . '/' . $this->module_id() . '/views/' . $view . '.php', $data);
    }

    /** A view shared by the office screens (modules/expenses/views/office_<view>.php) */
    protected function render_office(string $view, array $data): string
    {
        return $this->include_view(dirname(__DIR__) . '/views/office_' . $view . '.php', $data);
    }

    private function include_view(string $file, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require $file;

        return (string) ob_get_clean();
    }

    /** JSON (the look-ups) */
    protected function json(array $data): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }

    // ------------------------------------------------------------------ money and dates as the shop shows them

    /** The money settings the display reads ({app_config}) */
    protected function display(): \Radiance\Pos\Display
    {
        $config = [];
        foreach (['currency_decimals', 'tax_decimals', 'cash_decimals', 'quantity_decimals', 'currency_symbol', 'thousands_separator', 'tax_included'] as $key) {
            $config[$key] = \Radiance\AppConfig::get($key, $key === 'currency_symbol' ? '₱' : ($key === 'thousands_separator' ? '1' : ''));
        }

        return new \Radiance\Pos\Display(new \Radiance\Pos\Shop($config));
    }

    /** to_currency() of a centavos amount: "₱1,234.50" */
    protected function currency(int $centavos): string
    {
        return $this->display()->currency(\Radiance\Pos\Num::scaled($centavos, 2));
    }

    /** to_currency_no_money(): the amount as a form field shows it ("1,234.50") */
    protected function amount_text(int $centavos): string
    {
        return $this->display()->currency_no_money(\Radiance\Pos\Num::scaled($centavos, 2));
    }

    /** The CSV's plain amount (no symbol, no grouping, the currency's decimals) */
    protected function amount_csv(int $centavos): string
    {
        $decimals = max(0, min(2, (int) \Radiance\AppConfig::get('currency_decimals', '2')));

        return \Radiance\Pos\Num::scaled($centavos, 2)->round($decimals, \Radiance\Pos\Num::HALF_EVEN)->text($decimals);
    }

    /** currency_side(): the symbol comes after the amount in the shop's number format */
    protected function currency_after(): bool
    {
        if (!class_exists(\NumberFormatter::class)) {
            return false;
        }
        $formatter = new \NumberFormatter(\Radiance\AppConfig::get('number_locale', 'en_PH') ?: 'en_PH', \NumberFormatter::CURRENCY);
        $pattern = (string) $formatter->getPattern();

        return strpos($pattern, '¤') !== false && strpos($pattern, '¤') > strpos($pattern, '#');
    }

    /** dateformat . ' ' . timeformat (OSPOS to_datetime) */
    protected function datetime_format(): string
    {
        return \Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i:s A');
    }

    /** The date range menu (partial/daterangepicker.php's ranges), in the person's language */
    protected function date_ranges(): array
    {
        require_once dirname(__DIR__, 2) . '/items/Items_list.php';
        $ranges = [];
        foreach (Items_list::date_ranges(new DateTimeImmutable('today'), (int) \Radiance\AppConfig::get('financial_year', '1')) as $key => $range) {
            $ranges[\Radiance\Lang::line($key)] = $range;
        }

        return $ranges;
    }

    /**
     * The list's date range and "[Select]" ticks from a request: dates as YYYY-MM-DD (else today, the daterangepicker's
     * start), only the filter names the screen offers
     * @param list<string> $names
     * @return array{start_date: string, end_date: string, flags: array<string, bool>}
     */
    protected static function filters(array $get, array $names): array
    {
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $date = static function (mixed $value) use ($today): string {
            if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $value;
            }

            return $today;
        };
        $flags = array_fill_keys($names, false);
        foreach (is_array($get['filters'] ?? null) ? $get['filters'] : [] as $name) {
            if (is_string($name) && isset($flags[$name])) {
                $flags[$name] = true;
            }
        }

        return ['start_date' => $date($get['start_date'] ?? null), 'end_date' => $date($get['end_date'] ?? null), 'flags' => $flags];
    }

    /**
     * Employee::get_all(): the employees (not deleted) by last name, as the forms' dropdowns list them; $keep (the
     * record's own employee) stays in the list even when deleted, so saving never moves the record to someone else
     * @return array<int, string> person_id => "First Last"
     */
    protected function employees(?int $keep = null): array
    {
        $rows = $this->db()->select(
            'SELECT e.person_id, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id
             WHERE e.deleted = 0' . ($keep !== null ? ' OR e.person_id = :keep' : '') . ' ORDER BY p.last_name, e.person_id',
            $keep !== null ? ['keep' => $keep] : []
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['person_id']] = $row['first_name'] . ' ' . $row['last_name'];
        }

        return $out;
    }
}
