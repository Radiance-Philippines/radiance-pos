<?php
use Radiance\AppConfig;
use Radiance\Auth;
use Radiance\Lang;
use Radiance\Sync\Copy;
use Radiance\Sync\Devices;
use Radiance\Sync\Prune;
use Radiance\Sync\Pull;
use Radiance\Sync\Push;
use Radiance\Sync\Tables;

require_once __DIR__ . '/lib/Sync_office.php';
require_once __DIR__ . '/lib/Sync_passkey.php';

/**
 * The Radiance POS apps' sync with this shop (radiance-pos-apps#6, P2.4 and P2.5; radiance-pos-apps docs/SYNC.md): its
 * JSON routes, <slug>/sync/<what>. No session, no CSRF token and no sign-in (modules/guard lets "sync" through): a device
 * pairs once with a one-time code an owner or admin makes in Office > Devices, and every later request is signed by the
 * device's own key and checked here first (core/Sync/Devices). The shop's mode (maintenance, closed) applies as on its
 * pages; linked mode refuses a device's changes to what Radiance Store manages (items, kits, receivings).
 *
 *   POST sync/pair       {code, public_key, key_store, name, platform, app_version, schema} → {device_id, id_base, shop,
 *                        server_time}; signed with the key in the body (X-Rpos-Device: 0)
 *   POST sync/signin     {username, password} → {person_id, name, username, signed_in_at, unlock_key, person_token,
 *                        token_expires_at, ..., new_password_due}: the online sign-in that gives a person their 30-day
 *                        offline sign-in on the device and their token for it (5 wrong in 10 minutes: 429 wait).
 *                        new_password_due is always there: true for a shop's admin still on the password the shop was
 *                        made with (core/NewPassword), with new_password_message (the shop's words), signed in all the
 *                        same (#331; owner, 2026-11-12: a modal with "Remind me later", never forced); the app asks for a
 *                        new one (twice, itself) and sends
 *   POST sync/new_password {username, password, new_password} → sync/signin's answer, once the new password is set (the
 *                        person's tokens on every device end first, as on the web); 401 login (wrong username or password,
 *                        counted as signin counts it), 409 not_due (nothing asked of them), 422 password {message: the
 *                        rule it breaks, Profile's words}, 429 wait, 402 / 503 as signin
 *   POST sync/new_password {action: "decline"} → {ok: true, new_password_due: false}: "Don't ask me again" (#358; owner,
 *                        2026-11-16). For the person signed in on this device (X-Rpos-Person: "<person_id>.<token>", as pull;
 *                        no password, no username): nothing is asked of them again, the password unchanged, the token kept,
 *                        logged as auth.new_password_declined (the device's name), Radiance ID's copy "declined". 401 person,
 *                        409 not_due (nothing asked of them, or already declined), 429 / 402 / 503 as signin. Later sign-ins
 *                        answer new_password_due false; an admin asking again, or a password set, ends it
 *   GET  sync/hello      [?schema=<the app's>] {device_id, server_time, schema, applied_seq, applied_hash, cursor}
 *   POST sync/push       {device, schema, core, people: {"<person_id>": "<token>"}, ops: [{..., person}]} → {applied_seq,
 *                        applied_hash, applied, checks}; at most 200 entries
 *   GET  sync/pull       ?after=<cursor>&limit=<n> → {ops: [...], cursor, more, device: {platform_unlock}, settings:
 *                        {editable: [the Settings tabs the person (X-Rpos-Person) may save from the device, #320:
 *                        core/SettingsTabs::editable, POST sync/office/settings; never a tab of a feature that's off]},
 *                        features: {off: [the features the admin has off for the shop, #326: core/Features ids]}};
 *                        410 too_old {reason: "pruned"}, or
 *                        {reason: "schema", table, needs, schema, seq}: an entry of a table newer than the device's file
 *                        (core/Sync/Pull: the app's schema or its latest copy's, whichever is newer)
 *   POST sync/copy       → the device's copy: its latest again while younger than 3 hours, else a new one (P2.5)
 *                        {copy_id, bytes, sha256, cursor, schema, made_at}; 429 wait, 507 copies_full. With
 *                        "Prefer: respond-async": 202 {copy_id, state: "building", since, retry_after} (Retry-After)
 *                        while it is made after the answer; asked again, 202 until the 200 manifest; 500 copy once
 *                        when it failed (core/Sync/Copy::build; the host's CDN cuts a request at about a minute)
 *   GET  sync/copy/<id>  the copy (application/gzip); Range: bytes=N- answered 206 (a download resumed)
 *   sync/office/...      Office > Devices, Phones, Timesheet and Training for the apps' own pages (lib/Sync_office, #273),
 *                        and the Settings tabs the shop saves (sync/office/settings, #320)
 *   sync/passkey/...     the online sign-in with a passkey instead of the password (lib/Sync_passkey)
 *   sync/passkeys/...    the person's own passkeys, from their Profile on the device (lib/Sync_passkey)
 * pull, copy and copy/<id> need X-Rpos-Person: "<person_id>.<token>", a person signed in online on this device (401
 * person). pair, push, pull and copy refuse a shop whose subscription is off or past its due date (402 unpaid), as the
 * sign-in does; every route a shop on maintenance or closed (503 / 403). No session is touched: a browser signed in on
 * the same shop stays signed in.
 * Every route but pair is signed as core/Sync/Devices says: METHOD, REQUEST_URI, TIME, hex(sha256(body)) and the
 * X-Rpos-Person header as sent ("" without one), five lines. A pull from below what the log's pruning took out is 410
 * too_old (the device needs a new copy).
 * A feature the admin has off for the shop (#326, core/Features): its routes answer 403 feature_off {feature} (the
 * timesheet and punches, Refer & earn, a Settings tab of it), and a push with a change of one of its tables
 * (Features::TABLES) is refused 403 feature_off {feature, seq}, nothing of the batch applied (as linked mode's 423).
 * Answers: 200 {"ok":true,...}; a refusal {"ok":false,"error":"<word>","message":"<the shop's language>"} with 400, 401
 * (not paired, not signed, revoked, person), 402, 403 (closed, feature_off), 404, 409 (chain, refused, code_used,
 * code_expired, not_due), 416, 422 (password), 423 (linked mode), 426 (the app is older than the shop: update it), 429
 * (wait), 503 (maintenance), 507 (copies_full).
 */
class Sync extends Trongate
{
    use Sync_office;
    use Sync_passkey;

    private ?Db $db = null;
    /** @var array<string, mixed> */
    private array $device = [];

    /** The tables Radiance Store manages in linked mode (Guard::LINKED_LOCKS' items, kits and receivings) */
    private const LINKED_TABLES = ['item_kit_items', 'item_kits', 'items', 'items_taxes', 'receivings', 'receivings_items', 'rpos_kits', 'rpos_order_items', 'rpos_order_received',
        'rpos_orders', 'rpos_receiving_dr_links', 'rpos_receiving_draft_lines', 'rpos_receiving_draft_pages', 'rpos_receiving_drafts'];

    public function pair(): void
    {
        $this->open();
        if ($this->method() !== 'POST') {
            $this->refuse(404, 'unknown');
        }
        $this->live();
        $raw = (string) file_get_contents('php://input');
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $this->refuse(400, 'body');
        }
        $r = Devices::pair($this->db, 'POST', $this->uri(), $raw, $body, $this->headers(), time());
        if (!$r['ok']) {
            $status = match ($r['error']) {
                'code_used', 'code_expired' => 409,
                'schema' => 426,
                'unsigned', 'clock', 'signature', 'replay' => 401,
                default => 400,
            };
            $this->refuse($status, (string) $r['error']);
        }
        $device_id = (int) $r['device_id'];
        $name = mb_substr(trim((string) (is_scalar($body['name'] ?? null) ? $body['name'] : '')), 0, 80);
        \Radiance\Activity::log($this->db, 'device.paired', 'rpos_devices', (string) $device_id,
            trim($name . ' · ' . ((string) ($body['platform'] ?? '')) . ' · ' . ((string) ($body['key_store'] ?? '')), ' ·'), null, null, (int) $r['made_by']);
        $this->answer([
            'device_id' => $device_id,
            'id_base' => $device_id * Tables::BLOCK,
            'shop' => ['name' => (string) AppConfig::get('company', '')],
            'server_time' => time(),
        ]);
    }

    public function signin(): void
    {
        $this->verified('POST');
        $now = time();
        if (!Devices::signin_allowed($this->device, $now)) {
            $this->refuse(429, 'wait');
        }
        $body = $this->json();
        $person_id = $this->password_person(is_string($body['username'] ?? null) ? $body['username'] : '', is_string($body['password'] ?? null) ? $body['password'] : '', $now);
        $this->signed_in($person_id, $now, null);
    }

    /**
     * POST sync/new_password {username, password, new_password}: the new password of a shop's admin still on the one the
     * shop was made with (signin's new_password_due; core/NewPassword), under Profile's rules; then signed in as signin
     * signs in. The right password counts as passed even when the new one is refused
     */
    public function new_password(): void
    {
        $this->verified('POST');
        $now = time();
        $body = $this->json();
        if (($body['action'] ?? null) === 'decline') {
            $this->decline_new_password($now);

            return;
        }
        if (!Devices::signin_allowed($this->device, $now)) {
            $this->refuse(429, 'wait');
        }
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $new = is_string($body['new_password'] ?? null) ? $body['new_password'] : '';
        $person_id = $this->password_person(is_string($body['username'] ?? null) ? $body['username'] : '', $password, $now);
        if (!\Radiance\NewPassword::due($this->db, $person_id)) {
            Devices::signin_passed($this->db, $this->device);
            $this->refuse(409, 'not_due');
        }
        $problem = \Radiance\NewPassword::problem($this->db, $person_id, $password, $new, null);
        if ($problem !== null) {
            Devices::signin_passed($this->db, $this->device);
            Lang::load('employees');
            Lang::load('rpos_people');
            $this->refuse(422, 'password', $problem[2], [], $problem[1]);
        }
        try {
            \Radiance\NewPassword::save($this->db, $person_id, $new, $now, (string) $this->device['name'], (string) ($this->device['platform'] ?? 'web'));
        } catch (\Radiance\NewPasswordGone) {
            Devices::signin_passed($this->db, $this->device);
            $this->refuse(409, 'not_due'); // a password was set meanwhile: nothing more is asked
        } catch (\Radiance\RadianceIdAccountRefused) {
            $this->account_later(); // P3a (#366): a Retired shop, Radiance ID didn't take it: nothing was changed
        }
        $this->signed_in($person_id, $now, null);
    }

    /**
     * POST sync/new_password {action: "decline"}: "Don't ask me again" for the person signed in on this device (X-Rpos-Person),
     * core/NewPassword::decline; 409 not_due when nothing is asked of them
     */
    private function decline_new_password(int $now): void
    {
        $person_id = $this->person();
        try {
            $declined = \Radiance\NewPassword::decline($this->db, $person_id, $now, (string) $this->device['name'], (string) ($this->device['platform'] ?? 'web'));
        } catch (\Radiance\RadianceIdAccountRefused) {
            $this->account_later();
        }
        if (!$declined) {
            $this->refuse(409, 'not_due');
        }
        $this->answer(['new_password_due' => false]);
    }

    /** P3a (#366), a Retired shop: Radiance ID didn't take an account change: 409 account_later with the shop's words, nothing was changed */
    private function account_later(): never
    {
        Lang::load('rpos_iam');
        $this->refuse(409, 'account_later', [], [], 'rpos_iam_account_later');
    }

    /**
     * The person a username and password sign in (core/Auth), or the refusal: a wrong one counted on this device (5 in 10
     * minutes: 429 wait), 401 login; the shop's subscription off or past due 402 unpaid; maintenance or closed 503
     */
    private function password_person(string $username, string $password, int $now): int
    {
        // reCAPTCHA is the browser's: a paired device that signs its requests is let past it (5 wrong in 10 minutes instead)
        [$result, $person_id] = Auth::attempt($this->db, $username, $password, static fn (string $response): bool => true, '', (string) ($this->device['platform'] ?? 'unknown'));
        if ($result !== Auth::OK || $person_id <= 0) {
            if ($result === Auth::BAD_LOGIN) {
                Devices::signin_failed($this->db, $this->device, $now);
            }
            // P3a (#366), a Retired shop: Radiance ID and its cache could not check anyone (409 signin_later, the shop's words in
            // `message`), or Radiance ID says too many tries (429 wait with its words)
            if ($result === Auth::SIGNIN_LATER) {
                $this->refuse(409, 'signin_later', [], [], Auth::SIGNIN_LATER);
            }
            if ($result === Auth::LIMITED) {
                $this->refuse(429, 'wait', [(string) Auth::wait()], [], Auth::LIMITED);
            }
            // IAM Ban (#368): the owner banned them in Radiance ID and the password was right: 409 banned, the shop's words in `message`;
            // never counted as a wrong try (a wrong password stays 401 login). The app drops the person
            if ($result === Auth::BANNED) {
                $this->refuse(409, 'banned', [], [], Auth::BANNED);
            }
            [$status, $word] = match ($result) {
                Auth::UNPAID => [402, 'unpaid'],
                Auth::STOPPED => [503, 'stopped'],
                default => [401, 'login'],
            };
            $this->refuse($status, $word);
        }

        return $person_id;
    }

    /**
     * Signed in online on this device, by password (signin) or passkey (sync/passkey/signin): the person's token on it,
     * the activity line, and the answer the device keeps (its 30-day offline sign-in: the unlock key)
     * Beside the token and the unlock key (radiance-pos-apps docs/PASSKEYS.md): when the person's password was last set
     * (password_at, unix seconds or null), how they signed in (method), and this device's switch (device.platform_unlock)
     * A shop's admin still on the password the shop was made with (core/NewPassword) is signed in as anyone, with
     * new_password_due true and new_password_message, the shop's words for the app's own ask (#331: never refused for it
     * again); new_password_due is false for everyone else, and after sync/new_password
     * @param string|null $how null for the password; the passkey's name for a passkey
     */
    private function signed_in(int $person_id, int $now, ?string $how): void
    {
        Devices::signin_passed($this->db, $this->device);
        $due = \Radiance\NewPassword::due($this->db, $person_id);
        [$token, $expires] = Devices::mint_token($this->db, (int) $this->device['device_id'], $person_id, $now);
        $person = $this->db->row('SELECT p.first_name, p.last_name, e.username FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.person_id = :p', ['p' => $person_id]) ?? [];
        $name = trim(((string) ($person['first_name'] ?? '')) . ' ' . ((string) ($person['last_name'] ?? '')));
        \Radiance\Activity::log($this->db, 'device.signed_in', 'rpos_devices', (string) $this->device['device_id'],
            trim($name . ' · ' . (string) $this->device['name'] . ($how !== null ? ' · passkey: ' . $how : ((string) Auth::how() !== '' ? ' · password · ' . Auth::how() : '')), ' ·'), null, null, $person_id);
        $this->answer([
            'person_id' => $person_id,
            'name' => $name,
            'username' => (string) ($person['username'] ?? ''),
            'signed_in_at' => $now,
            'unlock_key' => (string) $this->device['unlock_key'],
            'person_token' => $token,
            'token_expires_at' => $expires,
            'password_at' => \Radiance\Passkeys::password_at($this->db, $person_id),
            'method' => $how !== null ? 'passkey' : 'password',
            'device' => ['platform_unlock' => (int) ($this->device['platform_unlock'] ?? 0) === 1],
            'new_password_due' => $due,
        ] + ($due ? ['new_password_message' => Lang::line('rpos_sync_new_password_due')] : []));
    }

    public function hello(): void
    {
        $this->verified('GET');
        // ?schema=<n>: what the app pins now (signed with the URI), kept when newer
        $reported = $_GET['schema'] ?? null;
        if (is_string($reported) && ctype_digit($reported) && strlen($reported) <= 6 && (int) $reported >= Tables::SCHEMA) {
            Pull::raise_schema($this->db, (int) $this->device['device_id'], (int) $reported);
        }
        $row = $this->db->row('SELECT applied_seq, applied_hash, cursor FROM {rpos_devices} WHERE device_id = :id', ['id' => (int) $this->device['device_id']]);
        $this->answer([
            'device_id' => (int) $this->device['device_id'],
            'server_time' => time(),
            'schema' => $this->schema(),
            'applied_seq' => (int) $row['applied_seq'],
            'applied_hash' => (string) $row['applied_hash'],
            'cursor' => (int) $row['cursor'],
        ]);
    }

    public function push(): void
    {
        $this->verified('POST');
        $this->live();
        $body = $this->json();
        if (!is_int($body['schema'] ?? null) || $body['schema'] < Tables::SCHEMA) {
            $this->refuse(426, 'schema');
        }
        Pull::raise_schema($this->db, (int) $this->device['device_id'], $body['schema']);
        $entries = Push::entries($body);
        $people = Push::people($body);
        if ($entries === null || $people === null) {
            $this->refuse(400, 'body');
        }
        if (\Guard::linked($GLOBALS['rpos_env'] ?? [])) {
            foreach ($entries as $e) {
                if (in_array($e['tbl'], self::LINKED_TABLES, true) && $e['seq'] > (int) $this->device['applied_seq']) {
                    $this->refuse(423, 'linked', [], ['seq' => $e['seq']]);
                }
            }
        }
        // a change of a table of a feature the admin has off for the shop (#326, core/Features::TABLES: gift cards, kits,
        // expenses, supplier orders, e-wallets): refused as linked mode refuses, with the entry's seq; nothing applied
        foreach ($entries as $e) {
            $feature = \Radiance\Features::table_off($e['tbl']);
            if ($feature !== null && $e['seq'] > (int) $this->device['applied_seq']) {
                $this->feature_off($feature, ['seq' => $e['seq']]);
            }
        }
        [$status, $answer] = Push::run($this->db, $this->device, $entries, $people, time());
        if ($status !== 200) {
            $this->refuse($status, (string) $answer['error'], [], array_diff_key($answer, ['error' => true]));
        }
        $this->prune();
        $this->answer($answer);
    }

    public function pull(): void
    {
        $this->verified('GET');
        $this->live();
        $me = $this->person();
        $after = $_GET['after'] ?? '0';
        $limit = $_GET['limit'] ?? (string) Pull::LIMIT;
        if (!is_string($after) || !ctype_digit($after) || strlen($after) > 18 || !is_string($limit) || !ctype_digit($limit) || strlen($limit) > 5) {
            $this->refuse(400, 'body');
        }
        // a device away so long that the log was pruned past it: a new copy (Office > Devices says so)
        if (Pull::too_old($this->db, (int) $after)) {
            Devices::problem($this->db, (int) $this->device['device_id'], 'too_old: the log was pruned past entry ' . (int) $after . '; it needs a new copy', time());
            $this->refuse(410, 'too_old', [], ['reason' => 'pruned']);
        }
        $page = Pull::page($this->db, (int) $this->device['device_id'], (int) $after, (int) $limit, time(), Pull::device_schema($this->db, $this->device));
        // a change of a table newer than the device's file (PM, 2026-11-10): it sends what it has not sent, then takes a
        // new copy; nothing of the page is sent and its cursor stays
        if (isset($page['gap'])) {
            $gap = $page['gap'];
            Devices::problem($this->db, (int) $this->device['device_id'], 'too_old: ' . $gap['table'] . ' needs schema ' . $gap['needs'] . ', the device has ' . $gap['schema'] . '; it needs a new copy', time());
            $this->refuse(410, 'too_old', [], ['reason' => 'schema'] + $gap, 'rpos_sync_error_too_old_schema');
        }
        $this->prune();
        // this device's switch (Office > Devices): turned off, the device drops every fingerprint unlock at once; the
        // Settings tabs the person may save from here (POST sync/office/settings; core/SettingsTabs, #320): [] for none;
        // and the features the admin has off for the shop (#326, core/Features), for the app to hide as the web does
        $this->answer($page + ['device' => ['platform_unlock' => (int) ($this->device['platform_unlock'] ?? 0) === 1],
            // IAM Ban (#368, §API (Ban) 8): the shop's banned people while the list counts, [] otherwise; the apps take them off their vault
            'banned' => \Radiance\RadianceIdBans::ids($this->db),
            'settings' => ['editable' => \Radiance\SettingsTabs::editable($this->db, $me, true)],
            'features' => ['off' => \Radiance\Features::off_list()]]);
    }

    /** POST: the device's copy made (its manifest); GET sync/copy/<copy_id>: the copy itself, from a byte on */
    public function copy(): void
    {
        $method = $this->method();
        $this->verified($method === 'GET' ? 'GET' : 'POST');
        $this->live();
        $this->person();
        $folder = Copy::folder();
        $device_id = (int) $this->device['device_id'];
        if ($method === 'POST') {
            @set_time_limit(300);
            $async = preg_match('/(^|[,;\s])respond-async([,;\s]|$)/i', (string) ($_SERVER['HTTP_PREFER'] ?? '')) === 1;
            try {
                $r = Copy::request($this->db, $folder, $device_id, time(), $async);
                [$status, $answer] = $r;
            } catch (\Throwable $e) {
                error_log('radiance-pos: the copy for device ' . $device_id . ' failed: ' . $e->getMessage());
                $this->refuse(500, 'copy');
            }
            if ($status === 500) {
                $this->refuse(500, 'copy');
            }
            if ($status === 202) {
                $this->answer_and_close(202, (array) $answer, ['Retry-After: ' . Copy::RETRY_AFTER, 'Preference-Applied: respond-async']);
                if (isset($r[2])) {
                    // made now, the app already answered: nothing more goes to it
                    ignore_user_abort(true);
                    try {
                        Copy::build($this->db, $folder, $device_id, (string) $r[2], time());
                    } catch (\Throwable $e) {
                        error_log('radiance-pos: the copy for device ' . $device_id . ' failed: ' . $e->getMessage());
                        Devices::problem($this->db, $device_id, 'copy: ' . mb_substr($e->getMessage(), 0, 200), time());
                    }
                }
                exit;
            }
            if ($status === 429) {
                $this->refuse(429, 'wait', [], [], 'rpos_sync_error_copy_wait');
            }
            if ($status === 507) {
                // the owner sees it in Office > Devices; nothing is deleted to make room
                Devices::problem($this->db, $device_id, 'copies_full: the shop\'s device copies reached ' . intdiv(Copy::CAP_BYTES, 1048576) . ' MB', time());
                $this->refuse(507, 'copies_full');
            }
            $this->answer($answer);

            return;
        }
        $copy = Copy::file($this->db, $folder, $device_id, explode('?', (string) (SEGMENTS[3] ?? ''))[0]);
        if ($copy === null) {
            $this->refuse(404, 'no_copy');
        }
        $size = (int) filesize($copy['path']);
        [$status, $first, $last] = Copy::range($_SERVER['HTTP_RANGE'] ?? null, $size);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Accept-Ranges: bytes');
        header('Cache-Control: no-store');
        if ($status === 416) {
            header('Content-Range: bytes */' . $size);
            exit;
        }
        header('Content-Type: application/gzip');
        header('X-Rpos-Sha256: ' . $copy['sha256']);
        header('Content-Length: ' . ($last - $first + 1));
        if ($status === 206) {
            header('Content-Range: bytes ' . $first . '-' . $last . '/' . $size);
        }
        $in = fopen($copy['path'], 'rb');
        fseek($in, $first);
        $left = $last - $first + 1;
        while ($left > 0 && !feof($in)) {
            $chunk = fread($in, min(1048576, $left));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $left -= strlen($chunk);
            flush();
        }
        fclose($in);
        exit;
    }

    // ---- around every route ----

    /**
     * No session for a device (a browser's own session on this shop is left exactly as it was: never signed out by a
     * link to a sync route), the shop's settings and language; the shop's mode first
     */
    private function open(): void
    {
        self::no_session();
        header('Cache-Control: no-store');
        $this->db = new Db();
        AppConfig::load($this->db);
        date_default_timezone_set(AppConfig::get('timezone', 'Asia/Manila') ?: 'Asia/Manila');
        Lang::use(Lang::code() ?: 'en-US');
        Lang::load('rpos_sync');
        if (!\Radiance\SecureUrl::request($_SERVER)) {
            // Aikido (plaintext transport): passwords and tokens never cross a network in the clear
            $this->refuse(403, 'https_required');
        }
        $stop = \Radiance\ShopMode::stop(\Radiance\ShopMode::current());
        if ($stop !== null) {
            $this->refuse($stop === 'ban' ? 403 : 503, 'shop_' . $stop);
        }
    }

    /**
     * A machine endpoint keeps no session and sends no cookie: a new session is destroyed; a browser's existing one is
     * only let go unwritten (session_abort), never destroyed (as modules/radiance_sync does)
     */
    private static function no_session(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $sent = $_COOKIE[session_name()] ?? null;
            if (is_string($sent) && $sent === session_id()) {
                session_abort();
            } else {
                session_destroy();
            }
        }
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
    }

    /** A shop on the free plan (core/Plan) takes no pairing, push, pull or copy at all (402 plan_free); a shop whose subscription is off or past its due date takes no pairing, push, pull or copy (as Auth refuses a sign-in) */
    private function live(): void
    {
        // the free plan has no apps (core/Plan, owner 2026-12-07): its own code, as the unpaid refusal is
        if (\Radiance\Plan::free()) {
            $this->refuse(402, 'plan_free');
        }
        if (AppConfig::get('application_status', '1') != '1' || \Radiance\ShopMode::overdue(\Radiance\ShopMode::current(), date('Y-m-d'))) {
            $this->refuse(402, 'unpaid');
        }
    }

    /** The person a pull or a copy comes from (X-Rpos-Person): someone signed in online on this device; else 401 person */
    private function person(): int
    {
        $person = Devices::person($this->db, (int) $this->device['device_id'], (string) ($_SERVER['HTTP_X_RPOS_PERSON'] ?? ''), time());
        if ($person === null) {
            $this->refuse(401, 'person');
        }

        return $person;
    }

    /** The log pruned when it is due (Prune: at most once an hour); a failure never fails the request */
    private function prune(): void
    {
        try {
            Prune::maybe($this->db, time());
        } catch (\Throwable $e) {
            error_log('radiance-pos: pruning the sync log failed: ' . $e->getMessage());
        }
    }

    /** A signed request from a paired device, by the method the route takes */
    private function verified(string $method): void
    {
        $this->open();
        if ($this->method() !== $method) {
            $this->refuse(404, 'unknown');
        }
        $check = Devices::verify($this->db, $method, $this->uri(), (string) file_get_contents('php://input'), $this->headers(), time());
        if (!$check['ok']) {
            $this->refuse(401, (string) $check['error']);
        }
        $this->device = $check['device'];
    }

    /** @return array<string, mixed> the body's JSON object */
    private function json(): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($body)) {
            $this->refuse(400, 'body');
        }

        return $body;
    }

    private function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    private function uri(): string
    {
        return (string) ($_SERVER['REQUEST_URI'] ?? '');
    }

    /** @return array{device: string, time: string, sig: string, person: string, range: string} the person signed, the range not */
    private function headers(): array
    {
        return [
            'device' => (string) ($_SERVER['HTTP_X_RPOS_DEVICE'] ?? ''),
            'time' => (string) ($_SERVER['HTTP_X_RPOS_TIME'] ?? ''),
            'sig' => (string) ($_SERVER['HTTP_X_RPOS_SIG'] ?? ''),
            'person' => (string) ($_SERVER['HTTP_X_RPOS_PERSON'] ?? ''),
            'range' => (string) ($_SERVER['HTTP_RANGE'] ?? ''),
        ];
    }

    /** This shop file's schema: its last migration */
    private function schema(): int
    {
        return (int) ($this->db->value('SELECT max(version) FROM {rpos_migrations}') ?? 0);
    }

    private function answer(array $data): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * An answer sent whole and the connection closed, so the work after it (a copy made) keeps no app or CDN waiting:
     * its length said, then LiteSpeed's or FastCGI's finish-request when the host has one
     * @param list<string> $headers
     */
    private function answer_and_close(int $status, array $data, array $headers = []): void
    {
        $json = (string) json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        foreach ($headers as $header) {
            header($header);
        }
        header('Content-Length: ' . strlen($json));
        header('Connection: close');
        echo $json;
        flush();
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    /**
     * A feature the admin has off for the shop (#326, core/Features): 403 {"error": "feature_off", "feature": <id>,
     * "message": in the shop's language}, and $extra (a push's seq)
     * @param array<string, mixed> $extra
     */
    private function feature_off(string $feature, array $extra = []): never
    {
        $this->refuse(403, 'feature_off', [\Radiance\Features::name($feature)], ['feature' => $feature] + $extra);
    }

    /**
     * @param array<string, mixed> $extra fields sent with the refusal (a push's seq and reason)
     * @param string|null $message_key the words, when not the error's own (a copy's wait is not a sign-in's)
     */
    private function refuse(int $status, string $error, array $args = [], array $extra = [], ?string $message_key = null): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        $key = $message_key ?? 'rpos_sync_error_' . $error;
        $text = Lang::line($key, ...$args);
        echo json_encode(['ok' => false, 'error' => $error, 'message' => $text === $key ? Lang::line('rpos_sync_error_other') : $text] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
