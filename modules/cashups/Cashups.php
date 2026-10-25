<?php
require_once dirname(__DIR__) . '/expenses/lib/Office_screen.php';
require_once __DIR__ . '/lib/Cashup_rules.php';
require_once __DIR__ . '/lib/Cashup_store.php';
require_once __DIR__ . '/lib/Cashup_settings.php';
require_once __DIR__ . '/lib/Cashups_list.php';

/**
 * Cash-ups / Cash count (RadOSPOS controllers/Cashups.php, models/Cashup.php, views/cashups/*, tabular_helper
 * get_cashups_manage_table_headers / get_cash_up_data_row). Everything needs the "cashups" grant; every write is a
 * POST (CSRF checked by modules/guard) and one transaction.
 *
 *   GET  cashups                     the list (modules/table) for a date range (today at first) and the Deleted
 *                                    filter; Print, New Cashup
 *   GET  cashups/search, /export     the rows (HTMX), the CSV
 *   GET  cashups/view/{id}           the cash-up form, into the slide-over dialog: no id opens one (now, the person
 *                                    signed in, 0.00); an open one (its closed amounts all 0) is closed with the
 *                                    day's figures (Cashup_store::closing); any other shows what was saved
 *   POST cashups/save/{id}           save it (the Total worked out again on the server)
 *   POST cashups/delete              delete the ticked cash-ups (ids[])
 *   POST cashups/ajax_cashup_total   the Total of the amounts typed so far, {"total": "1,250.00"}, as you type; on
 *                                    the close form also "Check the drawer" again (figures, the count's lines)
 *   GET  cashups/slip/{id}[?paper=a4] the cash count's slip to print, 80 mm (thermal) or A4
 *
 * Reconciling at close (#94; owner, 2026-10-25: "we need a way to reconcile"): the close form shows, under Closed Cash
 * (the cash counted), what the drawer should hold (Cashup_store::reconcile: closing()'s own arithmetic, the BIR
 * readings' SHORT/OVER), SHORT / OVER in colour and words, the shift's other payments, and an optional count by
 * denomination whose sum becomes Closed Cash (kept in rpos_cash_counts, migrations/0009). Closing needs the cash
 * counted (Closed Cash starts empty, not at the expected figure as OSPOS's did), and a drawer short or over needs a
 * remark in Description. The list marks each count Open, SHORT, OVER or even, with its slip.
 */
class Cashups extends Office_screen
{
    protected function module_id(): string
    {
        return 'cashups';
    }

    protected function language_files(): array
    {
        return ['sales', 'cashups', 'rpos_cashups'];
    }

    /** cashups/view/{id}; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        echo $this->form($id !== null ? $this->store()->cashup($id) : null, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $store = $this->store();
        $id = $this->segment_id();
        $existing = $id !== null ? $store->cashup($id) : null;
        if ($existing === null) {
            $id = null;
        }
        $parsed = Cashup_rules::parse($_POST, [
            'existing' => $existing,
            'date_format' => $this->datetime_format(),
            'employee' => fn (int $person_id): ?array => $this->db()->row('SELECT person_id FROM {employees} WHERE person_id = :id AND deleted = 0', ['id' => $person_id]),
        ]);
        $row = $parsed['cashup'];
        $errors = $parsed['errors'];
        // the count by denomination (#94): its sum is the cash counted, in place of what Closed Cash says
        $count = $existing !== null ? Cashup_rules::denominations($_POST) : ['posted' => false, 'pieces' => [], 'errors' => []];
        $errors += $count['errors'];
        if ($count['pieces'] !== []) {
            unset($errors['closed_amount_cash'], $errors['closed_amount_total']);
            $row['closed_amount_cash'] = Cashup_rules::denominations_total($count['pieces']);
            $row['closed_amount_total'] = Cashup_rules::total($row['open_amount_cash'], $row['transfer_amount_cash'], $row['closed_amount_cash'], $row['closed_amount_due'], $row['closed_amount_card'], $row['closed_amount_check']);
        }
        // closing an open count, or changing the count of a closed one: counted, and a remark when short or over (a
        // count only being marked deleted is not checked: deleting never needs a count)
        $closing = $existing !== null && Cashup_store::is_open($existing);
        $recount = $existing !== null && !$closing && (int) $existing['closed_amount_cash'] !== $row['closed_amount_cash'];
        $short_over = null;
        if ($errors === [] && ($closing || $recount) && (int) $row['deleted'] === 0) {
            $counted = $count['pieces'] !== [] || trim(Office_rules::text($_POST, 'closed_amount_cash')) !== '';
            if ($counted) {
                $short_over = $store->reconcile($row, (string) $row['close_date'], \Radiance\AppConfig::enabled('date_or_time_format'), $row['closed_amount_cash'])['short_over'];
            }
            $errors = Cashup_rules::close_errors($counted, $short_over, (string) $row['description'], fn (int $centavos): string => $this->currency($centavos));
        }
        if ($errors !== []) {
            echo $this->form($existing, $_POST, $errors);

            return;
        }
        try {
            $saved = $store->save_counted($id, $row, $count['posted'] ? $count['pieces'] : null, $this->person_id, date('Y-m-d H:i:s'));
        } catch (Throwable $e) {
            error_log('radiance-pos cashups/save: ' . $e->getMessage());
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('cashups_error_adding_updating')]]);
            echo $this->form($existing, $_POST, ['_' => ['cashups_error_adding_updating', []]]);

            return;
        }
        $message = \Radiance\Lang::line($id === null ? 'cashups_successful_adding' : 'cashups_successful_updating');
        if ($closing && $short_over !== null && !Cashup_store::is_open($row)) {
            // closed: the toast says how the drawer came out; its slip is on the list's row
            $message = $short_over === 0 ? \Radiance\Lang::line('rpos_cashups_closed_even')
                : \Radiance\Lang::line($short_over < 0 ? 'rpos_cashups_closed_short' : 'rpos_cashups_closed_over', $this->currency(abs($short_over)));
        }
        $this->saved($message, $saved);
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('cashups_none_selected'));

            return;
        }
        try {
            $this->store()->delete($ids);
            $this->deleted(true, \Radiance\Lang::line('cashups_successful_deleted') . ' ' . count($ids) . ' ' . \Radiance\Lang::line('cashups_one_or_multiple'));
        } catch (Throwable $e) {
            error_log('radiance-pos cashups/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('cashups_cannot_be_deleted'));
        }
    }

    /**
     * Cashups::ajax_cashup_total: the form's Total as the amounts are typed (the count by denomination's sum standing
     * for Closed Cash); on the close form (rpos_reconcile) "Check the drawer" again: the figures, each denomination's
     * line, the count's sum and whether Closed Cash follows it (#94)
     */
    public function ajax_cashup_total(): void
    {
        $this->open(true);
        $post = $_POST;
        $count = Cashup_rules::denominations($post);
        if ($count['pieces'] !== []) {
            $post['closed_amount_cash'] = $this->amount_text(Cashup_rules::denominations_total($count['pieces']));
        }
        $out = ['total' => $this->amount_text(Cashup_rules::typed_total($post))];
        if (isset($post['rpos_reconcile'])) {
            $parts = $this->reconcile_parts($post);
            $out += [
                'figures' => $parts['figures_html'],
                'lines' => $parts['lines'],
                'count_total' => $parts['count_total'],
                'locked' => $parts['locked'],
                'counted' => $parts['locked'] ? $parts['count_total'] : null,
            ];
        }
        $this->json($out);
    }

    /** GET cashups/slip/{id}[?paper=a4]: the cash count's slip, a page of its own to print (80 mm unless A4) */
    public function slip(): void
    {
        $this->open();
        $id = $this->segment_id();
        $cashup = $id !== null ? $this->store()->cashup($id) : null;
        if ($cashup === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo \Radiance\Lang::line('cashups_no_cashups_to_display');

            return;
        }
        $open = Cashup_store::is_open($cashup);
        $format = $this->datetime_format();
        $figures = $this->store()->reconcile($cashup, $open ? date('Y-m-d H:i:s') : (string) $cashup['close_date'], \Radiance\AppConfig::enabled('date_or_time_format'), $open ? null : (int) $cashup['closed_amount_cash']);
        $count = $this->store()->count((int) $cashup['cashup_id']);
        $paper = ($_GET['paper'] ?? '') === 'a4' ? 'a4' : '80';
        header('Cache-Control: no-store');
        echo $this->render('slip', [
            'cashup' => $cashup,
            'open' => $open,
            'figures' => $figures,
            'count' => $count,
            'paper' => $paper,
            'shop' => \Radiance\AppConfig::get('company'),
            'address' => \Radiance\AppConfig::get('address'),
            'opened' => Office_rules::show_datetime((string) $cashup['open_date'], $format),
            'closed' => $open ? '' : Office_rules::show_datetime((string) $cashup['close_date'], $format),
            'printed' => date($format),
            'money' => fn (int $centavos): string => $this->currency($centavos),
            'signed' => fn (int $centavos): string => $this->signed($centavos),
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'amount_text' => fn (int $centavos): string => $this->amount_text($centavos),
        ]);
    }

    // ------------------------------------------------------------------ the list

    protected function page(Table_list $list, array $result): array
    {
        $filters = self::filters($_GET, array_keys(Cashups_list::FILTERS));

        return ['table_html' => $list->render($this->render('toolbar', [
            'filters' => $filters,
            'ranges' => $this->date_ranges(),
            'date_format' => \Radiance\AppConfig::get('dateformat', 'm/d/Y'),
            'filter_labels' => array_map(static fn (string $key): string => \Radiance\Lang::line($key), Cashups_list::FILTERS),
        ]), $result)];
    }

    protected function list(array $get): Table_list
    {
        $filters = self::filters($get, array_keys(Cashups_list::FILTERS));
        $format = $this->datetime_format();
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        $money = fn (string $field): array => [
            'value' => fn (array $r): string => rpos_e($this->currency((int) $r[$field])),
        ];
        $date = static fn (string $field): array => [
            'value' => static fn (array $r): string => rpos_e(Office_rules::show_datetime($r[$field], $format)),
        ];
        $name = static fn (string $who): array => [
            'value' => static fn (array $r): string => rpos_e(($r[$who . '_first_name'] ?? '') . ' ' . ($r[$who . '_last_name'] ?? '')),
        ];

        return $this->table->define([
            'id' => 'cashups',
            'url' => rpos_url('cashups/search'),
            'export_name' => 'cashups',
            'query' => $this->table->query(Cashups_list::spec($filters)),
            'key' => 'cashup_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('cashups_no_cashups_to_display'),
            'columns' => [
                'cashup_id' => ['title' => $L('cashups_id')],
                // no "...name" column, so the phone card has no headline (RadOSPOS table_cards.js)
                'open_date' => ['title' => $L('cashups_opened_date')] + $date('open_date'),
                'open_employee_id' => ['title' => $L('cashups_open_employee')] + $name('open'),
                'open_amount_cash' => ['title' => $L('cashups_open_amount_cash')] + $money('open_amount_cash'),
                'transfer_amount_cash' => ['title' => $L('cashups_transfer_amount_cash')] + $money('transfer_amount_cash'),
                'close_date' => ['title' => $L('cashups_closed_date')] + $date('close_date'),
                'close_employee_id' => ['title' => $L('cashups_close_employee')] + $name('close'),
                'closed_amount_cash' => ['title' => $L('cashups_closed_amount_cash')] + $money('closed_amount_cash'),
                // how the drawer came out (#94): Open, SHORT, OVER or even, in colour and words, beside the cash counted
                'short_over' => ['title' => $L('rpos_cashups_short_over'), 'value' => fn (array $r): string => $this->mark($r)],
                'note' => [
                    'title' => $L('cashups_note'),
                    'value' => static fn (array $r): string => (int) $r['note'] !== 0 ? '<span class="glyphicon glyphicon-ok"></span>' : '<span class="glyphicon glyphicon-remove"></span>',
                ],
                'closed_amount_due' => ['title' => $L('cashups_closed_amount_due')] + $money('closed_amount_due'),
                'closed_amount_card' => ['title' => $L('cashups_closed_amount_card')] + $money('closed_amount_card'),
                'closed_amount_check' => ['title' => $L('cashups_closed_amount_check')] + $money('closed_amount_check'),
                'closed_amount_total' => ['title' => $L('cashups_closed_amount_total')] + $money('closed_amount_total'),
                'slip' => [
                    'title' => '',
                    'card' => 'action',
                    'value' => static fn (array $r): string => '<a href="' . rpos_e(rpos_url('cashups/slip/' . (int) $r['cashup_id'])) . '" target="_blank" rel="noopener" class="rpos-cashup-slip-link" title="'
                        . rpos_t('rpos_cashups_slip_print') . '" aria-label="' . rpos_t('rpos_cashups_slip_print') . '"><span class="glyphicon glyphicon-print"></span></a>',
                ],
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url('cashups/view/' . (int) $r['cashup_id']), $L('cashups_update'), '<span class="glyphicon glyphicon-edit"></span>', ['submit' => $L('common_submit')]),
                ],
            ],
            // each closed count against what its drawer should hold (closing()'s arithmetic, as the BIR readings)
            'prepare' => function (array $rows): array {
                $store = $this->store();
                $with_time = \Radiance\AppConfig::enabled('date_or_time_format');
                foreach ($rows as &$r) {
                    $r['_short_over'] = Cashup_store::is_open($r) ? null
                        : (int) $r['closed_amount_cash'] - $store->closing($r, (string) $r['close_date'], $with_time)['closed_amount_cash'];
                }
                unset($r);

                return $rows;
            },
            // a phone shows each cash-up as its open date, then the total, who opened it, its id and how it came out
            'card_line' => fn (array $r): string => implode(' · ', array_map('rpos_e', array_filter([$this->currency((int) $r['closed_amount_total']), trim(($r['open_first_name'] ?? '') . ' ' . ($r['open_last_name'] ?? '')), '#' . (int) $r['cashup_id']], static fn (string $s): bool => $s !== ''))) . ' ' . $this->mark($r),
        ]);
    }

    // ------------------------------------------------------------------ the form

    /**
     * Cashups::view: $cashup the saved one (null: open a new one); $posted what was sent back when there is something
     * to fix. A saved count gets "Check the drawer" under Closed Cash (#94); an open one being closed starts with
     * Closed Cash empty (the cash is counted, not taken from the expected figure) and the recorded Dues, Cards, Checks.
     */
    private function form(?array $cashup, ?array $posted, array $errors): string
    {
        $format = $this->datetime_format();
        $now = date('Y-m-d H:i:s');
        $row = $cashup ?? [
            'open_date' => $now, 'close_date' => $now, 'open_employee_id' => $this->person_id, 'close_employee_id' => $this->person_id,
            'open_amount_cash' => 0, 'transfer_amount_cash' => 0, 'closed_amount_cash' => 0, 'closed_amount_due' => 0, 'closed_amount_card' => 0,
            'closed_amount_check' => 0, 'closed_amount_total' => 0, 'note' => 0, 'description' => '', 'deleted' => 0,
        ];
        $closing = $cashup !== null && Cashup_store::is_open($cashup);
        if ($closing) {
            // closing: the close date is now and the closed amounts are the day's figures
            $row = $this->store()->closing($cashup, $now, \Radiance\AppConfig::enabled('date_or_time_format')) + $row;
        }
        $values = [
            'open_date' => Office_rules::show_datetime($row['open_date'], $format),
            'close_date' => Office_rules::show_datetime($row['close_date'], $format),
            'open_employee_id' => (string) (int) $row['open_employee_id'],
            'close_employee_id' => (string) (int) $row['close_employee_id'],
            'note' => (int) $row['note'] !== 0,
            'description' => (string) $row['description'],
            'deleted' => (int) $row['deleted'] !== 0,
        ];
        foreach (array_merge(array_keys(Cashup_rules::AMOUNTS), ['closed_amount_total']) as $field) {
            $values[$field] = $this->amount_text((int) $row[$field]);
        }
        $stored = $cashup !== null ? $this->store()->count((int) $cashup['cashup_id']) : null;
        $denominations = [];
        foreach ($stored['denominations'] ?? [] as $value => $pieces) {
            $denominations[(string) $value] = (string) $pieces;
        }
        if ($closing) {
            // the cash in the drawer is counted: Closed Cash waits for it (the Total follows what is typed)
            $values['closed_amount_cash'] = '';
            $values['closed_amount_total'] = $this->amount_text(Cashup_rules::typed_total($values));
        }
        $iso = [
            'open_date' => date('Y-m-d\TH:i:s', strtotime((string) $row['open_date']) ?: time()),
            'close_date' => date('Y-m-d\TH:i:s', strtotime((string) $row['close_date']) ?: time()),
        ];
        if ($posted !== null) {
            foreach (['open_date', 'close_date', 'open_employee_id', 'close_employee_id', 'description'] as $field) {
                $values[$field] = Office_rules::text($posted, $field);
            }
            foreach (array_keys(Cashup_rules::AMOUNTS) as $field) {
                $values[$field] = Office_rules::text($posted, $field);
            }
            $values['note'] = isset($posted['note']);
            $values['deleted'] = isset($posted['deleted']);
            $denominations = [];
            foreach (is_array($posted['denomination'] ?? null) ? $posted['denomination'] : [] as $value => $pieces) {
                $denominations[(string) $value] = is_string($pieces) ? $pieces : '';
            }
        }
        $reconcile = null;
        $locked = false;
        if ($cashup !== null) {
            $parts = $this->reconcile_parts($values + ['denomination' => $denominations]);
            $locked = $parts['locked'];
            if ($locked) {
                $values['closed_amount_cash'] = $parts['count_total'];
            }
            $reconcile = $this->render('reconcile', [
                'figures_html' => $parts['figures_html'],
                'pieces' => $parts['pieces'],
                'lines' => $parts['lines'],
                'count_total' => $parts['count_total'],
                'errors' => $errors,
                'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
                'slip_id' => !$closing ? (int) $cashup['cashup_id'] : null,
            ]);
        }
        if ($posted !== null) {
            $values['closed_amount_total'] = $this->amount_text(Cashup_rules::typed_total($values));
        }

        return $this->render('form', [
            'cashup_id' => $cashup !== null ? (int) $cashup['cashup_id'] : null,
            'values' => $values,
            'iso' => $iso,
            'errors' => $errors,
            'open_employees' => $this->employees((int) $row['open_employee_id']),
            'close_employees' => $this->employees((int) $row['close_employee_id']),
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
            'date_format' => $format,
            'reconcile_html' => $reconcile,
            'counted_locked' => $locked,
            'closing' => $closing,
        ]);
    }

    /**
     * "Check the drawer" from the form as typed or as first shown (#94): its dates and amounts read as the form posts
     * them; the cash counted is the count by denomination's sum, else Closed Cash, else not counted yet
     * @param array<string, mixed> $form
     * @return array{figures: ?array, figures_html: string, pieces: array<int, string>, lines: array<int, string>, count_total: string, locked: bool}
     */
    private function reconcile_parts(array $form): array
    {
        $format = $this->datetime_format();
        $open_date = Office_rules::datetime(Office_rules::text($form, 'open_date'), $format);
        $close_date = Office_rules::datetime(Office_rules::text($form, 'close_date'), $format);
        $amount = static function (string $field) use ($form): ?int {
            $value = Office_rules::amount(Office_rules::text($form, $field), false);

            return is_int($value) ? $value : null;
        };
        $count = Cashup_rules::denominations($form);
        $typed = is_array($form['denomination'] ?? null) ? $form['denomination'] : [];
        $pieces = [];
        $lines = [];
        foreach (Cashup_rules::DENOMINATIONS as $value) {
            $text = $typed[$value] ?? $typed[(string) $value] ?? '';
            $pieces[$value] = is_string($text) ? trim($text) : '';
            $lines[$value] = isset($count['pieces'][$value]) ? $this->amount_text($value * $count['pieces'][$value]) : '';
        }
        $sum = Cashup_rules::denominations_total($count['pieces']);
        $counted = $count['pieces'] !== [] ? $sum : (trim(Office_rules::text($form, 'closed_amount_cash')) !== '' ? $amount('closed_amount_cash') : null);
        $figures = null;
        if ($open_date !== null && $close_date !== null) {
            $figures = $this->store()->reconcile(
                ['open_date' => $open_date, 'open_amount_cash' => $amount('open_amount_cash') ?? 0, 'transfer_amount_cash' => $amount('transfer_amount_cash') ?? 0],
                $close_date,
                \Radiance\AppConfig::enabled('date_or_time_format'),
                $counted
            );
        }

        return [
            'figures' => $figures,
            'figures_html' => $this->render('reconcile_figures', [
                'figures' => $figures,
                'money' => fn (int $centavos): string => $this->currency($centavos),
                'signed' => fn (int $centavos): string => $this->signed($centavos),
            ]),
            'pieces' => $pieces,
            'lines' => $lines,
            'count_total' => $count['pieces'] !== [] ? $this->amount_text($sum) : '',
            'locked' => $count['pieces'] !== [],
        ];
    }

    /** The list's SHORT / OVER cell (#94): Open, or the difference in colour with its word */
    private function mark(array $r): string
    {
        $short_over = $r['_short_over'] ?? null;
        if ($short_over === null) {
            return '<span class="rpos-cashup-chip rpos-cashup-chip-open">' . rpos_t('rpos_cashups_state_open') . '</span>';
        }
        if ($short_over === 0) {
            return '<span class="rpos-cashup-chip rpos-cashup-chip-even">' . rpos_t('rpos_cashups_badge_even') . '</span>';
        }

        return '<span class="rpos-cashup-chip rpos-cashup-chip-' . ($short_over < 0 ? 'short' : 'over') . '">'
            . rpos_t($short_over < 0 ? 'rpos_cashups_badge_short' : 'rpos_cashups_badge_over') . ' ' . rpos_e($this->currency(abs($short_over))) . '</span>';
    }

    /** An amount with its sign: "+₱200.00", "-₱50.00", "₱0.00" */
    private function signed(int $centavos): string
    {
        return ($centavos > 0 ? '+' : ($centavos < 0 ? '-' : '')) . $this->currency(abs($centavos));
    }

    private function store(): Cashup_store
    {
        return new Cashup_store($this->db());
    }
}
