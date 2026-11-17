<?php
/**
 * The activity log's list, print view and CSV (#97): the filters of a request, the SQL (modules/table's Table_query
 * spec, newest first), the name of every action and what kind it is, and the CSV. Plain PHP, unit-tested
 * (tests/ActivityLogTest.php).
 */
final class Activity_list
{
    /** at most this many rows on paper and in a CSV (narrower dates for the rest) */
    public const PRINT_MAX = 5000;
    public const CSV_MAX = 100000;

    /** The kinds of action the filter offers, with their names: an action "sale.voided" is of the kind "sale" */
    public const GROUPS = [
        'auth' => 'rpos_activity_group_auth',
        'sale' => 'rpos_activity_group_sale',
        'receiving' => 'rpos_activity_group_receiving',
        'item' => 'rpos_activity_group_item',
        'customer' => 'rpos_activity_group_customer',
        'employee' => 'rpos_activity_group_employee',
        'settings' => 'rpos_activity_group_settings',
        'machine' => 'rpos_activity_group_machine',
        'z' => 'rpos_activity_group_z',
        'cashup' => 'rpos_activity_group_cashup',
        'setup' => 'rpos_activity_group_setup',
        'shop' => 'rpos_activity_group_shop',
        'support' => 'rpos_activity_group_support',
        'activity' => 'rpos_activity_group_activity',
        'report' => 'rpos_activity_group_report',
        // GCash and the other e-wallets (#212)
        'wallet' => 'rpos_activity_group_wallet',
        // the access keys from the admin (#213, core/AccessKey, modules/login key, modules/guard)
        'access_key' => 'rpos_activity_group_access_key',
        // the PCs paired with the shop and their sync (radiance-pos-apps#6, modules/devices, modules/sync, core/Sync)
        'device' => 'rpos_activity_group_device',
        'sync' => 'rpos_activity_group_sync',
        // signing in with Google (migrations/0048, core/Google, core/GoogleLinks)
        'google' => 'rpos_activity_group_google',
        // the shop's incoming webhooks (#382, modules/webhooks, core/Hooks)
        'hook' => 'rpos_activity_group_hook',
    ];

    /** Every action core/Activity is called with, and its name on the screen */
    public const ACTIONS = [
        'auth.sign_in' => 'rpos_activity_action_auth_sign_in',
        'auth.sign_out' => 'rpos_activity_action_auth_sign_out',
        'auth.failed' => 'rpos_activity_action_auth_failed',
        // a shop's admin's own password in place of the one the shop was made with (core/NewPassword, the step and sync)
        'auth.new_password' => 'rpos_activity_action_auth_new_password',
        'auth.new_password_declined' => 'rpos_activity_action_auth_new_password_declined',
        // the password asked again at a Retired shop, answered by Radiance ID or its cache (core/RadianceIdRetired, #366)
        'auth.confirmed' => 'rpos_activity_action_auth_confirmed',
        'auth.confirm_failed' => 'rpos_activity_action_auth_confirm_failed',
        // the shop followed Radiance ID for what both keep: a username, a deletion, a password date (core/RadianceIdCache, #366)
        'iam.followed' => 'rpos_activity_action_iam_followed',
        // the owner banned them in Radiance ID (core/RadianceIdBans, #368): put on the shop's list, taken off it, an open session ended
        'iam.banned' => 'rpos_activity_action_iam_banned',
        'iam.unbanned' => 'rpos_activity_action_iam_unbanned',
        'iam.session_ended' => 'rpos_activity_action_iam_session_ended',
        // Radiance ID said yes and the shop's own record said no: refused (core/RadianceIdDecide, #360)
        'iam.mismatch' => 'rpos_activity_action_iam_mismatch',
        // passkeys (Profile > Passkeys, core/Passkeys): a sign-in with one is auth.sign_in, its summary naming it
        'passkey.added' => 'rpos_activity_action_passkey_added',
        'passkey.removed' => 'rpos_activity_action_passkey_removed',
        // Google (Profile, Office > Employees, core/GoogleLinks): a sign-in with it is auth.sign_in, its summary saying Google
        'google.linked' => 'rpos_activity_action_google_linked',
        'google.unlinked' => 'rpos_activity_action_google_unlinked',
        'google.refused' => 'rpos_activity_action_google_refused',
        'google.password_reset' => 'rpos_activity_action_google_password_reset',
        'google.session_ended' => 'rpos_activity_action_google_session_ended',
        // the shop's incoming webhooks (#382, Office > Webhooks): a hook made, changed, switched, deleted; a call run again; a payment's
        // reference noted on a sale
        'hook.created' => 'rpos_activity_action_hook_created',
        'hook.changed' => 'rpos_activity_action_hook_changed',
        'hook.secret_rotated' => 'rpos_activity_action_hook_secret_rotated',
        'hook.turned_on' => 'rpos_activity_action_hook_turned_on',
        'hook.turned_off' => 'rpos_activity_action_hook_turned_off',
        'hook.deleted' => 'rpos_activity_action_hook_deleted',
        'hook.replayed' => 'rpos_activity_action_hook_replayed',
        'sale.payment_ref' => 'rpos_activity_action_sale_payment_ref',
        'sale.completed' => 'rpos_activity_action_sale_completed',
        'sale.returned' => 'rpos_activity_action_sale_returned',
        'sale.suspended' => 'rpos_activity_action_sale_suspended',
        'sale.quote' => 'rpos_activity_action_sale_quote',
        'sale.work_order' => 'rpos_activity_action_sale_work_order',
        'sale.edited' => 'rpos_activity_action_sale_edited',
        'sale.voided' => 'rpos_activity_action_sale_voided',
        'sale.canceled' => 'rpos_activity_action_sale_canceled',
        'sale.status' => 'rpos_activity_action_sale_status',
        'sale.note' => 'rpos_activity_action_sale_note',
        'sale.void_printed' => 'rpos_activity_action_sale_void_printed',
        'sale.refused' => 'rpos_activity_action_sale_refused',
        'receiving.completed' => 'rpos_activity_action_receiving_completed',
        'receiving.changed' => 'rpos_activity_action_receiving_changed',
        'receiving.deleted' => 'rpos_activity_action_receiving_deleted',
        'item.created' => 'rpos_activity_action_item_created',
        'item.price' => 'rpos_activity_action_item_price',
        'item.stock' => 'rpos_activity_action_item_stock',
        'item.bulk' => 'rpos_activity_action_item_bulk',
        'item.import' => 'rpos_activity_action_item_import',
        'item.deleted' => 'rpos_activity_action_item_deleted',
        'item.restored' => 'rpos_activity_action_item_restored',
        'item.scan_photo_added' => 'rpos_activity_action_item_scan_photo_added',
        'item.scan_photo_removed' => 'rpos_activity_action_item_scan_photo_removed',
        'customer.discount' => 'rpos_activity_action_customer_discount',
        'employee.saved' => 'rpos_activity_action_employee_saved',
        'employee.deleted' => 'rpos_activity_action_employee_deleted',
        'settings.saved' => 'rpos_activity_action_settings_saved',
        'settings.locations' => 'rpos_activity_action_settings_locations',
        'settings.location_archived' => 'rpos_activity_action_settings_location_archived',
        'settings.location_restored' => 'rpos_activity_action_settings_location_restored',
        'machine.saved' => 'rpos_activity_action_machine_saved',
        'machine.removed' => 'rpos_activity_action_machine_removed',
        'machine.device_set' => 'rpos_activity_action_machine_device_set',
        'machine.device_cleared' => 'rpos_activity_action_machine_device_cleared',
        'z.closed' => 'rpos_activity_action_z_closed',
        'cashup.opened' => 'rpos_activity_action_cashup_opened',
        'cashup.closed' => 'rpos_activity_action_cashup_closed',
        'cashup.changed' => 'rpos_activity_action_cashup_changed',
        'cashup.deleted' => 'rpos_activity_action_cashup_deleted',
        'cashup.restored' => 'rpos_activity_action_cashup_restored',
        'cashup.cash_in' => 'rpos_activity_action_cashup_cash_in',
        'cashup.cash_out' => 'rpos_activity_action_cashup_cash_out',
        'cashup.cash_move_voided' => 'rpos_activity_action_cashup_cash_move_voided',
        'setup.step' => 'rpos_activity_action_setup_step',
        'setup.skipped' => 'rpos_activity_action_setup_skipped',
        'shop.mode' => 'rpos_activity_action_shop_mode',
        // the free training (#104, modules/training)
        'shop.training_requested' => 'rpos_activity_action_shop_training_requested',
        'shop.training_cancelled' => 'rpos_activity_action_shop_training_cancelled',
        // Radiance support's pass from the admin (#124, modules/sso; its session's end in modules/guard)
        'support.signed_in' => 'rpos_activity_action_support_signed_in',
        'support.signed_out' => 'rpos_activity_action_support_signed_out',
        'support.refused' => 'rpos_activity_action_support_refused',
        // viewing the shop as an employee, and leaving for the admin (#130, modules/sso)
        'support.viewed_as' => 'rpos_activity_action_support_viewed_as',
        'support.view_ended' => 'rpos_activity_action_support_view_ended',
        'support.left' => 'rpos_activity_action_support_left',
        // an access key from the admin (#213): signed in, refused, too many tries, its session ended (expired, turned off)
        'access_key.signed_in' => 'rpos_activity_action_access_key_signed_in',
        'access_key.failed' => 'rpos_activity_action_access_key_failed',
        'access_key.limited' => 'rpos_activity_action_access_key_limited',
        'access_key.ended' => 'rpos_activity_action_access_key_ended',
        // a Notice to Explain made (#132, modules/nte)
        'nte.made' => 'rpos_activity_action_nte_made',
        // a supplier's paper filed or removed (#140, modules/supplier_papers)
        'expense.deleted' => 'rpos_activity_action_expense_deleted',
        'expense.restored' => 'rpos_activity_action_expense_restored',
        'expense.recurring' => 'rpos_activity_action_expense_recurring',
        'expense.recurring_stopped' => 'rpos_activity_action_expense_recurring_stopped',
        'expense.recurring_skipped' => 'rpos_activity_action_expense_recurring_skipped',
        'papers.added' => 'rpos_activity_action_papers_added',
        'papers.removed' => 'rpos_activity_action_papers_removed',
        // where a person's Refer & earn ₱500 goes (#171, modules/refer)
        'person.referral_gcash' => 'rpos_activity_action_person_referral_gcash',
        // the shop's phones (#172, modules/phones, modules/api)
        'phone.link_shown' => 'rpos_activity_action_phone_link_shown',
        'phone.linked' => 'rpos_activity_action_phone_linked',
        'phone.unlinked' => 'rpos_activity_action_phone_unlinked',
        'phone.approved' => 'rpos_activity_action_phone_approved',
        'phone.approved_alone' => 'rpos_activity_action_phone_approved_alone',
        'phone.rejected' => 'rpos_activity_action_phone_rejected',
        // the time clock (#173, modules/clock, modules/api)
        'clock.device_set' => 'rpos_activity_action_clock_device_set',
        'clock.device_ended' => 'rpos_activity_action_clock_device_ended',
        'clock.spot_set' => 'rpos_activity_action_clock_spot_set',
        'clock.punch_in' => 'rpos_activity_action_clock_punch_in',
        'clock.punch_out' => 'rpos_activity_action_clock_punch_out',
        'clock.fix' => 'rpos_activity_action_clock_fix',
        // the shop's time clock switch (#210, Settings > Time clock; core/TimeClock::turn)
        'clock.turned_on' => 'rpos_activity_action_clock_turned_on',
        'clock.turned_off' => 'rpos_activity_action_clock_turned_off',
        // GCash and the other e-wallets (#212, core/Wallets, modules/cashups Wallet_store, Settings > E-wallets, expenses)
        'wallet.turned_on' => 'rpos_activity_action_wallet_turned_on',
        'wallet.turned_off' => 'rpos_activity_action_wallet_turned_off',
        'wallet.created' => 'rpos_activity_action_wallet_created',
        'wallet.changed' => 'rpos_activity_action_wallet_changed',
        'wallet.archived' => 'rpos_activity_action_wallet_archived',
        'wallet.restored' => 'rpos_activity_action_wallet_restored',
        'wallet.counted' => 'rpos_activity_action_wallet_counted',
        'wallet.entry' => 'rpos_activity_action_wallet_entry',
        'wallet.fee_changed' => 'rpos_activity_action_wallet_fee_changed',
        'wallet.voided' => 'rpos_activity_action_wallet_voided',
        'wallet.moved' => 'rpos_activity_action_wallet_moved',
        'wallet.expense' => 'rpos_activity_action_wallet_expense',
        // the special discounts' categories said to be right as they are (#158, Items > Special discounts)
        'item.cover_reviewed' => 'rpos_activity_action_item_cover_reviewed',
        // the PCs paired with the shop and their sync (radiance-pos-apps#6, modules/devices, modules/sync, core/Sync): a
        // synced sale the server's engine worked out differently is the sale's own line
        'device.code_made' => 'rpos_activity_action_device_code_made',
        'device.paired' => 'rpos_activity_action_device_paired',
        'device.signed_in' => 'rpos_activity_action_device_signed_in',
        'device.revoked' => 'rpos_activity_action_device_revoked',
        'device.platform_unlock' => 'rpos_activity_action_device_platform_unlock',
        'sync.chain_broken' => 'rpos_activity_action_sync_chain_broken',
        'sync.refused' => 'rpos_activity_action_sync_refused',
        'sync.conflict' => 'rpos_activity_action_sync_conflict',
        'sync.clock_ahead' => 'rpos_activity_action_sync_clock_ahead',
        'sale.register_mismatch' => 'rpos_activity_action_sale_register_mismatch',
        'activity.printed' => 'rpos_activity_action_activity_printed',
        'activity.exported' => 'rpos_activity_action_activity_exported',
        'report.exported' => 'rpos_activity_action_report_exported',
    ];

    /** An action's name (its language key); one this list does not know is shown as it is stored */
    public static function label_key(string $action): string
    {
        return self::ACTIONS[$action] ?? $action;
    }

    public static function group_of(string $action): string
    {
        $group = explode('.', $action)[0];

        return isset(self::GROUPS[$group]) ? $group : 'other';
    }

    /**
     * A request's filters: the dates (YYYY-MM-DD, today by default), one person ($people: who may be chosen), one kind
     * of action, the search box
     * @param list<int> $people
     * @return array{start_date: string, end_date: string, person: ?int, group: ?string, search: string}
     */
    public static function filters(array $get, string $today, array $people): array
    {
        $date = static function (mixed $value) use ($today): string {
            if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $value;
            }

            return $today;
        };
        $start = $date($get['start_date'] ?? null);
        $end = $date($get['end_date'] ?? null);
        if ($end < $start) {
            [$start, $end] = [$end, $start];
        }
        $person = is_string($get['person'] ?? null) && ctype_digit($get['person']) ? (int) $get['person'] : null;
        $group = is_string($get['group'] ?? null) && isset(self::GROUPS[$get['group']]) ? $get['group'] : null;

        return [
            'start_date' => $start,
            'end_date' => $end,
            'person' => $person !== null && ($person === 0 || in_array($person, $people, true)) ? $person : null,
            'group' => $group,
            'search' => is_string($get['search'] ?? null) ? mb_substr($get['search'], 0, Table_query::SEARCH_MAX) : '',
        ];
    }

    /** [where, params] of the filters (the dates are the shop's days, the whole end day included) */
    private static function where(array $filters): array
    {
        $where = ['a.at >= :from', 'a.at < :to'];
        $params = ['from' => $filters['start_date'] . ' 00:00:00', 'to' => (new DateTimeImmutable($filters['end_date']))->modify('+1 day')->format('Y-m-d') . ' 00:00:00'];
        if ($filters['person'] !== null) {
            $where[] = 'a.person_id = :person';
            $params['person'] = $filters['person'];
        }
        if ($filters['group'] !== null) {
            $where[] = 'a.action LIKE :group';
            $params['group'] = $filters['group'] . '.%';
        }

        return [$where, $params];
    }

    private const SELECT = 'a.activity_id, a.at, a.person_id, a.action, a.what_table, a.what_id, a.summary, a.before_json, a.after_json, a.ip, a.device, a.machine_id, p.first_name, p.last_name, e.username, m.name AS machine_name';
    private const FROM = '{rpos_activity} a LEFT JOIN {people} p ON p.person_id = a.person_id LEFT JOIN {employees} e ON e.person_id = a.person_id LEFT JOIN {rpos_machines} m ON m.machine_id = a.machine_id';
    /** the search box looks in the details, the record, the name, the username and the address */
    private const SEARCH = ['a.summary', 'a.what_id', 'p.first_name', 'p.last_name', 'e.username', 'a.ip'];

    /** modules/table's spec of the list: newest first */
    public static function spec(array $filters): array
    {
        [$where, $params] = self::where($filters);

        return [
            'select' => self::SELECT,
            'from' => self::FROM,
            'where' => $where,
            'params' => $params,
            'sortable' => ['at' => 'a.activity_id', 'person' => 'p.last_name COLLATE NOCASE', 'action' => 'a.action'],
            'search' => self::SEARCH,
            'default_sort' => ['at', 'desc'],
            'tiebreak' => 'a.activity_id',
        ];
    }

    /** The filter's rows for print and CSV, newest first, at most $limit: [sql, params] */
    public static function rows_sql(array $filters, int $limit): array
    {
        [$where, $params] = self::where($filters);
        if ($filters['search'] !== '') {
            $like = [];
            foreach (self::SEARCH as $i => $column) {
                $like[] = "$column LIKE :search_$i ESCAPE '!'";
                $params["search_$i"] = Table_query::like($filters['search']);
            }
            $where[] = '(' . implode(' OR ', $like) . ')';
        }

        return ['SELECT ' . self::SELECT . ' FROM ' . self::FROM . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY a.activity_id DESC LIMIT ' . max(1, $limit), $params];
    }

    /**
     * A row's details as the viewer reads them: a webhook's row (#382) keeps the hook's name and the action code (or the status of
     * a replay) with it and says them here in the VIEWER's language, whatever language it was written in; a row without them (written
     * before, or any other) shows the text it was stored with
     */
    public static function summary(array $r): string
    {
        $stored = (string) ($r['summary'] ?? '');
        if (!str_starts_with((string) ($r['action'] ?? ''), 'hook.')) {
            return $stored;
        }
        $after = json_decode((string) ($r['after_json'] ?? ''), true);
        if (!is_array($after) || !is_string($after['name'] ?? null) || $after['name'] === '') {
            return $stored;
        }
        \Radiance\Lang::load('rpos_hooks');
        if (in_array($after['action'] ?? null, \Radiance\Hooks\Actions::ALL, true)) {
            return $after['name'] . ' · ' . \Radiance\Lang::line('rpos_hooks_action_' . $after['action']);
        }
        if (in_array($after['status'] ?? null, \Radiance\Hooks\Hooks::STATUSES, true)) {
            return $after['name'] . ' · ' . \Radiance\Lang::line('rpos_hooks_status_' . $after['status']);
        }

        return $after['name'];
    }

    /** The record a row is about, linked where there is a page for it (a sale's receipt, a receiving's) */
    public static function record_html(array $r): string
    {
        $table = (string) $r['what_table'];
        $id = (string) $r['what_id'];
        if ($id === '') {
            return rpos_e($table);
        }
        if ($table === 'sales' && ctype_digit($id)) {
            return '<a href="' . rpos_e(rpos_url('sales/receipt/' . $id)) . '" target="_blank" rel="noopener">POS ' . rpos_e($id) . '</a>';
        }
        // a webhook (#382): by its name (kept with the row), never by the record's raw id
        if ($table === 'rpos_hooks' || $table === 'rpos_hook_deliveries') {
            \Radiance\Lang::load('rpos_hooks');
            $after = json_decode((string) ($r['after_json'] ?? ''), true);
            $name = is_array($after) && is_string($after['name'] ?? null) && $after['name'] !== '' ? $after['name'] : '';

            return rpos_e($table === 'rpos_hooks'
                ? \Radiance\Lang::line('rpos_hooks_record', $name !== '' ? $name : '…' . substr($id, -6))
                : \Radiance\Lang::line('rpos_hooks_record_message', $id, $name));
        }
        if ($table === 'receivings' && ctype_digit($id)) {
            return '<a href="' . rpos_e(rpos_url('receivings/receipt/' . $id)) . '" target="_blank" rel="noopener">RECV ' . rpos_e($id) . '</a>';
        }

        return rpos_e($table . ' ' . $id);
    }

    /** The browser in a few words ("Chrome on Android"), from its user agent; the tools say "cli" */
    public static function device(string $agent): string
    {
        if ($agent === '' || $agent === 'cli') {
            return $agent;
        }
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => '',
        };
        $os = match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => '',
        };

        return $browser !== '' || $os !== '' ? trim($browser . ($browser !== '' && $os !== '' ? ' · ' : '') . $os) : mb_substr($agent, 0, 40);
    }

    /**
     * A cell a spreadsheet would read as a formula (typed text, such as a username someone tried to sign in with, that
     * starts with = + - @), kept as text with a ' in front; a number stays a number
     */
    public static function cell(string $value): string
    {
        return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false && !is_numeric($value) ? "'" . $value : $value;
    }

    /**
     * The rows as a CSV file (RFC 4180, UTF-8): every column the log keeps, the action's name beside its code
     * @param callable(string): string $label an action's name
     */
    public static function csv(array $rows, callable $label): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['activity_id', 'at', 'person_id', 'username', 'name', 'action', 'action_name', 'table', 'record', 'summary', 'before', 'after', 'ip', 'device', 'machine'], ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($out, array_map([self::class, 'cell'], [
                (string) $r['activity_id'], (string) $r['at'], (string) $r['person_id'], (string) ($r['username'] ?? ''), trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')),
                (string) $r['action'], $label((string) $r['action']), (string) $r['what_table'], (string) $r['what_id'], self::summary($r),
                (string) ($r['before_json'] ?? ''), (string) ($r['after_json'] ?? ''), (string) $r['ip'], (string) $r['device'], (string) ($r['machine_name'] ?? ''),
            ]), ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
