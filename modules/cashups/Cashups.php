<?php
require_once dirname(__DIR__) . '/expenses/lib/Office_screen.php';
require_once __DIR__ . '/lib/Cashup_rules.php';
require_once __DIR__ . '/lib/Cashup_store.php';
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
 *   POST cashups/ajax_cashup_total   the Total of the amounts typed so far, {"total": "1,250.00"}, as you type
 */
class Cashups extends Office_screen
{
    protected function module_id(): string
    {
        return 'cashups';
    }

    protected function language_files(): array
    {
        return ['sales', 'cashups'];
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
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors']);

            return;
        }
        try {
            $saved = $store->save($id, $parsed['cashup']);
        } catch (Throwable $e) {
            error_log('radiance-pos cashups/save: ' . $e->getMessage());
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('cashups_error_adding_updating')]]);
            echo $this->form($existing, $_POST, ['_' => ['cashups_error_adding_updating', []]]);

            return;
        }
        $this->saved(\Radiance\Lang::line($id === null ? 'cashups_successful_adding' : 'cashups_successful_updating'), $saved);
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

    /** Cashups::ajax_cashup_total: the form's Total as the amounts are typed */
    public function ajax_cashup_total(): void
    {
        $this->open(true);
        $this->json(['total' => $this->amount_text(Cashup_rules::typed_total($_POST))]);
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
            'csv' => fn (array $r): string => $this->amount_csv((int) $r[$field]),
        ];
        $date = static fn (string $field): array => [
            'value' => static fn (array $r): string => rpos_e(Office_rules::show_datetime($r[$field], $format)),
            'csv' => static fn (array $r): string => Office_rules::show_datetime($r[$field], $format),
        ];
        $name = static fn (string $who): array => [
            'value' => static fn (array $r): string => rpos_e(($r[$who . '_first_name'] ?? '') . ' ' . ($r[$who . '_last_name'] ?? '')),
            'csv' => static fn (array $r): string => ($r[$who . '_first_name'] ?? '') . ' ' . ($r[$who . '_last_name'] ?? ''),
        ];

        return $this->table->define([
            'id' => 'cashups',
            'url' => rpos_url('cashups/search'),
            'export_url' => rpos_url('cashups/export'),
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
                'note' => [
                    'title' => $L('cashups_note'),
                    'value' => static fn (array $r): string => (int) $r['note'] !== 0 ? '<span class="glyphicon glyphicon-ok"></span>' : '<span class="glyphicon glyphicon-remove"></span>',
                    'csv' => static fn (array $r): string => (int) $r['note'] !== 0 ? '1' : '0',
                ],
                'closed_amount_due' => ['title' => $L('cashups_closed_amount_due')] + $money('closed_amount_due'),
                'closed_amount_card' => ['title' => $L('cashups_closed_amount_card')] + $money('closed_amount_card'),
                'closed_amount_check' => ['title' => $L('cashups_closed_amount_check')] + $money('closed_amount_check'),
                'closed_amount_total' => ['title' => $L('cashups_closed_amount_total')] + $money('closed_amount_total'),
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url('cashups/view/' . (int) $r['cashup_id']), $L('cashups_update'), '<span class="glyphicon glyphicon-edit"></span>', ['submit' => $L('common_submit')]),
                ],
            ],
            // a phone shows each cash-up as its open date, then the total, who opened it and its id
            'card_line' => fn (array $r): string => implode(' · ', array_map('rpos_e', array_filter([$this->currency((int) $r['closed_amount_total']), trim(($r['open_first_name'] ?? '') . ' ' . ($r['open_last_name'] ?? '')), '#' . (int) $r['cashup_id']], static fn (string $s): bool => $s !== ''))),
        ]);
    }

    // ------------------------------------------------------------------ the form

    /**
     * Cashups::view: $cashup the saved one (null: open a new one); $posted what was sent back when there is something
     * to fix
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
        if ($cashup !== null && Cashup_store::is_open($cashup)) {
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
            $values['closed_amount_total'] = $this->amount_text(Cashup_rules::typed_total($posted));
            $values['note'] = isset($posted['note']);
            $values['deleted'] = isset($posted['deleted']);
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
        ]);
    }

    private function store(): Cashup_store
    {
        return new Cashup_store($this->db());
    }
}
