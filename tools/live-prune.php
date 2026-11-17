#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/live-prune.php: a shop's nightly clean-up of its live updates, chat and Update notices (deploy/snapshot-all.sh
 * runs it for every shop right after its snapshot, so the night's backup still has what it removes):
 * - the live events (core/Events, #28) older than Events::KEEP_DAYS days;
 * - the chat (#50, owner 2026-10-24: "add retention on the messaging ... 6 months"): messages older than the shop's
 *   retention (Settings > General, rpos_chat_retention_months: 1 to 24, 6 when not set), with their mentions and
 *   their pictures and files (Chat_store::expire);
 * - the Update notices (#107, owner 2026-10-25: "can we add retention policy in the announcement as well. target Update
 *   category only. system and memos are permament - so as the warning."): UPDATE notices made before the shop's
 *   retention (Settings > General, rpos_notice_update_months: 1 to 24, 6 when not set), with their recipients
 *   (Notice_store::expire_updates). SYSTEM, MEMO, WARNING and EMPLOYEE notices are never touched.
 * - the incoming webhooks' deliveries (#382, core/Hooks/Hooks::prune): those received more than 30 days ago, and the replay
 *   nonces and per-minute counts nothing needs any more.
 * Nothing else of the shop is touched. All in batches with a pause between (a cashier's sale never waits long); event
 * and notice ids are never reused.
 *   php tools/live-prune.php <pos.sqlite>
 * Exit 0 done (or nothing to do on a file without the tables yet), 1 an error.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/core/autoload.php';
require_once $root . '/modules/db/Db.php';
require_once $root . '/modules/chat/lib/Chat_files.php';
require_once $root . '/modules/chat/lib/Chat_store.php';
require_once $root . '/modules/notices/lib/Notice_store.php';

/** @return list<string> what was done, one line per part */
function rpos_live_prune(Db $db, string $shop_dir, ?int $now = null): array
{
    $now ??= time();
    $has = static fn (string $table): bool => (int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => trim(Db::table($table), '`')]) === 1;
    $lines = [];
    if ($has('rpos_events')) {
        $before = date('Y-m-d H:i:s', $now - Radiance\Events::KEEP_DAYS * 86400);
        $gone = 0;
        do {
            $n = $db->exec('DELETE FROM {rpos_events} WHERE event_id IN (SELECT event_id FROM {rpos_events} WHERE created_at < :before ORDER BY event_id LIMIT 500)', ['before' => $before]);
            $gone += $n;
            if ($n > 0) {
                usleep(20000);
            }
        } while ($n > 0);
        $lines[] = "events pruned: $gone";
    }
    if ($has('rpos_chat_messages') && $has('rpos_chat_files')) {
        $months = Chat_store::retention_months((string) ($db->value("SELECT value FROM {app_config} WHERE `key` = 'rpos_chat_retention_months'") ?? ''));
        $before = date('Y-m-d H:i:s', (int) strtotime('-' . $months . ' months', $now));
        $gone = (new Chat_store($db))->expire($before, new Chat_files($shop_dir . '/chat_files'));
        $lines[] = "chat messages older than $months months: $gone deleted";
    }
    if ($has('notices') && $has('notice_persons')) {
        $months = Notice_store::update_retention_months((string) ($db->value('SELECT value FROM {app_config} WHERE `key` = :k', ['k' => Notice_store::UPDATE_RETENTION_SETTING]) ?? ''));
        $before = date('Y-m-d H:i:s', (int) strtotime('-' . $months . ' months', $now));
        $gone = (new Notice_store($db))->expire_updates($before);
        $lines[] = "update notices older than $months months: $gone deleted";
    }

    if ($has('rpos_hook_deliveries') && $has('rpos_hook_nonces') && $has('rpos_hook_rate')) {
        $gone = Radiance\Hooks\Hooks::prune($db, $now);
        $lines[] = 'webhook deliveries older than ' . Radiance\Hooks\Hooks::KEEP_DAYS . " days: $gone deleted";
    }

    return $lines ?: ['no live tables yet'];
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $file = $argv[1] ?? '';
    if ($file === '' || !is_file($file)) {
        fwrite(STDERR, "usage: php tools/live-prune.php <pos.sqlite>\n");
        exit(1);
    }
    try {
        $db = Db::connect('prune', ['driver' => 'sqlite', 'path' => $file]);
        $zone = (string) ($db->value("SELECT value FROM app_config WHERE `key` = 'timezone'") ?? '');
        date_default_timezone_set($zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Manila');
        echo implode('; ', rpos_live_prune($db, dirname(realpath($file)))), "\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'live-prune: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
