<?php
namespace Radiance\Sync;

/**
 * Which tables the sync between the shop's server and its paired devices carries, and how (radiance-pos-apps#6, P2.4;
 * radiance-pos-apps docs/SYNC.md sections 6, 8, 9; DESIGN.md sections 7 and 8). Every table of the shop file is synced
 * unless it is in SKIP (with the reason) or starts with a SKIP_PREFIXES prefix: a table a later migration adds is synced
 * by default, and the migration's triggers must then be generated again (tools/sync-triggers.php; tests/SyncTriggersTest
 * fails until they are).
 *
 *   SKIP              never in the log (server-only, derived, or not carried yet)
 *   DELTA             the balance column whose change goes as NEW - OLD, so two sides' changes add up (DESIGN §8)
 *   EXCLUDED_COLUMNS  columns that never leave the server (password hashes, a browser BIR machine's token)
 *   SECRET_CONFIG_KEYS app_config rows that hold credentials: never logged (the same list as the Store bridge's)
 *   ONLINE_ONLY       tables a device may not write: people's grants, the branches, BIR settings, the settings (§8)
 *   INSERT_ONLY       history: a device updates or deletes only its own rows (SALES_FAMILY: also a sale still suspended)
 *   COPY_EMPTY        emptied in a device's copy (core/Sync/Copy): server-only rows a device has no use for
 */
final class Tables
{
    /** Device d's ids: d * BLOCK + 1 .. (d + 1) * BLOCK - 1; the server's own stay below BLOCK */
    public const BLOCK = 10000000000;

    /** The schema version a device must have (this migration's number) */
    public const SCHEMA = 41;

    /** @var array<string, string> table => why it is not synced */
    public const SKIP = [
        'migrations' => 'the MySQL import\'s own marker',
        'radiance_nonces' => 'the Store bridge\'s replay guard',
        'rpos_bir_days' => 'the BIR history per closed day: each side recomputes it from its sales',
        'rpos_bir_dirty' => 'the BIR days to recompute: derived',
        'rpos_bir_meta' => 'the BIR days\' own marks: derived',
        'rpos_cert_attempts' => 'certification stays in the browser',
        'rpos_certificates' => 'certification stays in the browser',
        'rpos_chat_files' => 'chat stays online for now (SYNC.md section 11)',
        'rpos_chat_mentions' => 'chat stays online for now',
        'rpos_chat_messages' => 'chat stays online for now',
        'rpos_chat_people' => 'chat stays online for now',
        'rpos_chat_reads' => 'chat stays online for now',
        'rpos_chat_threads' => 'chat stays online for now',
        'rpos_clock_devices' => 'the time clock is Kasama\'s and the server\'s (DESIGN §10)',
        'rpos_clock_seen' => 'the time clock is Kasama\'s and the server\'s',
        'rpos_clock_spots' => 'the time clock is Kasama\'s and the server\'s',
        'rpos_device_copies' => 'the sync\'s own',
        'rpos_device_links' => 'the sync\'s own',
        'rpos_device_sigs' => 'the sync\'s own',
        'rpos_devices' => 'the sync\'s own',
        'rpos_events' => 'the browsers\' live push, the server\'s',
        'rpos_migrations' => 'each file\'s own record of its migrations',
        'rpos_notice_seen' => 'a browser\'s own mark of the notices seen',
        'rpos_phone_links' => 'Kasama\'s pairing',
        'rpos_phone_sigs' => 'Kasama\'s pairing',
        'rpos_phones' => 'Kasama\'s pairing',
        'rpos_presence' => 'who is online in the chat',
        'rpos_punch_fixes' => 'the time clock is Kasama\'s and the server\'s',
        'rpos_punch_refusals' => 'the time clock is Kasama\'s and the server\'s',
        'rpos_punches' => 'the time clock is Kasama\'s and the server\'s',
        'rpos_push_queue' => 'the phone alerts the server sends',
        'rpos_sync_conflicts' => 'the sync\'s own',
        'rpos_sync_ctx' => 'the sync\'s own',
        'rpos_sync_ids' => 'the sync\'s own',
        'rpos_sync_log' => 'the sync\'s own',
        'rpos_sync_sale_checks' => 'the sync\'s own',
        'rpos_sync_self' => 'the sync\'s own',
        'rpos_tutorial_progress' => 'the tutorials are the browser\'s',
        'rpos_tutorial_watched' => 'the tutorials are the browser\'s',
        'sessions' => 'the browsers\' sign-ins',
    ];

    /** @var list<string> the reports' roll-ups: each side's own triggers and nightly job recompute them */
    public const SKIP_PREFIXES = ['rollup_'];

    /** @var array<string, string> table => its one balance column */
    public const DELTA = [
        'customers' => 'points',
        'giftcards' => 'value',
        'item_quantities' => 'quantity',
    ];

    /** @var array<string, list<string>> */
    public const EXCLUDED_COLUMNS = [
        'employees' => ['password', 'hash_version'],
        // a browser PC's BIR machine cookie (#86): a device gets its own machine's token when one is assigned to it
        'rpos_machines' => ['device_token'],
    ];

    /** @var list<string> the same as modules/radiance_sync Sync_export::SECRET_CONFIG_KEYS (tests/SyncTablesTest) */
    public const SECRET_CONFIG_KEYS = [
        'smtp_pass', 'smtp_user', 'mailchimp_api_key', 'mailchimp_list_id', 'msg_pwd', 'msg_uid',
        'gcaptcha_secret_key', 'order_client_api_key', 'order_server_api_key', 'encryption_key',
    ];

    /** @var list<string> */
    public const ONLINE_ONLY = ['app_config', 'employees', 'grants', 'modules', 'permissions', 'rpos_machines', 'stock_locations'];

    /**
     * @var list<string> the app_config rows a device does write: the engine's document counters (core/Pos/Numbering's
     * {ISEQ}, {QSEQ}, {WSEQ}), applied as the larger number wins (a counter never goes back); every other key stays
     * online only
     */
    public const COUNTER_KEYS = ['last_used_invoice_number', 'last_used_quote_number', 'last_used_work_order_number'];

    /** @var list<string> a sale's own rows, keyed first by its sale_id */
    public const SALES_FAMILY = ['rpos_discount_buyers', 'rpos_sale_coverage', 'sales', 'sales_items', 'sales_items_taxes', 'sales_payments', 'sales_taxes'];

    /** @var list<string> */
    public const INSERT_ONLY = [
        'customers_points', 'inventory', 'receivings', 'receivings_items', 'rpos_activity', 'rpos_discount_buyers', 'rpos_machine_discounts',
        'rpos_machine_sales', 'rpos_sale_coverage', 'rpos_voids', 'rpos_wallet_entries', 'rpos_z_readings', 'sales', 'sales_items',
        'sales_items_taxes', 'sales_payments', 'sales_reward_points', 'sales_taxes',
    ];

    /** @var list<string> */
    public const COPY_EMPTY = [
        'radiance_nonces', 'rpos_cert_attempts', 'rpos_chat_files', 'rpos_chat_mentions', 'rpos_chat_messages', 'rpos_chat_people',
        'rpos_chat_reads', 'rpos_chat_threads', 'rpos_clock_devices', 'rpos_clock_seen', 'rpos_clock_spots', 'rpos_device_copies',
        'rpos_device_links', 'rpos_device_sigs', 'rpos_devices', 'rpos_events', 'rpos_notice_seen', 'rpos_phone_links', 'rpos_phone_sigs',
        'rpos_phones', 'rpos_presence', 'rpos_punch_fixes', 'rpos_punch_refusals', 'rpos_punches', 'rpos_push_queue', 'rpos_sync_conflicts',
        'rpos_sync_ctx', 'rpos_sync_ids', 'rpos_sync_log', 'rpos_sync_sale_checks', 'rpos_tutorial_progress', 'rpos_tutorial_watched', 'sessions',
    ];

    /** Whether a table (its plain name) goes into the log */
    public static function synced(string $table): bool
    {
        if (isset(self::SKIP[$table])) {
            return false;
        }
        foreach (self::SKIP_PREFIXES as $prefix) {
            if (str_starts_with($table, $prefix)) {
                return false;
            }
        }

        return preg_match('/^[a-z0-9_]+$/D', $table) === 1 && !str_starts_with($table, 'sqlite_');
    }

    /** Whether a column of a synced table goes into the log */
    public static function column_synced(string $table, string $column): bool
    {
        return !in_array($column, self::EXCLUDED_COLUMNS[$table] ?? [], true);
    }

    /** Device d's first and last id */
    public static function block(int $device_id): array
    {
        return [$device_id * self::BLOCK + 1, ($device_id + 1) * self::BLOCK - 1];
    }

    public static function in_block(int $device_id, mixed $id): bool
    {
        if (!is_int($id)) {
            return false;
        }
        [$first, $last] = self::block($device_id);

        return $id >= $first && $id <= $last;
    }
}
