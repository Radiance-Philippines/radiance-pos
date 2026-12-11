<?php
require_once __DIR__ . '/Wallet_store.php';
require_once dirname(__DIR__, 2) . '/reports/bir/Bir_device.php';
require_once dirname(__DIR__, 2) . '/sales/Sales_edit.php';

/**
 * Cash count's e-wallets (#212; owner's dialog 2026-11-02): the part of modules/cashups that shows only while the
 * shop's switch is on (core/Wallets) and the drawer's branch has a wallet. A trait of Cashups, so its pages, grants and
 * plumbing are Cash count's own.
 *
 *   GET  cashups/ewallet[?kind=&wallet=]  "Cash-in / Cash-out", the two steps (the same dialog from Cash count's E-wallet
 *   POST cashups/ewallet                  bar and from the register's button): 1 Amount (Cash-in or Cash-out, the
 *                                         wallet, the amount, the fee from its table, how a cash-out's fee is paid; what
 *                                         to collect, send and invoice), 2 Send and reference (the reference no., the
 *                                         customer's last 4 digits); "Save and print invoice" records it with its fee's
 *                                         invoice (Wallet_store::record) and shows the invoice and the slip to print.
 *                                         rpos_refresh: the step's figures again as the amount is typed (HTMX)
 *   GET  cashups/ewallet_void/{entry}     Void, with a reason (the Void permission, sales_delete), only while the shift
 *   POST cashups/ewallet_void/{entry}     is open; it voids the fee's invoice too
 *   GET  cashups/ewallet_move             Move money (the owner or an admin: the Settings grant): a top-up from this
 *   POST cashups/ewallet_move             drawer or from outside, a transfer out, wallet to drawer, an adjustment
 *   GET  cashups/ewallet_slip/{entry}     the customer's service slip (not an invoice), 80 mm
 *
 * Who: recording needs "Cash-in and cash-out" (cashups_ewallet, migrations/0039); every one of them needs the switch on
 * (409 off, in plain words), and a cash-in or cash-out the branch's shift open (the drawer moves).
 */
trait Cashups_wallets
{
    // ------------------------------------------------------------------ who and where

    /** The switch on (core/Wallets), or refused in plain words (409) */
    private function wallets_on(): void
    {
        if (!\Radiance\Wallets::on($this->db())) {
            $this->refuse(\Radiance\Lang::line('rpos_ewallet_off'), 409);
        }
    }

    private function may_record(): bool
    {
        return \Radiance\Grants::has($this->db(), $this->person_id, \Radiance\Wallets::PERMISSION);
    }

    private function wallet_store(): Wallet_store
    {
        return $this->store()->wallets();
    }

    /** The wallets of this page's drawer (its branch's and the whole shop's; every one for a shop with one drawer) */
    private function drawer_wallets(): array
    {
        return $this->wallet_store()->wallets($this->branch());
    }

    /**
     * An entry of one of this page's drawer wallets, else null (Aikido IDOR: another branch's entries are neither
     * shown, printed nor voided from here)
     * @return array<string, mixed>|null
     */
    private function drawer_entry(int $entry_id): ?array
    {
        $entry = $this->wallet_store()->entry($entry_id);
        $branch = $this->branch();
        if ($entry === null || ($branch === null && $this->store()->per_branch())) {
            return null; // a shop with a drawer per branch and none of them the person's
        }
        // archived wallets too: an entry of a wallet archived since still prints and voids at its own drawer
        $mine = array_map(static fn (array $w): int => (int) $w['wallet_id'], $this->wallet_store()->wallets($branch, true));

        return in_array((int) $entry['wallet_id'], $mine, true) ? $entry : null;
    }

    /** The branch a fee is sold at: the drawer's, else the person's first branch to sell from */
    private function sale_location(): int
    {
        $branch = $this->branch();
        if ($branch !== null) {
            return $branch;
        }
        $mine = $this->branches();

        return $mine !== [] ? (int) array_key_first($mine) : 1;
    }

    /**
     * The e-wallet parts of Cash count's page while the switch is on: its bar (views/ewallet_bar.php, under the shift's
     * button), its cards and the day's entries (views/ewallet_today.php, under the shifts), and what the open shift's
     * card says each wallet should hold now; all empty while off, the bar a note without a wallet here
     * @return array{bar: string, body: string, now: list<array{name: string, expected: int, opening: ?int, type: string}>}
     */
    private function ewallet_parts(?int $branch, ?array $open): array
    {
        $none = ['bar' => '', 'body' => '', 'now' => []];
        if (!\Radiance\Wallets::on($this->db())) {
            return $none;
        }
        $wallets = $this->wallet_store()->wallets($branch);
        $corrects = $this->corrects();
        if ($wallets === []) {
            // a wallet is added in Settings > E-wallets: whoever may save that tab (core/SettingsTabs, #320)
            return ['bar' => $this->render('ewallet_none', ['can_settings' => $corrects && \Radiance\SettingsTabs::may_edit($this->db(), $this->person_id, 'ewallets')]), 'body' => '', 'now' => []];
        }
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $cards = [];
        $shift_counts = $open !== null ? $this->wallet_store()->counts_of((int) $open['cashup_id']) : [];
        $should = [];
        foreach ($wallets as $wallet) {
            $lines = $this->wallet_store()->lines($wallet, $now);
            $cards[] = ['wallet' => $wallet, 'lines' => $lines];
            $opening = $shift_counts[(int) $wallet['wallet_id']][Wallet_store::OPENING] ?? null;
            $should[] = ['name' => (string) $wallet['name'], 'type' => (string) $wallet['payment_type'], 'expected' => (int) $lines['expected'], 'opening' => $opening !== null ? (int) $opening['counted'] : null];
        }
        $drawer = $open !== null ? $this->store()->reconcile($open, $now, \Radiance\AppConfig::enabled('date_or_time_format'), null) : null;
        $entries = $this->wallet_store()->entries(array_map(static fn (array $w): int => (int) $w['wallet_id'], $wallets), $today . ' 00:00:00', (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d') . ' 00:00:00');
        $offered = array_values(array_filter($wallets, static fn (array $w): bool => Wallet_store::offers($w, 'cash_in') || Wallet_store::offers($w, 'cash_out')));
        $data = [
            'wallets' => $wallets,
            'cards' => $cards,
            'drawer' => $drawer,
            'open' => $open,
            'entries' => $entries,
            'can_record' => $this->may_record() && $offered !== [],
            'can_move' => $corrects && \Radiance\Support::viewing() === 0,
            'can_void' => \Radiance\Grants::has($this->db(), $this->person_id, 'sales_delete'),
            'money' => fn (int $centavos): string => $this->currency($centavos),
            'signed' => fn (int $centavos): string => $this->signed($centavos),
            'time' => static fn (string $stored): string => Office_rules::show_datetime($stored, \Radiance\AppConfig::get('timeformat', 'h:i:s A')),
        ];

        return ['bar' => $this->render('ewallet_bar', $data), 'body' => $this->render('ewallet_today', $data), 'now' => $should];
    }

    // ------------------------------------------------------------------ Cash-in / Cash-out

    /** GET / POST cashups/ewallet: the two steps; see the trait's comment */
    public function ewallet(): void
    {
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $this->open($post);
        $this->ewallet_lang();
        $this->wallets_on();
        if (!$this->may_record()) {
            $this->refuse(\Radiance\Refusal::no_permission(\Radiance\Lang::line('rpos_ewallet_title'), $this->db(), $this->person_id));
        }
        $source = $post ? $_POST : $_GET;
        $state = $this->ewallet_state($source);
        if (!$post) {
            echo $this->ewallet_form('amount', $state, []);

            return;
        }
        if (isset($_POST['rpos_refresh'])) {
            // as the amount is typed: the figures under it, and the fee while it follows the table
            echo $this->render('ewallet_summary', $this->ewallet_view($state)) . ($state['fee_auto'] ? $this->render('ewallet_fee', $this->ewallet_view($state) + ['oob' => true]) : '');

            return;
        }
        $action = (string) ($_POST['rpos_action'] ?? 'next');
        $step = ($_POST['step'] ?? '') === 'send' ? 'send' : 'amount';
        if ($action === 'change' || $action === 'back') {
            echo $this->ewallet_form('amount', $state, []);

            return;
        }
        $errors = $this->ewallet_amount_errors($state);
        if ($errors !== [] || $step === 'amount') {
            echo $this->ewallet_form($errors !== [] ? 'amount' : 'send', $state, $errors);

            return;
        }
        $errors = $this->ewallet_send_errors($state);
        if ($errors !== []) {
            echo $this->ewallet_form('send', $state, $errors);

            return;
        }
        $db = $this->db();
        $machine = Bir_device::machine($db);
        try {
            $done = $this->wallet_store()->record($state['wallet'], [
                'kind' => $state['kind'], 'amount' => $state['amount'], 'fee' => $state['fee'], 'fee_paid' => $state['fee_paid'],
                'reference' => $state['reference'], 'customer_last4' => $state['last4'], 'table_fee' => $state['table_fee'],
            ], [
                'store' => new \Radiance\Pos\SqliteStore($db), 'machine' => $machine !== null ? new Bir_counter($db, (int) $machine['machine_id']) : null,
                'location' => $this->sale_location(), 'person' => $this->person_id, 'now' => date('Y-m-d H:i:s'), 'cashup_id' => (int) $state['open']['cashup_id'],
            ]);
        } catch (Wallet_refusal $e) {
            $key = $e->getMessage() === 'rpos_ewallet_reference_used' ? 'reference' : '_';
            echo $this->ewallet_form($key === '_' ? 'amount' : 'send', $state, [$key => [$e->getMessage(), []]]);

            return;
        } catch (Throwable $e) {
            error_log('radiance-pos cashups/ewallet: ' . $e->getMessage());
            echo $this->ewallet_form('send', $state, ['_' => ['rpos_ewallet_not_saved', []]]);

            return;
        }
        if ($done['page'] !== null) {
            // the fee's invoice prints as the register's just-completed sale does (not "REPRINT")
            $_SESSION['rpos_sale_receipt'] = serialize(['page' => $done['page'], 'time' => date('Y-m-d H:i:s'), 'print_after_sale' => true, 'email_receipt' => false]);
        }
        $entry = $this->wallet_store()->entry((int) $done['entry_id']);
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line($state['kind'] === 'cash_in' ? 'rpos_ewallet_saved_in' : 'rpos_ewallet_saved_out', $this->currency($state['amount']), (string) $state['wallet']['name'])],
            'rpos-cashup-today' => true,
        ]);
        echo $this->render('ewallet_done', $this->ewallet_view($state) + ['entry' => $entry, 'sale_id' => $done['sale_id'], 'fee_done' => $done['fee']]);
    }

    /**
     * The dialog as posted (or opened): the wallets offered here, the one chosen, the kind, the amount and fee, how the
     * fee is paid, the reference, and the shift open at the drawer
     */
    private function ewallet_state(array $source): array
    {
        $wallets = array_values(array_filter($this->drawer_wallets(), static fn (array $w): bool => Wallet_store::offers($w, 'cash_in') || Wallet_store::offers($w, 'cash_out')));
        $chosen = (int) Office_rules::text($source, 'wallet_id');
        if ($chosen === 0) {
            $chosen = (int) Office_rules::text($source, 'wallet');
        }
        $wallet = null;
        foreach ($wallets as $w) {
            if ((int) $w['wallet_id'] === $chosen) {
                $wallet = $w;
            }
        }
        $wallet ??= $wallets[0] ?? null;
        $kind = Office_rules::text($source, 'kind');
        if ($wallet !== null && !Wallet_store::offers($wallet, $kind)) {
            $kind = Wallet_store::offers($wallet, 'cash_in') ? 'cash_in' : 'cash_out';
        }
        $kind = $kind === 'cash_out' ? 'cash_out' : 'cash_in';
        $amount_text = trim(Office_rules::text($source, 'amount'));
        $amount = Office_rules::amount($amount_text, false);
        $amount_ok = is_int($amount) && $amount > 0;
        $service = $wallet['services'][$kind] ?? Wallet_store::default_services()[$kind];
        $table_fee = $amount_ok ? Wallet_store::fee($service, (int) $amount) : 0;
        // the fee follows the table until the cashier types another (fee_for: the amount the shown fee was worked out for)
        $fee_text = trim(Office_rules::text($source, 'fee'));
        $fee_for = Office_rules::amount(trim(Office_rules::text($source, 'fee_for')), false);
        $shown_fee = Office_rules::amount($fee_text, false);
        $was_table = $fee_text === '' || (is_int($fee_for) && is_int($shown_fee) && $shown_fee === Wallet_store::fee($service, max(0, $fee_for)))
            || Office_rules::text($source, 'kind_was') !== '' && Office_rules::text($source, 'kind_was') !== $kind
            || (int) Office_rules::text($source, 'wallet_was') !== 0 && (int) Office_rules::text($source, 'wallet_was') !== (int) ($wallet['wallet_id'] ?? 0);
        $editable = (int) ($wallet['fee_editable'] ?? 1) === 1;
        $fee_auto = $was_table || !$editable;
        $fee = $fee_auto ? $table_fee : $shown_fee;
        $fee_paid = Office_rules::text($source, 'fee_paid');
        $changed = (Office_rules::text($source, 'kind_was') !== '' && Office_rules::text($source, 'kind_was') !== $kind)
            || ((int) Office_rules::text($source, 'wallet_was') !== 0 && (int) Office_rules::text($source, 'wallet_was') !== (int) ($wallet['wallet_id'] ?? 0));
        if ($changed) {
            $fee_paid = ''; // another kind or wallet: its own usual way
        }
        if ($kind !== 'cash_out') {
            $fee_paid = Wallet_store::FEE_CASH;
        } elseif ($fee_paid !== Wallet_store::FEE_CASH && $fee_paid !== Wallet_store::FEE_WALLET) {
            $fee_paid = (string) $service['fee_paid'];
        }

        return [
            'wallets' => $wallets,
            'wallet' => $wallet,
            'kind' => $kind,
            'amount_text' => $amount_text,
            'amount' => $amount_ok ? (int) $amount : 0,
            'amount_raw' => $amount,
            'fee' => is_int($fee) ? $fee : 0,
            'fee_raw' => $fee,
            'fee_text' => $fee_auto ? ($amount_ok ? $this->amount_text($table_fee) : '') : $fee_text,
            'fee_auto' => $fee_auto,
            'editable' => $editable,
            'table_fee' => $table_fee,
            'service' => $service,
            'fee_paid' => $fee_paid,
            'reference' => Wallet_store::reference(Office_rules::text($source, 'reference')),
            'reference_text' => trim(Office_rules::text($source, 'reference')),
            'last4' => trim(Office_rules::text($source, 'customer_last4')),
            'open' => $this->store()->open_count(null, $this->branch()),
        ];
    }

    /** What is wrong with step 1 */
    private function ewallet_amount_errors(array $s): array
    {
        $errors = [];
        if ($s['wallet'] === null) {
            return ['_' => ['rpos_ewallet_no_wallet', []]];
        }
        if ($s['open'] === null) {
            return ['_' => ['rpos_ewallet_open_first', []]];
        }
        if ($s['amount_text'] === '') {
            $errors['amount'] = ['rpos_ewallet_amount_required', []];
        } elseif (($error = Office_rules::amount_error($s['amount_raw'], 'rpos_ewallet_amount', 'rpos_ewallet_amount_required', 'cashups_amount_number')) !== null) {
            $errors['amount'] = $error;
        } elseif ($s['amount'] <= 0) {
            $errors['amount'] = ['rpos_ewallet_amount_required', []];
        }
        if (!$s['fee_auto']) {
            if (($error = Office_rules::amount_error($s['fee_raw'], 'rpos_ewallet_fee', 'rpos_ewallet_fee_required', 'cashups_amount_number')) !== null) {
                $errors['fee'] = $error;
            } elseif ($s['fee_raw'] < 0) {
                $errors['fee'] = ['rpos_ewallet_fee_negative', []];
            }
        }

        return $errors;
    }

    /** What is wrong with step 2: the reference no. (required, not used before on this wallet), the last 4 digits */
    private function ewallet_send_errors(array $s): array
    {
        $errors = [];
        if ($s['reference'] === '') {
            $errors['reference'] = ['rpos_ewallet_reference_required', []];
        } elseif (preg_match('/^[A-Za-z0-9]{4,40}$/', $s['reference']) !== 1) {
            $errors['reference'] = ['rpos_ewallet_reference_invalid', []];
        } elseif ($this->wallet_store()->reference_used((int) $s['wallet']['wallet_id'], $s['reference'])) {
            $errors['reference'] = ['rpos_ewallet_reference_used', []];
        }
        if ($s['last4'] !== '' && preg_match('/^\d{4}$/', $s['last4']) !== 1) {
            $errors['customer_last4'] = ['rpos_ewallet_last4_invalid', []];
        }

        return $errors;
    }

    /** What the dialog's views read */
    private function ewallet_view(array $s): array
    {
        $now = date('Y-m-d H:i:s');
        $wallet_now = $s['wallet'] !== null ? $this->wallet_store()->expected($s['wallet'], $now) : 0;
        $drawer_now = $s['open'] !== null ? (int) $this->store()->closing($s['open'], $now, \Radiance\AppConfig::enabled('date_or_time_format'))['closed_amount_cash'] : null;
        $fee_in_wallet = $s['kind'] === 'cash_out' && $s['fee_paid'] === Wallet_store::FEE_WALLET;

        return $s + [
            'collect' => $s['kind'] === 'cash_in' ? $s['amount'] + $s['fee'] : ($fee_in_wallet ? 0 : $s['fee']),
            'customer_sends' => $s['kind'] === 'cash_out' ? $s['amount'] + ($fee_in_wallet ? $s['fee'] : 0) : 0,
            'wallet_now' => $wallet_now,
            'drawer_now' => $drawer_now,
            'enough' => $s['kind'] === 'cash_in' ? $wallet_now >= $s['amount'] : ($drawer_now ?? 0) >= $s['amount'],
            'money' => fn (int $centavos): string => $this->currency($centavos),
            'amount_text_of' => fn (int $centavos): string => $this->amount_text($centavos),
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
            'percent' => static fn (int $bp): string => rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.'),
        ];
    }

    private function ewallet_form(string $step, array $state, array $errors): string
    {
        return $this->render('ewallet_form', $this->ewallet_view($state) + ['step' => $step, 'errors' => $errors]);
    }

    /** The e-wallet wording, for every page of the trait */
    private function ewallet_lang(): void
    {
        foreach (['rpos_ewallet', 'rpos_void'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    // ------------------------------------------------------------------ Void

    /** GET / POST cashups/ewallet_void/{entry}: the reason, then the entry and its fee's invoice voided */
    public function ewallet_void(): void
    {
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $this->open($post);
        $this->ewallet_lang();
        $this->wallets_on();
        $db = $this->db();
        if (!\Radiance\Grants::has($db, $this->person_id, 'sales_delete')) {
            $this->refuse(\Radiance\Lang::line('rpos_ewallet_void_permission'));
        }
        $id = $this->segment_id();
        $entry = $id !== null ? $this->drawer_entry($id) : null;
        $problem = $this->void_problem($entry);
        $reason = trim(Office_rules::text($_POST, 'reason'));
        if (!$post || $problem !== null) {
            echo $this->render('ewallet_void', ['entry' => $entry, 'problem' => $problem, 'reason' => $reason, 'errors' => [],
                'money' => fn (int $c): string => $this->currency($c), 'kind_label' => fn (string $k): string => \Radiance\Lang::line('rpos_ewallet_kind_' . $k)]);

            return;
        }
        $errors = [];
        if ($reason === '') {
            $errors['reason'] = ['rpos_ewallet_void_reason_required', []];
        } elseif (Office_rules::too_long($reason, Wallet_store::TEXT_MAX)) {
            $errors['reason'] = Office_rules::too_long_error('rpos_ewallet_void_reason', Wallet_store::TEXT_MAX);
        }
        if ($errors === []) {
            try {
                $store = new \Radiance\Pos\SqliteStore($db);
                $editor = new Sales_edit($db, $store, new \Radiance\Pos\Shop($store->config()));
                $now = date('Y-m-d H:i:s');
                $words = \Radiance\Lang::line('rpos_ewallet_void_text', \Radiance\Lang::line('rpos_ewallet_kind_' . $entry['kind']), $reason);
                $this->wallet_store()->void((int) $entry['entry_id'], $reason, $this->person_id, $now, function (int $sale_id, string $why) use ($editor, $now, $words): void {
                    $result = $editor->void($sale_id, $this->person_id, $now, \Radiance\Pos\Voids::OTHER, mb_substr($words, 0, \Radiance\Pos\Voids::TEXT_MAX));
                    if ($result['errors'] !== []) {
                        throw new Wallet_refusal((string) $result['errors'][0][0]);
                    }
                });
            } catch (Wallet_refusal $e) {
                $errors['_'] = [$e->getMessage(), []];
            } catch (Throwable $e) {
                error_log('radiance-pos cashups/ewallet_void: ' . $e->getMessage());
                $errors['_'] = ['rpos_ewallet_not_saved', []];
            }
        }
        if ($errors !== []) {
            echo $this->render('ewallet_void', ['entry' => $entry, 'problem' => null, 'reason' => $reason, 'errors' => $errors,
                'money' => fn (int $c): string => $this->currency($c), 'kind_label' => fn (string $k): string => \Radiance\Lang::line('rpos_ewallet_kind_' . $k)]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_ewallet_voided', \Radiance\Lang::line('rpos_ewallet_kind_' . $entry['kind']), $this->currency((int) $entry['amount']))],
            'rpos-dialog-close' => true,
            'rpos-cashup-today' => true,
        ]);
        header('HX-Reswap: none');
    }

    /** Why an entry can't be voided now (a language key), or null: voided already, or its shift (or its day) closed */
    private function void_problem(?array $entry): ?string
    {
        if ($entry === null) {
            return 'rpos_ewallet_entry_missing';
        }
        if ($entry['voided_at'] !== null) {
            return 'rpos_ewallet_void_already';
        }
        if (!in_array((string) $entry['kind'], Wallet_store::SERVICES, true)) {
            return 'rpos_ewallet_void_service_only';
        }
        $cashup = $entry['cashup_id'] !== null ? $this->store()->cashup((int) $entry['cashup_id']) : null;
        if ($cashup === null || (int) $cashup['deleted'] !== 0 || !$this->store()->still_open($cashup)) {
            return 'rpos_ewallet_void_closed';
        }

        return null;
    }

    // ------------------------------------------------------------------ Move money

    /** GET / POST cashups/ewallet_move: the owner's or an admin's move of a wallet's money */
    public function ewallet_move(): void
    {
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $this->open($post);
        $this->ewallet_lang();
        $this->wallets_on();
        if (!$this->corrects() || \Radiance\Support::viewing() !== 0) {
            $this->refuse(\Radiance\Lang::line('rpos_ewallet_move_owner'));
        }
        $wallets = $this->drawer_wallets();
        $source = $post ? $_POST : $_GET;
        $chosen = (int) Office_rules::text($source, 'wallet_id');
        $wallet = null;
        foreach ($wallets as $w) {
            if ((int) $w['wallet_id'] === $chosen) {
                $wallet = $w;
            }
        }
        $wallet ??= $wallets[0] ?? null;
        $kind = Office_rules::text($source, 'kind');
        $kind = in_array($kind, Wallet_store::MOVES, true) ? $kind : 'top_up_drawer';
        $values = ['wallet_id' => (string) ($wallet['wallet_id'] ?? ''), 'kind' => $kind, 'amount' => trim(Office_rules::text($source, 'amount')), 'cash' => trim(Office_rules::text($source, 'cash')),
            'direction' => Office_rules::text($source, 'direction') === 'minus' ? 'minus' : 'plus', 'reference' => trim(Office_rules::text($source, 'reference')), 'reason' => trim(Office_rules::text($source, 'reason'))];
        $open = $this->store()->open_count(null, $this->branch());
        $view = fn (array $errors): string => $this->render('ewallet_move', ['wallets' => $wallets, 'wallet' => $wallet, 'values' => $values, 'errors' => $errors, 'open' => $open,
            'money' => fn (int $c): string => $this->currency($c), 'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'), 'currency_after' => $this->currency_after(),
            'wallet_now' => $wallet !== null ? $this->wallet_store()->expected($wallet, date('Y-m-d H:i:s')) : 0]);
        if (!$post || ($_POST['rpos_action'] ?? '') === 'change') {
            echo $view([]);

            return;
        }
        $errors = [];
        if ($wallet === null) {
            $errors['_'] = ['rpos_ewallet_no_wallet', []];
        }
        $amount = Office_rules::amount($values['amount'], true);
        if (($error = Office_rules::amount_error($amount, 'rpos_ewallet_amount', 'rpos_ewallet_amount_required', 'cashups_amount_number')) !== null) {
            $errors['amount'] = $error;
        } elseif ($amount <= 0) {
            $errors['amount'] = ['rpos_ewallet_amount_required', []];
        }
        $cash = 0;
        if ($kind === 'top_up_drawer') {
            $cash = Office_rules::amount($values['cash'] !== '' ? $values['cash'] : $values['amount'], true);
            if (($error = Office_rules::amount_error($cash, 'rpos_ewallet_move_cash', 'rpos_ewallet_amount_required', 'cashups_amount_number')) !== null) {
                $errors['cash'] = $error;
            } elseif (is_int($amount) && $cash < $amount) {
                $errors['cash'] = ['rpos_ewallet_move_cash_less', []];
            }
        }
        if (in_array($kind, ['top_up_drawer', 'to_drawer'], true) && $open === null) {
            $errors['_'] = ['rpos_ewallet_open_first', []];
        }
        if ($kind === 'adjust' && $values['reason'] === '') {
            $errors['reason'] = ['rpos_ewallet_move_reason_required', []];
        }
        if (Office_rules::too_long($values['reason'], Wallet_store::TEXT_MAX)) {
            $errors['reason'] = Office_rules::too_long_error('rpos_ewallet_move_reason', Wallet_store::TEXT_MAX);
        }
        $reference = Wallet_store::reference($values['reference']);
        if ($reference !== '' && preg_match('/^[A-Za-z0-9]{4,40}$/', $reference) !== 1) {
            $errors['reference'] = ['rpos_ewallet_reference_invalid', []];
        } elseif ($wallet !== null && $this->wallet_store()->reference_used((int) $wallet['wallet_id'], $reference)) {
            $errors['reference'] = ['rpos_ewallet_reference_used', []];
        }
        if ($errors !== []) {
            echo $view($errors);

            return;
        }
        try {
            $this->wallet_store()->move($wallet, ['kind' => $kind, 'amount' => $kind === 'adjust' && $values['direction'] === 'minus' ? -(int) $amount : (int) $amount, 'cash' => (int) $cash,
                'reference' => $reference, 'reason' => $values['reason']], $open !== null ? (int) $open['cashup_id'] : null, $this->person_id, date('Y-m-d H:i:s'));
        } catch (Wallet_refusal $e) {
            echo $view(['reference' => [$e->getMessage(), []]]);

            return;
        } catch (Throwable $e) {
            error_log('radiance-pos cashups/ewallet_move: ' . $e->getMessage());
            echo $view(['_' => ['rpos_ewallet_not_saved', []]]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_ewallet_moved', \Radiance\Lang::line('rpos_ewallet_move_' . $kind), (string) $wallet['name'])],
            'rpos-dialog-close' => true,
            'rpos-cashup-today' => true,
        ]);
        header('HX-Reswap: none');
    }

    // ------------------------------------------------------------------ the customer's slip

    /** GET cashups/ewallet_slip/{entry}: the service slip, not an invoice (80 mm) */
    public function ewallet_slip(): void
    {
        $this->open();
        $this->ewallet_lang();
        $this->wallets_on();
        $id = $this->segment_id();
        $entry = $id !== null ? $this->drawer_entry($id) : null;
        if ($entry === null || !in_array($entry['kind'], Wallet_store::SERVICES, true)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo \Radiance\Lang::line('rpos_ewallet_entry_missing');

            return;
        }
        header('Cache-Control: no-store');
        echo $this->render('ewallet_slip', [
            'entry' => $entry,
            'shop' => \Radiance\AppConfig::get('company'),
            'address' => \Radiance\AppConfig::get('address'),
            'when' => Office_rules::show_datetime((string) $entry['created_at'], $this->datetime_format()),
            'amount_text' => fn (int $c): string => $this->amount_text($c),
            'invoice' => $entry['sale_id'] !== null ? ($entry['invoice_no'] !== null ? str_pad((string) $entry['invoice_no'], 9, '0', STR_PAD_LEFT) : 'POS ' . (int) $entry['sale_id']) : null,
        ]);
    }

    // ------------------------------------------------------------------ the counts at the opening and the closing

    /**
     * The wallets' balances typed at an opening or a closing (wallet_counted[<id>]), checked against what each should
     * hold now: counted (null: not typed or not a number), expected, its lines, the error to show
     * @return array<int, array{wallet: array, text: string, counted: ?int, lines: array, expected: int, off: ?int, error: ?array}>
     */
    private function wallet_counts(array $wallets, array $post): array
    {
        return $this->wallet_store()->typed_counts($wallets, $post, date('Y-m-d H:i:s'));
    }

    /** Whether any wallet counted is off (a remark is asked) */
    private static function wallets_off(array $counts): bool
    {
        return Wallet_store::any_off($counts);
    }

    /** The counts kept with a shift (in the opening's or closing's own transaction) */
    private function keep_wallet_counts(array $counts, int $cashup_id, string $moment, string $remark, string $now): void
    {
        $this->wallet_store()->keep_counts($counts, $cashup_id, $moment, $remark, $this->person_id, $now);
    }

    /** The wallets a shift's opening or closing asks (the switch on, the branch's wallets), [] for none */
    private function counted_wallets(?array $cashup = null): array
    {
        if (!\Radiance\Wallets::on($this->db())) {
            return [];
        }
        $branch = $cashup !== null ? $this->store()->branch($cashup) : ($this->branch() ?? 0);

        return $this->wallet_store()->wallets($branch > 0 ? $branch : null);
    }
}
