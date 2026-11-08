<?php
require_once dirname(__DIR__) . '/expenses/lib/Office_screen.php';
require_once __DIR__ . '/lib/Cashup_rules.php';
require_once __DIR__ . '/lib/Cashup_store.php';
require_once __DIR__ . '/lib/Cashup_settings.php';
require_once __DIR__ . '/lib/Cashups_list.php';
require_once __DIR__ . '/lib/Cashups_wallets.php';
require_once __DIR__ . '/lib/Cashups_drawer.php';

/**
 * Cash-ups / Cash count. Everything needs the "cashups" grant; every write is a
 * POST (CSRF checked by modules/guard) and one transaction.
 *
 *   GET  cashups                     the list (modules/table) for a date range (today at first) and the Deleted
 *                                    filter; Print, New Cashup
 *   GET  cashups/search, /export     the rows (HTMX), the CSV
 *   GET  cashups/view/{id}           the cash-up form, into the slide-over dialog: no id opens one (now, the person
 *                                    signed in, 0.00); an open one (its closed amounts all 0) is closed with the
 *                                    day's figures (Cashup_store::closing); any other shows what was saved
 *   POST cashups/save/{id}           save it (the Total worked out again on the server)
 *   POST cashups/delete              move the ticked cash-ups to Archived (ids[]; never deleted for good)
 *   POST cashups/restore             bring the ticked archived cash-ups back to Active (ids[])
 *   POST cashups/ajax_cashup_total   the Total of the amounts typed so far, {"total": "1,250.00"}, as you type; on
 *                                    the close form also "Check the drawer" again (figures, the count's lines)
 *   GET  cashups/slip/{id}[?paper=a4] the cash count's slip to print, 80 mm (thermal) or A4
 *   GET  cashups/today               today's shifts and the button that is due (#110, HTMX after each save)
 *   GET  cashups/opening             the next shift's opening form;  POST cashups/open_shift  verify it
 *   GET  cashups/closing/{id}        an open shift's closing form;   POST cashups/close_shift/{id}  verify it;
 *   POST cashups/closing_figures/{id}  its "Check the drawer" again as the count is typed (JSON)
 *
 * The page (#110; owner, 2026-10-25: "gawing madali at straight forward ang pag gamit ng cash count"): on top the four
 * buttons, "I-verify ang opening cash - Shift 1", "I-verify ang closing cash - Shift 1", the same for Shift 2, each
 * shown only when it is due (a shift's closing after its opening, Shift 2's opening after Shift 1 is closed, each gone
 * once its record exists), each opening a small form; under them today's shifts in a few words; then the list, as the
 * history (no New Cashup: a shift is opened with its button, or from the register). SHORT / OVER is never typed: it is
 * the count against what the drawer should hold. Shifts are by order in the day (Cashup_store::day_shifts).
 *
 * Reconciling at close (#94; owner, 2026-10-25: "we need a way to reconcile"): the close form shows, under Closed Cash
 * (the cash counted), what the drawer should hold (Cashup_store::reconcile: closing()'s own arithmetic, the BIR
 * readings' SHORT/OVER), SHORT / OVER in colour and words, the shift's other payments, and an optional count by
 * denomination whose sum becomes Closed Cash (kept in rpos_cash_counts, migrations/0013). Closing needs the cash
 * counted (Closed Cash starts empty, never at the expected figure), and a drawer short or over needs a
 * remark in Description. The list marks each count Open, SHORT, OVER or even, with its slip.
 *
 * Who may change a count (#153; found by the sweep #151, owner's dialog 2026-10-28: "Owner/admin only, locked after
 * Z"): a cashier (cashups without Settings) sees, prints and closes only their own counts (opened or closed by them)
 * and never changes or deletes a closed one; the owner or an admin (the Settings grant) corrects or deletes a closed
 * count, but never once that day's Z-Reading is closed (BIR: the day is closed). Each is refused on the server.
 *
 * E-wallets (#212; owner's dialog 2026-11-02, off by default: core/Wallets): while the shop's switch is on and the
 * drawer's branch has a wallet, the page has its E-wallet bar (Cash-in, Cash-out, Move money), the drawer and each
 * wallet now, and the day's cash-ins and cash-outs (lib/Cashups_wallets.php); a shift's opening asks each wallet's
 * balance from its app, and its closing goes in three steps, Cash · the wallets · Check, the wallets' balance in place of
 * #166's "GCash received". Off, every screen here is exactly as before.
 */
class Cashups extends Office_screen
{
    use Cashups_wallets;
    use Cashups_drawer;

    private ?bool $corrects = null;

    protected function module_id(): string
    {
        return 'cashups';
    }

    protected function language_files(): array
    {
        return ['sales', 'cashups', 'rpos_cashups', 'rpos_ewallet'];
    }

    /** cashups/view/{id}; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        $cashup = $id !== null ? $this->store()->cashup($id) : null;
        $this->may_change($cashup);
        echo $this->form($cashup, null, []);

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
        $this->may_change($existing);
        if (!$this->corrects() && isset($_POST['deleted'])) {
            $this->refuse(\Radiance\Lang::line('rpos_cashups_delete_owner'));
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
        $closing = $existing !== null && $store->still_open($existing);
        $recount = $existing !== null && !$closing && (int) $existing['closed_amount_cash'] !== $row['closed_amount_cash'];
        $short_over = null;
        if ($errors === [] && ($closing || $recount) && (int) $row['deleted'] === 0) {
            $counted = $count['pieces'] !== [] || trim(Office_rules::text($_POST, 'closed_amount_cash')) !== '';
            if ($counted) {
                $short_over = $store->reconcile($row + ['cashup_id' => (int) $existing['cashup_id']], (string) $row['close_date'], \Radiance\AppConfig::enabled('date_or_time_format'), $row['closed_amount_cash'])['short_over'];
            }
            $errors = Cashup_rules::close_errors($counted, $short_over, (string) $row['description'], fn (int $centavos): string => $this->currency($centavos));
        }
        // a closed count never lands in a day its Z-Reading has closed (a correction moving its close date there)
        if ($errors === [] && !Cashup_store::is_open($row) && $this->z_closed((string) $row['close_date'])) {
            $errors['close_date'] = ['rpos_cashups_z_into_closed', []];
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
        if (!$this->corrects()) {
            $this->refuse(\Radiance\Lang::line('rpos_cashups_delete_owner'));
        }
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('cashups_none_selected'));

            return;
        }
        foreach ($ids as $one) {
            $cashup = $this->store()->cashup($one);
            if ($cashup !== null && $this->z_locked($cashup)) {
                $this->refuse(\Radiance\Lang::line('rpos_cashups_z_locked_id', (string) $one));
            }
        }
        try {
            $this->store()->delete($ids);
            \Radiance\Lang::load('rpos_table');
            $this->deleted(true, \Radiance\Lang::line('rpos_table_archived', (string) count($ids)));
        } catch (Throwable $e) {
            error_log('radiance-pos cashups/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('cashups_cannot_be_deleted'));
        }
    }

    /** POST cashups/restore: the ticked archived cash counts back to Active (the list's Restore), as Delete is allowed */
    public function restore(): void
    {
        $this->open(true);
        \Radiance\Lang::load('rpos_table');
        if (!$this->corrects()) {
            $this->refuse(\Radiance\Lang::line('rpos_cashups_delete_owner'));
        }
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('rpos_table_none_ticked'));

            return;
        }
        foreach ($ids as $one) {
            $cashup = $this->store()->cashup($one);
            if ($cashup !== null && $this->z_locked($cashup)) {
                $this->refuse(\Radiance\Lang::line('rpos_cashups_z_locked_id', (string) $one));
            }
        }
        $this->deleted(true, \Radiance\Lang::line('rpos_table_restored', (string) $this->store()->restore($ids)));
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
        if ($cashup !== null && !$this->corrects() && !$this->mine($cashup)) {
            $cashup = null;
        }
        if ($cashup === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo \Radiance\Lang::line('cashups_no_cashups_to_display');

            return;
        }
        $open = $this->store()->still_open($cashup);
        $format = $this->datetime_format();
        $figures = $this->store()->reconcile($cashup, $open ? date('Y-m-d H:i:s') : (string) $cashup['close_date'], \Radiance\AppConfig::enabled('date_or_time_format'), $open ? null : (int) $cashup['closed_amount_cash'],
            $open ? null : $this->store()->gcash_counted((int) $cashup['cashup_id']));
        $count = $this->store()->count((int) $cashup['cashup_id']);
        $paper = ($_GET['paper'] ?? '') === 'a4' ? 'a4' : '80';
        header('Cache-Control: no-store');
        echo $this->render('slip', [
            // #212: the wallets counted with this shift (nothing for a count without any)
            'wallets_html' => $this->slip_wallets($cashup),
            'cashup' => $cashup,
            'open' => $open,
            'figures' => $figures,
            'count' => $count,
            'shift' => $this->store()->shift_number($cashup),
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

    // ------------------------------------------------------------------ the shifts (#110)

    /** GET cashups/today: today's shifts with the one button that is due (HTMX, after an opening or a closing) */
    public function today(): void
    {
        $this->open();
        echo $this->today_html();
    }

    /** GET cashups/opening: the next shift's opening form, into the dialog */
    public function opening(): void
    {
        $this->open();
        echo $this->opening_form(null, []);
    }

    /**
     * POST cashups/open_shift: verify the next shift's opening cash (the shop's number format, 0.00 or more), the cash
     * count the Cash count screen and the register's card open (Cashup_store::open_for); refused while a shift is open
     */
    public function open_shift(): void
    {
        $this->open(true);
        $store = $this->store();
        $text = trim(Office_rules::text($_POST, 'open_amount_cash'));
        $amount = Office_rules::amount($text, true);
        $error = Office_rules::amount_error($amount, 'cashups_open_amount_cash', 'rpos_cashups_open_amount_required', 'cashups_amount_number');
        if ($error === null && $amount < 0) {
            $error = ['rpos_cashups_open_negative', []];
        }
        $open = $store->open_count(null, $this->branch());
        if ($error === null && $open !== null) {
            $error = ['rpos_cashups_already_open', [(string) $store->shift_number($open)]];
        }
        // #212: each wallet's balance from its app, asked at every opening while e-wallets are on
        $counts = $this->wallet_counts($this->counted_wallets(), $_POST);
        $wallet_remark = trim(Office_rules::text($_POST, 'wallet_remark'));
        $wallet_errors = $this->opening_wallet_errors($counts, $wallet_remark);
        if ($error === null && $wallet_errors === []) {
            try {
                $now = date('Y-m-d H:i:s');
                $id = (int) $this->db()->transaction(function () use ($store, $amount, $now, $counts, $wallet_remark): int {
                    $id = $store->open_for($this->person_id, $amount, $now, $this->branch());
                    $this->keep_wallet_counts($counts, $id, Wallet_store::OPENING, $wallet_remark, $now);

                    return $id;
                });
            } catch (Throwable $e) {
                error_log('radiance-pos cashups/open_shift: ' . $e->getMessage());
                $error = ['cashups_error_adding_updating', []];
            }
        }
        if ($error !== null || $wallet_errors !== []) {
            echo $this->opening_form($text, ($error !== null ? ['open_amount_cash' => $error] : []) + $wallet_errors, $counts, $wallet_remark);

            return;
        }
        $shift = $store->shift_number((array) $store->cashup($id));
        $this->shift_done(\Radiance\Lang::line('rpos_cashups_opened_shift', (string) $shift, $this->currency($amount)), $id);
    }

    /** GET cashups/closing/{id}: an open shift's closing form, into the dialog */
    public function closing(): void
    {
        $this->open();
        $id = $this->segment_id();
        echo $this->closing_form($id !== null ? $this->store()->cashup($id) : null, null, []);
    }

    /** POST cashups/closing_figures/{id}: "Check the drawer" again as the count is typed (JSON, as ajax_cashup_total) */
    public function closing_figures(): void
    {
        $this->open(true);
        $id = $this->segment_id();
        $cashup = $id !== null ? $this->store()->cashup($id) : null;
        if ($cashup === null) {
            $this->json([]);

            return;
        }
        $parts = $this->closing_parts($cashup, $_POST);
        $this->json(($parts['steps'] ? ['wallets' => $this->render('closing_wallets', ['parts' => $parts, 'money_text' => fn (int $c): string => $this->currency($c),
            'time_text' => static fn (string $stored): string => Office_rules::show_datetime($stored, \Radiance\AppConfig::get('timeformat', 'h:i:s A'))])] : []) + [
            'figures' => $parts['figures_html'],
            'lines' => $parts['lines'],
            'count_total' => $parts['count_total'],
            'locked' => $parts['locked'],
            'counted' => $parts['locked'] ? $parts['count_total'] : null,
            'state' => $parts['state'],
        ]);
    }

    /**
     * POST cashups/close_shift/{id}: verify a shift's closing cash: the cash counted (the total, or by bill and coin),
     * SHORT / OVER worked out against what the drawer should hold, a remark only when it is short or over
     */
    public function close_shift(): void
    {
        $this->open(true);
        $store = $this->store();
        $id = $this->segment_id();
        $cashup = $id !== null ? $store->cashup($id) : null;
        if ($cashup === null || (int) $cashup['deleted'] !== 0 || !$store->still_open($cashup)) {
            echo $this->closing_form($cashup, $_POST, ['_' => [$cashup === null ? 'cashups_no_cashups_to_display' : 'rpos_cashups_already_closed', []]]);

            return;
        }
        $parts = $this->closing_parts($cashup, $_POST);
        if ($parts['steps']) {
            // #212: Cash · the wallets · Check
            $this->close_shift_steps($cashup, $parts);

            return;
        }
        $remark = Office_rules::text($_POST, 'remark');
        $errors = $parts['errors'];
        if ($parts['gcash_asked'] && $parts['gcash'] === null && !isset($errors['gcash_counted'])) {
            $errors['gcash_counted'] = ['rpos_cashups_gcash_required', []];
        }
        if ($errors === []) {
            $check = Cashup_rules::close_errors($parts['counted'] !== null, $parts['figures']['short_over'] ?? null, $remark, fn (int $centavos): string => $this->currency($centavos), $parts['figures']['gcash_short_over'] ?? null);
            foreach ($check as $field => $error) {
                $errors[$field === 'description' ? 'remark' : $field] = $error;
            }
        }
        if (Office_rules::too_long(trim($remark))) {
            $errors['remark'] = Office_rules::too_long_error('rpos_cashups_remark');
        }
        if ($errors !== []) {
            echo $this->closing_form($cashup, $_POST, $errors);

            return;
        }
        try {
            $result = $store->close_shift((int) $cashup['cashup_id'], $this->person_id, (int) $parts['counted'], $parts['pieces'], $remark, date('Y-m-d H:i:s'), \Radiance\AppConfig::enabled('date_or_time_format'), $parts['gcash_asked'] ? $parts['gcash'] : null);
        } catch (Throwable $e) {
            error_log('radiance-pos cashups/close_shift: ' . $e->getMessage());
            $result = ['ok' => false, 'error' => 'cashups_error_adding_updating', 'shift' => 0];
        }
        if (!$result['ok']) {
            echo $this->closing_form($cashup, $_POST, ['_' => [(string) $result['error'], []]]);

            return;
        }
        $short_over = (int) ($parts['figures']['short_over'] ?? 0);
        $shift = (string) $result['shift'];
        $message = $short_over === 0 ? \Radiance\Lang::line('rpos_cashups_shift_closed_even', $shift)
            : \Radiance\Lang::line($short_over < 0 ? 'rpos_cashups_shift_closed_short' : 'rpos_cashups_shift_closed_over', $shift, $this->currency(abs($short_over)));
        $this->shift_done($message, (int) $cashup['cashup_id']);
    }

    /**
     * The closing in three steps (#212, views/closing_steps.php): Back goes a step back; Next checks the step (the cash
     * counted; each wallet's balance) before the next one; at Check, Verify asks a remark when the drawer or a wallet is
     * off, then closes the shift and keeps each wallet's count with it, in one transaction
     */
    private function close_shift_steps(array $cashup, array $parts): void
    {
        $order = ['cash', 'wallets', 'check'];
        $at = (int) array_search($parts['step'], $order, true);
        $action = (string) ($_POST['rpos_action'] ?? 'next');
        $again = function (string $step, array $errors) use ($cashup): void {
            echo $this->closing_form($cashup, ['step' => $step] + $_POST, $errors);
        };
        if ($action === 'back') {
            $again($order[max(0, $at - 1)], []);

            return;
        }
        $errors = $parts['errors'];
        if ($parts['counted'] === null && !isset($errors['closed_amount_cash'])) {
            $errors['closed_amount_cash'] = ['rpos_cashups_count_required', []];
        }
        if ($errors !== []) {
            $again('cash', $errors);

            return;
        }
        if ($at === 0) {
            $again('wallets', []);

            return;
        }
        foreach ($parts['wallets'] as $id => $c) {
            if ($c['counted'] === null) {
                $errors['wallet_' . $id] = $c['error'] ?? ['rpos_ewallet_counted_required', []];
            }
        }
        if ($errors !== []) {
            $again('wallets', $errors);

            return;
        }
        if ($at === 1 || $action !== 'submit') {
            $again('check', []);

            return;
        }
        $remark = trim(Office_rules::text($_POST, 'remark'));
        $so = (int) ($parts['figures']['short_over'] ?? 0);
        if (($so !== 0 || self::wallets_off($parts['wallets'])) && $remark === '') {
            $errors['remark'] = ['rpos_ewallet_remark_needed', []];
        } elseif (Office_rules::too_long($remark)) {
            $errors['remark'] = Office_rules::too_long_error('rpos_cashups_remark');
        }
        if ($errors !== []) {
            $again('check', $errors);

            return;
        }
        $store = $this->store();
        $now = date('Y-m-d H:i:s');
        try {
            $result = $this->db()->transaction(function () use ($store, $cashup, $parts, $remark, $now): array {
                $result = $store->close_shift((int) $cashup['cashup_id'], $this->person_id, (int) $parts['counted'], $parts['pieces'], $remark, $now, \Radiance\AppConfig::enabled('date_or_time_format'), null);
                if ($result['ok']) {
                    $this->keep_wallet_counts($parts['wallets'], (int) $cashup['cashup_id'], Wallet_store::CLOSING, $remark, $now);
                }

                return $result;
            });
        } catch (Throwable $e) {
            error_log('radiance-pos cashups/close_shift: ' . $e->getMessage());
            $result = ['ok' => false, 'error' => 'cashups_error_adding_updating', 'shift' => 0];
        }
        if (!$result['ok']) {
            $again('check', ['_' => [(string) $result['error'], []]]);

            return;
        }
        $shift = (string) $result['shift'];
        $message = $so === 0 ? \Radiance\Lang::line('rpos_cashups_shift_closed_even', $shift)
            : \Radiance\Lang::line($so < 0 ? 'rpos_cashups_shift_closed_short' : 'rpos_cashups_shift_closed_over', $shift, $this->currency(abs($so)));
        foreach ($parts['wallets'] as $c) {
            if ((int) $c['off'] !== 0) {
                $message .= ' ' . \Radiance\Lang::line((int) $c['off'] < 0 ? 'rpos_ewallet_closed_short' : 'rpos_ewallet_closed_over', (string) $c['wallet']['name'], $this->currency(abs((int) $c['off'])));
            }
        }
        $this->shift_done($message, (int) $cashup['cashup_id']);
    }

    /** The wallets counted at a shift's closing (#212): [name, counted, SHORT / OVER] each */
    private function closed_wallets(int $cashup_id): array
    {
        $out = [];
        foreach ($this->store()->wallets()->counts_of($cashup_id) as $wallet_id => $moments) {
            $count = $moments[Wallet_store::CLOSING] ?? null;
            $wallet = $count !== null ? $this->store()->wallets()->wallet((int) $wallet_id) : null;
            if ($wallet !== null) {
                $out[] = ['name' => (string) $wallet['name'], 'counted' => (int) $count['counted'], 'off' => (int) $count['counted'] - (int) $count['expected']];
            }
        }

        return $out;
    }

    /** What is wrong with the wallets' balances at an opening (#212): each typed, a remark when one differs */
    private function opening_wallet_errors(array $counts, string $remark): array
    {
        return Wallet_store::opening_errors($counts, $remark);
    }

    /**
     * The cash count slip's e-wallets (#212): each wallet counted with the shift, its opening and closing balances from
     * the app, its lines up to the closing and SHORT / OVER against the figure kept with it; '' for a count without any
     */
    private function slip_wallets(array $cashup): string
    {
        $counts = $this->store()->wallets()->counts_of((int) $cashup['cashup_id']);
        if ($counts === []) {
            return '';
        }
        \Radiance\Lang::load('rpos_ewallet');
        $rows = [];
        foreach ($counts as $wallet_id => $moments) {
            $wallet = $this->store()->wallets()->wallet((int) $wallet_id);
            if ($wallet === null) {
                continue;
            }
            $closing = $moments[Wallet_store::CLOSING] ?? null;
            $lines = $closing !== null ? $this->store()->wallets()->lines($wallet, (string) $closing['counted_at'], $this->store()->wallets()->count_before($closing)) : null;
            $rows[] = ['wallet' => $wallet, 'opening' => $moments[Wallet_store::OPENING] ?? null, 'closing' => $closing, 'lines' => $lines];
        }

        return $this->render('slip_wallets', [
            'rows' => $rows,
            'money' => fn (int $centavos): string => $this->currency($centavos),
            'time' => static fn (string $stored): string => Office_rules::show_datetime($stored, \Radiance\AppConfig::get('timeformat', 'h:i:s A')),
        ]);
    }

    /** POST cashups/choose_branch: count another of the person's branches' drawers (#165; the register sells from it too) */
    public function choose_branch(): void
    {
        $this->open(true);
        $location = (int) Office_rules::text($_POST, 'location_id');
        if (isset($this->branches()[$location])) {
            $_SESSION['rpos_sale_location'] = $location;
        }
        echo $this->today_html();
    }

    /**
     * The branch whose drawer this page counts (#165): in a shop with two branches or more, the one the person's register
     * sells from (their sales branches; the register's choice, rpos_sale_location), else their first; null: the shop's
     * one drawer (one branch, or someone with no sales branch)
     */
    private function branch(): ?int
    {
        if (!$this->store()->per_branch()) {
            return null;
        }
        $mine = $this->branches();
        if ($mine === []) {
            return null;
        }
        $chosen = (int) ($_SESSION['rpos_sale_location'] ?? 0);

        return isset($mine[$chosen]) ? $chosen : (int) array_key_first($mine);
    }

    /** The branches the person sells from (Stock_location::get_allowed_locations('sales'), as the register): id => name */
    private function branches(): array
    {
        $out = [];
        foreach ($this->db()->select(
            "SELECT s.location_id, s.location_name FROM {stock_locations} s JOIN {permissions} p ON p.location_id = s.location_id
             JOIN {grants} g ON g.permission_id = p.permission_id WHERE g.person_id = :person AND p.module_id = 'sales' AND s.deleted = 0 ORDER BY s.location_id",
            ['person' => $this->person_id]
        ) as $row) {
            $out[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $out;
    }

    /** An opening or a closing saved: the toast, the dialog closed, today's shifts and the history drawn again */
    private function shift_done(string $message, int $id): void
    {
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => $message],
            'rpos-table-refresh' => ['table' => $this->module_id(), 'highlight' => (string) $id],
            'rpos-dialog-close' => true,
            'rpos-cashup-today' => true,
        ]);
        header('HX-Reswap: none');
    }

    /**
     * Today's shifts (#110): the shift still open from an earlier day (with its closing), then the four buttons in
     * order, each shown only when it is due (Opening of Shift n while nothing is open and Shift n has no record yet;
     * Closing of Shift n while it is open), then each shift of the day in a few words
     */
    private function today_html(): string
    {
        $store = $this->store();
        $today = date('Y-m-d');
        $format = $this->datetime_format();
        $with_time = \Radiance\AppConfig::enabled('date_or_time_format');
        $branch = $this->branch();
        $open = $store->open_count(null, $branch);
        $shifts = [];
        $wallets_on = \Radiance\Wallets::on($this->db());
        foreach ($store->day_shifts($today, $branch) as $row) {
            $row['expected'] = null;
            $row['short_over'] = null;
            $row['gcash_counted'] = null;
            if ($row['open']) {
                $row['expected'] = $store->closing($row, date('Y-m-d H:i:s'), $with_time)['closed_amount_cash'];
            } else {
                $row['short_over'] = (int) $row['closed_amount_cash'] - $store->closing($row, (string) $row['close_date'], $with_time)['closed_amount_cash'];
                // GCash as the cashier read it (#166), when it was asked
                $row['gcash_counted'] = $store->gcash_counted((int) $row['cashup_id']);
                // #212: each wallet counted at its closing (only while e-wallets are on)
                $row['wallet_closings'] = $wallets_on ? $this->closed_wallets((int) $row['cashup_id']) : [];
                if ($row['gcash_counted'] !== null) {
                    $row['gcash_short_over'] = $store->reconcile($row, (string) $row['close_date'], $with_time, null, $row['gcash_counted'])['gcash_short_over'];
                }
            }
            $shifts[(int) $row['shift']] = $row;
        }
        $stale = $open !== null && substr((string) $open['open_date'], 0, 10) < $today ? $open + ['shift' => $store->shift_number($open)] : null;
        // #212: the e-wallets while the switch is on (all empty while off)
        $ewallet = $this->ewallet_parts($branch, $open);

        return $this->render('today', [
            'shifts' => $shifts,
            'next' => $open === null ? count($shifts) + 1 : null,
            'stale' => $stale,
            'today' => Office_rules::show_datetime($today . ' 00:00:00', \Radiance\AppConfig::get('dateformat', 'm/d/Y')),
            'stale_day' => $stale !== null ? Office_rules::show_datetime((string) $stale['open_date'], \Radiance\AppConfig::get('dateformat', 'm/d/Y')) : '',
            'time' => static fn (string $stored): string => Office_rules::show_datetime($stored, \Radiance\AppConfig::get('timeformat', 'h:i:s A')),
            'money' => fn (int $centavos): string => $this->currency($centavos),
            'format' => $format,
            // #165: the branch whose drawer this is, and the others the person may count
            'branch' => $branch,
            'branches' => $branch !== null ? $this->branches() : [],
            'ewallet_bar' => $ewallet['bar'],
            'ewallet_body' => $ewallet['body'],
            'wallet_now' => $ewallet['now'],
        ]);
    }

    /**
     * The opening form: the amount (the default, or what was typed), who and when; with e-wallets on (#212) each wallet's
     * balance from its app ($counts as typed, Cashups_wallets::wallet_counts) and, when one differs from its last count
     * and the moves since, the remark
     */
    private function opening_form(?string $typed, array $errors, ?array $counts = null, string $wallet_remark = ''): string
    {
        $store = $this->store();
        $default = Cashup_settings::default_amount();
        $branch = $this->branch();
        $open = $store->open_count(null, $branch);
        $person = $this->db()->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $this->person_id]);

        return $this->render('opening', [
            'shift' => count($store->day_shifts(date('Y-m-d'), $branch)) + 1,
            'branch_name' => $branch !== null ? (string) ($this->branches()[$branch] ?? '') : '',
            'blocked' => $open !== null ? $store->shift_number($open) : null,
            'amount_text' => $typed ?? ($default !== null ? $this->amount_text($default) : ''),
            'default_text' => $default !== null ? $this->currency($default) : '',
            'who' => trim(($person['first_name'] ?? '') . ' ' . ($person['last_name'] ?? '')),
            'when' => date($this->datetime_format()),
            'errors' => $errors,
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
            'wallets' => $counts ?? $this->wallet_counts($this->counted_wallets(), []),
            'wallet_remark' => $wallet_remark,
            'money_text' => fn (int $centavos): string => $this->currency($centavos),
            'time_text' => fn (string $stored): string => Office_rules::show_datetime($stored, $this->datetime_format()),
        ]);
    }

    /** The closing form: the cash counted (the total, or by bill and coin), the figures, the remark when needed */
    private function closing_form(?array $cashup, ?array $posted, array $errors): string
    {
        $store = $this->store();
        $parts = $cashup !== null ? $this->closing_parts($cashup, $posted ?? []) : null;

        // #212: with a wallet at the drawer's branch, the closing goes in three steps (views/closing_steps.php)
        return $this->render($parts !== null && $parts['steps'] ? 'closing_steps' : 'closing', [
            'cashup' => $cashup,
            'shift' => $cashup !== null ? $store->shift_number($cashup) : 0,
            'still_open' => $cashup !== null && (int) $cashup['deleted'] === 0 && $store->still_open($cashup),
            'parts' => $parts,
            'total_text' => $parts === null ? '' : ($parts['locked'] ? $parts['count_total'] : Office_rules::text($posted ?? [], 'closed_amount_cash')),
            'remark' => Office_rules::text($posted ?? [], 'remark'),
            'money_text' => fn (int $centavos): string => $this->currency($centavos),
            'time_text' => fn (string $stored): string => Office_rules::show_datetime($stored, \Radiance\AppConfig::get('timeformat', 'h:i:s A')),
            'opened' => $cashup !== null ? Office_rules::show_datetime((string) $cashup['open_date'], $this->datetime_format()) : '',
            'opened_by' => $cashup !== null ? trim(($cashup['open_first_name'] ?? '') . ' ' . ($cashup['open_last_name'] ?? '')) : '',
            'opening' => $cashup !== null ? $this->currency((int) $cashup['open_amount_cash']) : '',
            'errors' => $errors,
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
        ]);
    }

    /**
     * The closing as typed: the count by denomination (its sum is the cash counted) or the total, what is wrong with
     * them, and "Check the drawer" for the shift until now
     * @return array{counted: ?int, pieces: array<int, int>, errors: array, figures: array, figures_html: string, typed: array<int, string>, lines: array<int, string>, count_total: string, locked: bool, state: string}
     */
    private function closing_parts(array $cashup, array $post): array
    {
        $count = Cashup_rules::denominations($post);
        $errors = $count['errors'];
        $counted = null;
        if ($count['pieces'] !== []) {
            $counted = Cashup_rules::denominations_total($count['pieces']);
        } elseif (trim(Office_rules::text($post, 'closed_amount_cash')) !== '') {
            $amount = Office_rules::amount(Office_rules::text($post, 'closed_amount_cash'), false);
            if (($error = Office_rules::amount_error($amount, 'rpos_cashups_counted', 'rpos_cashups_count_required', 'cashups_amount_number')) !== null) {
                $errors['closed_amount_cash'] = $error;
            } elseif ($amount < 0) {
                $errors['closed_amount_cash'] = ['rpos_cashups_counted_negative', []];
            } else {
                $counted = $amount;
            }
        }
        // GCash as read from the GCash app (#166): asked when the shop takes GCash or the shift has any
        $gcash = null;
        $gcash_text = trim(Office_rules::text($post, 'gcash_counted'));
        if ($gcash_text !== '') {
            $amount = Office_rules::amount($gcash_text, false);
            if (($error = Office_rules::amount_error($amount, 'rpos_cashups_gcash_counted', 'rpos_cashups_gcash_required', 'cashups_amount_number')) !== null) {
                $errors['gcash_counted'] = $error;
            } elseif ($amount < 0) {
                $errors['gcash_counted'] = ['rpos_cashups_counted_negative', []];
            } else {
                $gcash = $amount;
            }
        }
        $figures = $this->store()->reconcile($cashup, date('Y-m-d H:i:s'), \Radiance\AppConfig::enabled('date_or_time_format'), $counted, $gcash);
        // #212: the drawer's branch has a wallet (e-wallets on): its balance in place of #166's "GCash received"
        $wallets = $this->counted_wallets($cashup);
        $steps = $wallets !== [];
        $wallet_counts = $steps ? $this->wallet_counts($wallets, $post) : [];
        $gcash_asked = !$steps && (\Radiance\AppConfig::get('payment_options_order') === 'cashgcash' || $figures['gcash_expected'] !== 0);
        if (!$gcash_asked) {
            $gcash = null;
            $figures['gcash_counted'] = null;
            $figures['gcash_short_over'] = null;
        }
        $given = is_array($post['denomination'] ?? null) ? $post['denomination'] : [];
        $typed = [];
        $lines = [];
        foreach (Cashup_rules::DENOMINATIONS as $value) {
            $text = $given[$value] ?? $given[(string) $value] ?? '';
            $typed[$value] = is_string($text) ? trim($text) : '';
            $lines[$value] = isset($count['pieces'][$value]) ? $this->amount_text($value * $count['pieces'][$value]) : '';
        }
        $so = $figures['short_over'];
        $gso = $figures['gcash_short_over'] ?? 0;
        foreach ($wallet_counts as $c) {
            $gso = $gso !== 0 ? $gso : (int) ($c['off'] ?? 0);
        }
        $step = Office_rules::text($post, 'step');

        return [
            'steps' => $steps,
            'step' => in_array($step, ['cash', 'wallets', 'check'], true) ? $step : 'cash',
            'wallets' => $wallet_counts,
            'counted' => $counted,
            'pieces' => $count['pieces'],
            'errors' => $errors,
            'figures' => $figures,
            'gcash' => $gcash,
            'gcash_asked' => $gcash_asked,
            'gcash_text' => $gcash_text,
            'figures_html' => $this->render('reconcile_figures', [
                'figures' => $figures,
                'gcash_asked' => $gcash_asked,
                'money' => fn (int $centavos): string => $this->currency($centavos),
                'signed' => fn (int $centavos): string => $this->signed($centavos),
            ]),
            'typed' => $typed,
            'lines' => $lines,
            'count_total' => $count['pieces'] !== [] ? $this->amount_text((int) $counted) : '',
            'locked' => $count['pieces'] !== [],
            'state' => $so === null ? 'pending' : ($so < 0 || ($so === 0 && $gso < 0) ? 'short' : ($so > 0 || $gso > 0 ? 'over' : 'even')),
        ];
    }

    // ------------------------------------------------------------------ the list

    protected function page(Table_list $list, array $result): array
    {
        $filters = self::filters($_GET, array_keys(Cashups_list::FILTERS));

        return ['today_html' => $this->today_html(), 'table_html' => $list->render($this->render('toolbar', [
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
        // a shift still open has no closing yet (#176): the closing's columns hold the opening's time and person until
        // then, so they would read as if it had been closed
        $closing = static fn (array $column): array => ['value' => static fn (array $r): string => !empty($r['_open']) ? '&mdash;' : ($column['value'])($r)];

        return $this->table->define([
            'id' => 'cashups',
            'url' => rpos_url('cashups/search'),
            'export_name' => 'cashups',
            'query' => $this->table->query(Cashups_list::spec($filters, $this->corrects() ? null : $this->person_id)),
            'key' => 'cashup_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('cashups_no_cashups_to_display'),
            // #156: other dates or the Deleted filter narrow it (a shift itself is opened with the buttons above)
            'filtered' => in_array(true, $filters['flags'], true) || $filters['start_date'] !== date('Y-m-d') || $filters['end_date'] !== date('Y-m-d'),
            'columns' => [
                'cashup_id' => ['title' => $L('cashups_id')],
                // no "...name" column, so the phone card has no headline
                'open_date' => ['title' => $L('cashups_opened_date')] + $date('open_date'),
                'open_employee_id' => ['title' => $L('cashups_open_employee')] + $name('open'),
                'open_amount_cash' => ['title' => $L('cashups_open_amount_cash')] + $money('open_amount_cash'),
                'transfer_amount_cash' => ['title' => $L('cashups_transfer_amount_cash')] + $money('transfer_amount_cash'),
                'close_date' => ['title' => $L('cashups_closed_date')] + $closing($date('close_date')),
                'close_employee_id' => ['title' => $L('cashups_close_employee')] + $closing($name('close')),
                'closed_amount_cash' => ['title' => $L('cashups_closed_amount_cash')] + $closing($money('closed_amount_cash')),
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
                // changed only by whoever may (#153): a closed count by the owner or an admin, until its day's Z-Reading
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static fn (array $r): string => match ($r['_change']) {
                        'yes' => Table_list::dialog_link(rpos_url('cashups/view/' . (int) $r['cashup_id']), $L('cashups_update'), '<span class="glyphicon glyphicon-edit"></span>', ['submit' => $L('common_submit')]),
                        'z' => '<span class="rpos-cashup-locked" title="' . rpos_e($L('rpos_cashups_locked_z')) . '" aria-label="' . rpos_e($L('rpos_cashups_locked_z')) . '"><span class="glyphicon glyphicon-lock"></span></span>',
                        default => '<span class="rpos-cashup-locked" title="' . rpos_e($L('rpos_cashups_locked_owner')) . '" aria-label="' . rpos_e($L('rpos_cashups_locked_owner')) . '"><span class="glyphicon glyphicon-lock"></span></span>',
                    },
                ],
            ],
            // each closed count against what its drawer should hold (closing()'s arithmetic, as the BIR readings)
            'prepare' => function (array $rows): array {
                $store = $this->store();
                $with_time = \Radiance\AppConfig::enabled('date_or_time_format');
                $corrects = $this->corrects();
                foreach ($rows as &$r) {
                    $open = $store->still_open($r);
                    $r['_open'] = $open;
                    $r['_short_over'] = $open ? null
                        : (int) $r['closed_amount_cash'] - $store->closing($r, (string) $r['close_date'], $with_time)['closed_amount_cash'];
                    $r['_change'] = $open ? 'yes' : (!$corrects ? 'owner' : ($this->z_locked($r) ? 'z' : 'yes'));
                    // #212: the wallets counted at its closing, off or even (null: none counted)
                    $r['_wallet_off'] = $open ? null : $store->wallets()->closing_off((int) $r['cashup_id']);
                }
                unset($r);

                return $rows;
            },
            // a phone shows each cash-up as its open date, then the total, who opened it, its id and how it came out
            'card_line' => fn (array $r): string => implode(' · ', array_map('rpos_e', array_filter([$this->currency((int) $r['closed_amount_total']), trim(($r['open_first_name'] ?? '') . ' ' . ($r['open_last_name'] ?? '')), '#' . (int) $r['cashup_id']], static fn (string $s): bool => $s !== ''))) . ' ' . $this->mark($r),
        ]);
    }

    // ------------------------------------------------------------------ who may change a count (#153)

    /** The owner or an admin (the Settings grant): corrects and deletes a closed count; a cashier keeps to their own */
    private function corrects(): bool
    {
        return $this->corrects ??= \Radiance\Grants::has($this->db(), $this->person_id, 'config');
    }

    /** A count of their own: opened or closed by them */
    private function mine(array $cashup): bool
    {
        return (int) $cashup['open_employee_id'] === $this->person_id || (int) $cashup['close_employee_id'] === $this->person_id;
    }

    /**
     * Refused (a toast, the dialog stays shut) unless the person may open this count to change it: a new one (no
     * count) or a closed one only the owner or an admin, someone else's never a cashier, a closed one never once its
     * day's Z-Reading is closed. An open count of their own (its closing) is a cashier's.
     */
    private function may_change(?array $cashup): void
    {
        $corrects = $this->corrects();
        if ($cashup === null) {
            if (!$corrects) {
                $this->refuse(\Radiance\Lang::line('rpos_cashups_new_by_shift'));
            }

            return;
        }
        if (!$corrects && !$this->mine($cashup)) {
            $this->refuse(\Radiance\Lang::line('rpos_cashups_not_yours'));
        }
        if ($this->store()->still_open($cashup)) {
            return;
        }
        if (!$corrects) {
            $this->refuse(\Radiance\Lang::line('rpos_cashups_closed_owner'));
        }
        if ($this->z_locked($cashup)) {
            $this->refuse(\Radiance\Lang::line('rpos_cashups_z_locked'));
        }
    }

    /** A closed count whose day a Z-Reading has closed: never changed again, by anyone */
    private function z_locked(array $cashup): bool
    {
        return !$this->store()->still_open($cashup) && $this->z_closed((string) $cashup['close_date']);
    }

    /**
     * A time a closed Z-Reading holds: inside a Z's span (from the previous Z's close, or the machine's first sale, to
     * its close), or on a day a Z was closed (a count made after the day's Z is that day's still). No BIR machine, no
     * Z: never.
     */
    private function z_closed(string $time): bool
    {
        if ($time === '') {
            return false;
        }
        try {
            return (int) $this->db()->value(
                'SELECT COUNT(*) FROM {rpos_z_readings} WHERE (from_time <= :at AND to_time >= :at2) OR substr(to_time, 1, 10) = substr(:at3, 1, 10)',
                ['at' => $time, 'at2' => $time, 'at3' => $time]
            ) > 0;
        } catch (Throwable $e) {
            return false;
        }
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
        $closing = $cashup !== null && $this->store()->still_open($cashup);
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
            $parts = $this->reconcile_parts($values + ['denomination' => $denominations, 'cashup_id' => (int) $cashup['cashup_id']]);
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
                ['open_date' => $open_date, 'open_amount_cash' => $amount('open_amount_cash') ?? 0, 'transfer_amount_cash' => $amount('transfer_amount_cash') ?? 0, 'cashup_id' => (int) ($form['cashup_id'] ?? 0)],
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
            return '<span class="rpos-cashup-chip rpos-cashup-chip-even">' . rpos_t('rpos_cashups_badge_even') . '</span>' . $this->wallet_mark($r);
        }

        return '<span class="rpos-cashup-chip rpos-cashup-chip-' . ($short_over < 0 ? 'short' : 'over') . '">'
            . rpos_t($short_over < 0 ? 'rpos_cashups_badge_short' : 'rpos_cashups_badge_over') . ' ' . rpos_e($this->currency(abs($short_over))) . '</span>' . $this->wallet_mark($r);
    }

    /** The list's wallet chip (#212): a count whose wallets were short or over at its closing; '' for any other */
    private function wallet_mark(array $r): string
    {
        $off = $r['_wallet_off'] ?? null;
        if ($off === null || $off === 0) {
            return '';
        }

        return ' <span class="rpos-cashup-chip rpos-cashup-chip-' . ($off < 0 ? 'short' : 'over') . '">' . rpos_e(\Radiance\Lang::line('rpos_ewallet_list_mark', \Radiance\Lang::line($off < 0 ? 'rpos_cashups_badge_short' : 'rpos_cashups_badge_over'), $this->currency(abs($off)))) . '</span>';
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
