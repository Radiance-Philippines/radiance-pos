<?php
namespace Radiance;

/**
 * The shop's pull from Radiance ID, IAM P3a (radiance-pos #366; radianceph docs/IAM.md §API (P3) 4, 9, 11): POST iam/cache/pull,
 * made by POS v3's server only (tools/iam-send.php every minute for each shop whose file is retired; after an answer that shows
 * the shop behind, in the background; tools/iam-retire.php). 10 seconds, nobody waits for it; under the sender's lock.
 *
 * One run() is a cycle of pages: each page's entries are applied whole or not at all (core/RadianceIdCache::apply_page), then the
 * next page while `more`. The first page carries the counts not yet reported (`fallbacks`), taken off once Radiance ID has
 * acknowledged them, and, for the nightly check, every row as [person_id, seq, fp] (a damaged row with fp ""); `checked_at` is
 * set only on `"passed": true`, and a check that didn't pass is answered `full`, so the same cycle repairs it.
 * Radiance ID's 409 cache_ahead (it went back to an older copy of its file): every row numbered above its cache_seq is sent back
 * as a `made` through iam/accounts/change (via restore: the hash from its box, sealed to the intake key; the name and email from
 * the shop's own people row; `paused` as the row says), then the cycle goes on from cursor 0.
 * A pull with shop_step `back` is only an acknowledgement (its entries are not applied: the cache was emptied by the step back).
 * Never a hash, a sealed value or a key in what it returns or logs: counts and Radiance ID's error codes only.
 * Tests: tests/RadianceIdRetireTest.php, tests/RadianceIdCacheTest.php.
 */
final class RadianceIdPull
{
    /** Pages a cycle takes at most (100 entries each) */
    public const MAX_PAGES = 60;

    /**
     * @param string $shop_step what the shop file says: retiring (the tool, before the markers), retired, or back
     * @param array{limit?: int, apply?: bool, cursor?: int|null, check?: bool, fallbacks?: bool} $options limit: entries a page; apply false: read only
     *   the answer (the tool's probe); cursor: start from this instead of the state's; check: send the nightly check's list; fallbacks false: report no counts
     * @return array{pages: int, applied: int, stopped: ?string, passed: ?bool, step: ?string, retired: ?bool, restored: int, cache_seq: ?int, called: bool}
     */
    public static function run(object $db, string $slug, string $home, string $shop_step, int $now, array $options = []): array
    {
        $result = ['pages' => 0, 'applied' => 0, 'stopped' => null, 'passed' => null, 'step' => null, 'retired' => null, 'restored' => 0, 'cache_seq' => null, 'called' => false];
        $state = RadianceIdCache::state($db);
        if ($state === null) {
            return ['stopped' => 'no_cache_tables'] + $result;
        }
        $pdo = $db->pdo();
        $epoch = RadianceIdEpoch::read($pdo, RadianceIdDecide::prefix());
        $pair = RadianceIdCache::seal_pair($home);
        $key = RadianceIdCache::read_key($home, $slug);
        if ($epoch === null) {
            return ['stopped' => 'no_epoch'] + $result;
        }
        if ($pair === null) {
            return ['stopped' => 'no_seal_key'] + $result;
        }
        $apply = ($options['apply'] ?? true) && $shop_step !== 'back';
        if ($key === null && $apply) {
            return ['stopped' => 'no_cache_key'] + $result;
        }
        $cursor = array_key_exists('cursor', $options) && $options['cursor'] !== null ? (int) $options['cursor'] : (int) $state['cursor'];
        $sent = ($options['fallbacks'] ?? true) ? RadianceIdCache::counts($db) : null;
        $list = null;
        if (($options['check'] ?? false) && $key !== null && $shop_step === 'retired') {
            $list = RadianceIdCache::check_list($db, $slug, $key);
        }
        $restored_once = false;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $body = [
                'v' => 1, 'shop' => $slug, 'epoch' => $epoch, 'cursor' => $cursor, 'seal_key' => RadianceIdCache::seal_id($pair),
                'limit' => max(1, min(100, (int) ($options['limit'] ?? 100))), 'shop_step' => $shop_step,
            ];
            if ($sent !== null && $page === 0) {
                $body['fallbacks'] = $sent;
            }
            if ($list !== null && $page === 0) {
                $body['check'] = $list;
            }
            $body['at'] = $now;
            $body['knows'] = RadianceId::KNOWS;
            $reply = RadianceId::post('pull', json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $now);
            unset($body);
            $result['pages']++;
            $result['called'] = true;
            $data = $reply['answer'];
            RadianceIdCache::learn_step($db, $data['step'] ?? null, $now);
            if ($list !== null && $page === 0 && $reply['ok']) {
                RadianceIdCache::put($db, ['check_sent_at' => $now]); // only on an OK reply (not a signed 5xx, 429, epoch_changed...): a failed 02:00 check is tried again
            }
            if (!$reply['ok']) {
                if (($reply['error'] ?? null) === 'cache_ahead' && !$restored_once && $key !== null && is_int($data['cache_seq'] ?? null)) {
                    $restored_once = true;
                    $result['restored'] = self::send_back($db, $slug, $key, (int) $data['cache_seq'], $now);
                    $cursor = 0;
                    $list = null;
                    RadianceIdCache::put($db, ['cursor' => 0]);
                    continue;
                }
                $result['stopped'] = (string) ($reply['error'] ?? 'unknown');

                return $result;
            }
            $result['step'] = is_string($data['step'] ?? null) ? $data['step'] : null;
            $result['retired'] = is_bool($data['retired'] ?? null) ? $data['retired'] : null;
            $result['cache_seq'] = is_int($data['cache_seq'] ?? null) ? $data['cache_seq'] : null;
            if ($page === 0 && $sent !== null) {
                RadianceIdCache::reported($db, $sent);
            }
            if (is_array($data['check'] ?? null) && ($data['check']['passed'] ?? null) === true && $page === 0) {
                RadianceIdCache::put($db, ['checked_at' => $now]);
                $result['passed'] = true;
            } elseif (is_array($data['check'] ?? null) && $page === 0) {
                $result['passed'] = false;
            }
            if ($shop_step === 'back') {
                RadianceIdCache::put($db, ['back_pending' => 0]);

                return $result; // acknowledged: Radiance ID ends retired in effect
            }
            if (!$apply) {
                return $result; // a probe: the step and the numbers are known
            }
            try {
                $applied = RadianceIdCache::apply_page($db, $slug, (string) $key, $pair, $data, $now);
            } catch (\Throwable $e) {
                $result['stopped'] = 'page: ' . get_class($e); // class name only: nothing of the page is taken, the next run tries again
                error_log('radiance-pos: a Radiance ID cache page was not taken (' . get_class($e) . ')');

                return $result;
            }
            $result['applied'] += $applied['applied'];
            if (($data['more'] ?? false) !== true) {
                return $result;
            }
            $cursor = (int) $data['cursor'];
        }
        $result['stopped'] = 'pages';

        return $result;
    }

    /**
     * Radiance ID went back (409 cache_ahead): each row numbered above its cache_seq sent back as a `made` (via restore), the
     * entries it answers put back in the cache. Returns how many came back
     */
    private static function send_back(object $db, string $slug, string $key, int $cache_seq, int $now): int
    {
        $count = 0;
        foreach ($db->select('SELECT * FROM {' . RadianceIdCache::TABLE . '} WHERE seq > :s ORDER BY seq', ['s' => $cache_seq]) as $row) {
            $secrets = RadianceIdCache::open_box($key, $slug, $row, (string) $row['box']);
            if ($secrets === null) {
                continue; // a damaged row is not sent back
            }
            $person = (int) $row['person_id'];
            $info = $db->row('SELECT p.first_name, p.last_name, p.email FROM {people} p WHERE p.person_id = :p', ['p' => $person]) ?? [];
            $name = trim((string) ($info['first_name'] ?? '') . ' ' . (string) ($info['last_name'] ?? ''));
            $email = trim((string) ($info['email'] ?? ''));
            try {
                $fields = [
                    'username' => (string) $row['username'], 'name' => $name !== '' ? mb_substr($name, 0, 160) : null, 'email' => $email !== '' ? mb_substr($email, 0, 254) : null,
                    'hash_version' => $row['kind'] === 'md5_wrapped' ? 3 : 2, 'hash_sealed' => $secrets['hash'] !== null ? RadianceId::seal($secrets['hash']) : null,
                    'password_at' => $row['password_at'] !== null ? (int) $row['password_at'] : null, 'new_password_due' => $row['new_password'] === 'due',
                    'deleted' => (int) $row['deleted'] === 1, 'paused' => (int) $row['paused'] === 1, 'banned' => (int) ($row['banned'] ?? 0) === 1,
                ];
                $secrets = ['hash' => null, 'totp' => null];
                $entry = RadianceIdAccount::first($db, $person, [['made', $fields]], null, 'restore', $now);
                $fields = [];
                if ($entry !== null) {
                    $db->transaction(static function (object $db) use ($entry, $now): void {
                        RadianceIdAccount::land($db, $entry, $now);
                    });
                    $count++;
                }
            } catch (\Throwable $e) {
                error_log('radiance-pos: a cache row could not be sent back to Radiance ID (' . get_class($e) . ')');
            }
        }

        return $count;
    }
}
