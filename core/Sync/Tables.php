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
 *   WRITE_MODULES     the grants a person needs for a device's change of each table (Push checks them per entry)
 *   LATER             tables listed here before the migration that makes them: skipped cleanly until it lands (no
 *                     trigger is written, a device's entry for one is refused as a table this shop doesn't have)
 *
 * A table a later migration CREATEs is synced by default (not in SKIP): that migration (or one after it) carries its three
 * rpos_sync__<table>__i / __u / __d triggers, printed by `php tools/sync-triggers.php --tables=<table> --create`;
 * tests/SyncTriggersTest then checks every synced table of the migrated schema has exactly its triggers.
 *
 * A later migration that DROPs or RENAMEs a column of a synced table must DROP that table's three triggers first
 * (rpos_sync__<table>__i, __u, __d: they name every column, and SQLite refuses to drop a column a trigger names) and
 * CREATE them again after: `php tools/sync-triggers.php --tables=<table>[,<table>]` prints exactly that DROP and CREATE,
 * from the schema as the migrations before it leave it, to paste into the migration. A column a later migration ADDs to
 * a synced table is synced once a migration (that one or one after it) writes the table's triggers again the same way.
 *
 * Migration 0042 (#249, #248: the drawer's cash in and out, a shift's last sale) is the first such: 0043 carries
 * rpos_cash_moves' three triggers (a new insert-only table) and rpos_cash_shifts' three written again with its new
 * column. last_sale_id SYNCS (decided 2026-11-08): it is part of a shift's close, and a shift belongs to the device that
 * opened it (DESIGN §8), so it travels with that shift's row, as the shift's other closing columns do.
 * Migration 0045 (Kits v2, #256) carries the triggers of its three tables: rpos_kits (a catalogue table, as item_kits:
 * the Item kits grant, refused in linked mode), rpos_sale_kits and rpos_sale_kit_lines (a sale's own rows, insert-only).
 * Migration 0074 (#392, tables and kitchen T1) writes dinner_tables' three triggers again with its four new columns
 * (area_id, seats, shape, sort) and gives the new rpos_table_areas its three: both are shop settings (the Settings grant,
 * `config`, and the admin's `tables` feature, core/Features::TABLES).
 * Migration 0076 (#392, T9) gives rpos_kitchen_stations and rpos_kitchen_routes their triggers (shop settings, `config`, the
 * `kitchen` feature); its sends, tickets, lines and voids are the kitchen's live state, not synced (SKIP, COPY_EMPTY).
 */
final class Tables
{
    /** Device d's ids: d * BLOCK + 1 .. (d + 1) * BLOCK - 1; the server's own stay below BLOCK */
    public const BLOCK = 10000000000;

    /** The schema version a device must have at least (the sync's own migration, 0041); a newer device is fine */
    public const SCHEMA = 41;

    /** The migration whose generated part holds the triggers of every table it found (0041_device_sync.sql) */
    public const TRIGGERS_MIGRATION = 41;

    /**
     * Each synced table whose triggers a migration after 0041 wrote (a new table, or a table's triggers written again
     * with a new column): that migration, where its entries' shape begins. A device whose file is older gets 410
     * too_old for an entry of one (Pull::gap; PM, 2026-11-10: it sends what it has not sent, then takes a new copy).
     * tests/SyncReviewTest checks it against migrations/.
     * @var array<string, int>
     */
    public const SHAPE_SINCE = ['dinner_tables' => 74, 'rpos_cash_moves' => 43, 'rpos_cash_shifts' => 43, 'rpos_kitchen_routes' => 76, 'rpos_kitchen_stations' => 76, 'rpos_kits' => 45, 'rpos_sale_kit_lines' => 45, 'rpos_sale_kits' => 45, 'rpos_table_areas' => 74];

    /** @var array<string, string> table => why it is not synced */
    public const SKIP = [
        'migrations' => 'the MySQL import\'s own marker',
        'radiance_nonces' => 'the Store bridge\'s replay guard',
        'rpos_bir_days' => 'the BIR history per closed day: each side recomputes it from its sales',
        'rpos_bir_dirty' => 'the BIR days to recompute: derived',
        'rpos_bir_meta' => 'the BIR days\' own marks: derived',
        'rpos_cert_attempts' => 'certification stays in the browser',
        'rpos_google_challenges' => 'a device\'s Google sign-in in progress: the server\'s alone (sync/google, migrations/0048)',
        'rpos_iam_banned' => 'the people Radiance ID banned, as person ids only (never a name or a reason): the server\'s alone; a device learns only through sync/pull\'s `banned` list (migrations/0071)',
        'rpos_iam_cache' => 'a retired shop\'s accounts for the times Radiance ID can\'t be reached (the secrets encrypted under a key outside the shop folder): the server\'s alone (migrations/0070)',
        'rpos_iam_cache_tries' => 'the wrong tries the retired shop\'s cache answered, for its limiter (usernames and addresses, times): the server\'s alone (migrations/0070)',
        'rpos_iam_cache_undo' => 'accounts made in Radiance ID whose answer was lost, to be closed again (amendment H): the server\'s alone (migrations/0070)',
        'rpos_iam_cache_state' => 'the retired shop\'s cache cursor, key id and counts: the server\'s alone (migrations/0070)',
        'rpos_iam_compare' => 'the password sign-ins waiting to be compared by Radiance ID (passwords sealed): the server\'s alone, sent after the answer or by tools/iam-send.php (migrations/0057)',
        'rpos_iam_decide' => 'the shop\'s memory of Radiance ID deciding its sign-ins (the owner\'s step, failures in a row, fallback counts): the server\'s alone (migrations/0060)',
        'rpos_iam_epoch' => 'the shop file\'s own id for Radiance ID (migrations/0056): the server\'s alone, so a file rebuilt from a device\'s copy never carries it',
        'rpos_iam_mismatch' => 'the sign-ins where Radiance ID said yes and the shop said no, per username, for the throttle: the server\'s alone (migrations/0060)',
        'rpos_iam_outbox' => 'the people\'s account changes waiting for Radiance ID (sealed hashes): the server\'s alone, sent by tools/iam-send.php (migrations/0050)',
        'rpos_item_scan_photos' => 'the items\' scan photos and their vectors (migrations/0051): the server\'s for now, a device takes the vectors from items/scan_gallery (#337)',
        'rpos_passkey_challenges' => 'a device\'s passkey sign-in in progress: the server\'s alone (sync/passkey)',
        'rpos_passkeys' => 'the people\'s passkeys: server-only credentials, used online (sync/passkey)',
        'rpos_person_auth' => 'the people\'s passkey handles, password dates and a new password asked (migrations/0049): the server\'s (the sign-in answers carry password_at)',
        'rpos_person_google' => 'the people\'s Google links (sub, email): the server\'s alone, never on a device (migrations/0048)',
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
        'rpos_device_copy_makes' => 'the sync\'s own',
        'rpos_device_links' => 'the sync\'s own',
        'rpos_device_people' => 'the sync\'s own: the people\'s tokens on each device',
        'rpos_device_sigs' => 'the sync\'s own',
        'rpos_devices' => 'the sync\'s own',
        'rpos_events' => 'the browsers\' live push, the server\'s',
        'rpos_kitchen_lines' => 'the kitchen\'s live state (migrations/0076, #392): the server\'s; an app\'s Send goes up as an operation, never as rows',
        'rpos_kitchen_sends' => 'the kitchen\'s live state (migrations/0076, #392): the server\'s',
        'rpos_kitchen_tickets' => 'the kitchen\'s live state (migrations/0076, #392): the server\'s',
        'rpos_kitchen_voids' => 'the kitchen\'s voided lines (migrations/0076, #392): the server\'s, never deleted',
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
        'rpos_sale_returns' => 'a return\'s original receipt and reason (migrations/0054, #350): the server\'s for now; the apps don\'t send them yet and a device\'s return is noted on its push (docs/RETURNS.md)',
        'rpos_sync_conflicts' => 'the sync\'s own',
        'rpos_sync_ctx' => 'the sync\'s own',
        'rpos_sync_ids' => 'the sync\'s own',
        'rpos_sync_log' => 'the sync\'s own',
        'rpos_sync_marks' => 'the sync\'s own',
        'rpos_sync_sale_checks' => 'the sync\'s own',
        'rpos_sync_self' => 'the sync\'s own',
        'rpos_tutorial_progress' => 'the tutorials are the browser\'s',
        'rpos_tutorial_watched' => 'the tutorials are the browser\'s',
        'rpos_web_passes' => 'the app\'s one-time passes to the web: the server\'s alone',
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
    public const SALES_FAMILY = ['rpos_discount_buyers', 'rpos_sale_coverage', 'rpos_sale_kit_lines', 'rpos_sale_kits', 'sales', 'sales_items', 'sales_items_taxes', 'sales_payments', 'sales_taxes'];

    /** @var list<string> */
    public const INSERT_ONLY = [
        'customers_points', 'inventory', 'receivings', 'receivings_items', 'rpos_activity', 'rpos_cash_moves', 'rpos_discount_buyers', 'rpos_machine_discounts',
        'rpos_machine_sales', 'rpos_sale_coverage', 'rpos_sale_kit_lines', 'rpos_sale_kits', 'rpos_voids', 'rpos_wallet_entries', 'rpos_z_readings', 'sales', 'sales_items',
        'sales_items_taxes', 'sales_payments', 'sales_reward_points', 'sales_taxes',
    ];

    /** @var list<string> */
    public const COPY_EMPTY = [
        'radiance_nonces', 'rpos_cert_attempts', 'rpos_chat_files', 'rpos_chat_mentions', 'rpos_chat_messages', 'rpos_chat_people',
        'rpos_chat_reads', 'rpos_chat_threads', 'rpos_clock_devices', 'rpos_clock_seen', 'rpos_clock_spots', 'rpos_device_copies',
        'rpos_device_copy_makes', 'rpos_device_links', 'rpos_device_people', 'rpos_device_sigs', 'rpos_devices', 'rpos_events', 'rpos_google_challenges', 'rpos_iam_banned', 'rpos_iam_cache', 'rpos_iam_cache_state', 'rpos_iam_cache_tries', 'rpos_iam_cache_undo', 'rpos_iam_compare', 'rpos_iam_decide', 'rpos_iam_epoch', 'rpos_iam_mismatch', 'rpos_iam_outbox', 'rpos_item_scan_photos', 'rpos_kitchen_lines', 'rpos_kitchen_sends', 'rpos_kitchen_tickets', 'rpos_kitchen_voids', 'rpos_notice_seen',
        'rpos_person_google',
        'rpos_phone_links', 'rpos_phone_sigs', 'rpos_phones', 'rpos_presence', 'rpos_punch_fixes', 'rpos_punch_refusals', 'rpos_punches',
        'rpos_push_queue', 'rpos_sync_conflicts', 'rpos_sync_ctx', 'rpos_sync_ids', 'rpos_sync_log', 'rpos_sync_marks', 'rpos_sync_sale_checks',
        'rpos_tutorial_progress', 'rpos_tutorial_watched', 'sessions',
    ];

    /**
     * @var array<string, string> table => the migration that will make it: listed in the lists above before it exists,
     * skipped cleanly until it does (tests check every other listed table is one of the shop file's)
     */
    public const LATER = [
        // rpos_cash_moves was the first: listed here before 0042 made it; its triggers came with 0043
    ];

    /** A table any grant may write: the activity log and the notices a change writes beside it */
    public const ANY_GRANT = '*';

    /**
     * The modules a person must hold one of for a device's change of a table (Push::check: the person who made the
     * entry, by their token); ANY_GRANT: any grant at all. A table not here: only a person with the employees grant (the
     * owner or an admin). people: a new customer at the register or a supplier at a receiving (an employee's own person
     * row is online only).
     * @var array<string, list<string>>
     */
    public const WRITE_MODULES = [
        // a sale and what it writes beside it
        'sales' => ['sales'], 'sales_items' => ['sales'], 'sales_items_taxes' => ['sales'], 'sales_payments' => ['sales'], 'sales_taxes' => ['sales'],
        'sales_reward_points' => ['sales'], 'customers_points' => ['sales'], 'rpos_discount_buyers' => ['sales'], 'rpos_discount_buyer_ids' => ['sales', 'customers'],
        'rpos_sale_coverage' => ['sales'], 'rpos_machine_sales' => ['sales'], 'rpos_machine_discounts' => ['sales'], 'rpos_voids' => ['sales'],
        // a kit rung (Kits v2, #256, migrations/0045): what the sale rang as a kit, its lines
        'rpos_sale_kits' => ['sales'], 'rpos_sale_kit_lines' => ['sales'],
        'app_config' => ['sales'],
        // stock
        'inventory' => ['sales', 'receivings', 'items'], 'item_quantities' => ['sales', 'receivings', 'items'],
        // items
        'items' => ['items', 'receivings'], 'items_taxes' => ['items', 'receivings'], 'rpos_item_coverage' => ['items', 'receivings'],
        'attribute_definitions' => ['items', 'receivings'], 'attribute_values' => ['items', 'receivings'], 'attribute_links' => ['items', 'receivings', 'sales'],
        'rpos_vat_exempt_items' => ['items', 'receivings'],
        'rpos_category_coverage' => ['items'],
        'item_kits' => ['item_kits'], 'item_kit_items' => ['item_kits'], 'rpos_kits' => ['item_kits'],
        // people
        'customers' => ['customers', 'sales'], 'people' => ['customers', 'sales', 'suppliers', 'receivings'],
        'giftcards' => ['giftcards', 'sales'],
        'suppliers' => ['suppliers', 'receivings'], 'rpos_bir_suppliers' => ['suppliers', 'receivings'],
        // receiving
        'receivings' => ['receivings'], 'receivings_items' => ['receivings'], 'rpos_receiving_drafts' => ['receivings'],
        'rpos_receiving_draft_pages' => ['receivings'], 'rpos_receiving_draft_lines' => ['receivings'], 'rpos_receiving_dr_links' => ['receivings'],
        'rpos_supplier_item_aliases' => ['receivings'], 'rpos_supplier_papers' => ['receivings', 'suppliers'], 'rpos_supplier_paper_lines' => ['receivings', 'suppliers'], 'rpos_orders' => ['receivings'], 'rpos_order_items' => ['receivings'], 'rpos_order_received' => ['receivings'],
        // money out and the drawer
        'expenses' => ['expenses', 'cashups'], 'expense_categories' => ['expenses_categories', 'expenses'],
        'rpos_expense_schedules' => ['expenses'], 'rpos_expense_schedule_done' => ['expenses'],
        'cash_up' => ['cashups', 'sales'], 'rpos_cash_shifts' => ['cashups', 'sales'], 'rpos_cash_counts' => ['cashups', 'sales'], 'rpos_cash_rules' => ['cashups', 'sales'],
        'rpos_cash_moves' => ['cashups', 'sales'],
        'rpos_wallets' => ['cashups', 'sales'], 'rpos_wallet_entries' => ['cashups', 'sales'], 'rpos_wallet_counts' => ['cashups', 'sales'],
        // the floor (migration 0074, #392): Settings > Table's areas and tables
        'dinner_tables' => ['config'], 'rpos_table_areas' => ['config'],
        // the kitchen's stations and category routes (migration 0076, #392): Settings > Kitchen
        'rpos_kitchen_stations' => ['config'], 'rpos_kitchen_routes' => ['config'],
        // the BIR readings, the taxes
        'rpos_z_readings' => ['reports'],
        'tax_codes' => ['taxes'], 'tax_categories' => ['taxes'], 'tax_jurisdictions' => ['taxes'], 'tax_rates' => ['taxes'],
        // what any change writes beside it
        'rpos_activity' => [self::ANY_GRANT], 'notices' => [self::ANY_GRANT], 'notice_persons' => [self::ANY_GRANT],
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
