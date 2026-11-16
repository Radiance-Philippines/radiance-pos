<?php
/**
 * A stateful stand-in Radiance ID for IAM P3a's tests (radiance-pos #366), served by PHP's built-in server, written apart from
 * core/ the way radianceph's admin builds the other side from the same contract (docs/IAM.md §API 1 to 9, API (P2), API (P3); PR
 * #138), as tests/fixtures/fake_radiance_id.php stands in for P1 and P2. It KEEPS people (the test's own scratch file: a real
 * Radiance ID keeps them encrypted) so retire, sign-in, pause, change and pull can be driven end to end:
 *   PHP_CLI_SERVER_WORKERS=4 FAKE_RID_DB=<state.sqlite> FAKE_RID_POS=<b64 public> FAKE_RID_ANSWER=<b64 secret> FAKE_RID_INTAKE=<b64 box keypair> \
 *     FAKE_RID_SEAL=<b64 the POS host's seal PUBLIC key> php -S 127.0.0.1:<port> tests/fixtures/fake_radiance_id_p3.php
 *
 * POST /iam/shadow/import (a copy; "for": "retire" keeps exactly the shop's hashes), /iam/shadow/changes (the outbox, in order),
 * /iam/check (the password checked against the kept hash by kind: yes with `person`, no, paused, limited with retry_after;
 * `purpose` signin|confirm; the answer carries step, current, cache_seq), /iam/cache/pull (the entries since the cursor, sealed to
 * the seal key; the nightly check's list compared; 409 not_retired, cache_ahead, seal_key; `shop_step` retired makes the shop
 * retired in effect, back ends it) and /iam/accounts/change (written first: made, renamed, password_set, updated, deleted; 409
 * username_taken, unknown_person, closed, not_retired, epoch_changed; the answer's entry sealed). Every answer is signed back over
 * the request's nonce. Its state (FAKE_RID_DB): shops, people, nonces, calls (path, status, error, bytes) and `settings`:
 *   answer  good | bad_signature | lost (a 502 nobody signed)      force  a JSON answer {"status": n, ...} given once
 *   delay   seconds every call sleeps first                         step   the owner's step for every shop (default retired)
 *   limited seconds of retry_after: every check answers limited      down   1: every call answers 503 unsigned (a dead host)
 * A call's body is never kept: only its size; the passwords opened are checked and forgotten.
 */

function fk_db(): PDO
{
    $pdo = new PDO('sqlite:' . getenv('FAKE_RID_DB'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA busy_timeout = 10000');

    return $pdo;
}

function fk_setting(PDO $db, string $key): ?string
{
    $value = $db->query('SELECT value FROM settings WHERE key = ' . $db->quote($key))->fetchColumn();

    return $value === false ? null : (string) $value;
}

function fk_b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function fk_answer(int $status, array $body, string $nonce, string $secret): void
{
    $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
    $time = time();
    $message = implode("\n", ['rid-answer-v1', preg_match('/^[0-9a-f]{32}$/D', $nonce) === 1 ? $nonce : '', (string) $status, (string) $time, hash('sha256', $raw)]);
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('X-Rid-Key: ' . substr(hash('sha256', sodium_crypto_sign_publickey_from_secretkey($secret)), 0, 16));
    header('X-Rid-Time: ' . $time);
    header('X-Rid-Signature: ' . fk_b64url(sodium_crypto_sign_detached($message, $secret)));
    echo $raw;
}

/** Radiance ID's fingerprint of an entry (docs/IAM.md §API (P3) 4): a keyed hash that never carries a hash on the wire */
function fk_fp(string $slug, array $p): string
{
    $key = hash('sha256', 'fake-rid-fingerprint-key', true);
    $json = json_encode([$slug, (int) $p['person'], $p['username'], (bool) $p['deleted'], (bool) $p['paused'], $p['kind'], $p['hash'], $p['password_at'] === null ? null : (int) $p['password_at'],
        $p['new_password'], (bool) $p['mfa'], $p['totp']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    return hash_hmac('sha256', "rid-cache-fp-v1\n" . $json, $key);
}

/** An entry as the contract's answers carry it, its secrets sealed to the seal key */
function fk_entry(string $slug, array $p, string $seal_public): array
{
    $sealed = base64_encode(sodium_crypto_box_seal((string) json_encode(['hash' => $p['hash'], 'totp' => $p['totp']], JSON_UNESCAPED_SLASHES), $seal_public));

    return ['seq' => (int) $p['seq'], 'person' => (int) $p['person'], 'username' => $p['username'], 'deleted' => (bool) $p['deleted'], 'paused' => (bool) $p['paused'],
        'kind' => $p['kind'], 'password_at' => $p['password_at'] === null ? null : (int) $p['password_at'], 'new_password' => $p['new_password'], 'mfa' => (bool) $p['mfa'],
        'secret_sealed' => $sealed, 'fp' => fk_fp($slug, $p)];
}

/** The kind of a hash a shop sent (version 1 md5 is wrapped on arrival, as Radiance ID does) */
function fk_kind(int $version, string $plain): array
{
    if ($version === 1) {
        return ['md5_wrapped', password_hash(strtolower($plain), PASSWORD_BCRYPT, ['cost' => 4])];
    }
    if ($version === 3) {
        return ['md5_wrapped', $plain];
    }

    return [str_starts_with($plain, '$argon2id$') ? 'argon2id' : 'bcrypt', $plain];
}

function fk_open(string $sealed, string $intake): ?string
{
    $bytes = $sealed !== '' && strlen($sealed) <= 1024 ? base64_decode($sealed, true) : false;
    $plain = is_string($bytes) ? @sodium_crypto_box_seal_open($bytes, $intake) : false;

    return is_string($plain) ? $plain : null;
}

$db = fk_db();
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$nonce = (string) ($_SERVER['HTTP_X_RID_NONCE'] ?? '');
$answer_secret = (string) base64_decode((string) getenv('FAKE_RID_ANSWER'), true);
$intake = (string) base64_decode((string) getenv('FAKE_RID_INTAKE'), true);
$seal_public = (string) base64_decode((string) getenv('FAKE_RID_SEAL'), true);
if ((fk_setting($db, 'answer') ?? 'good') === 'bad_signature') {
    $answer_secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x07", 32)));
}
$db->prepare('INSERT INTO calls (path, at, bytes) VALUES (?, ?, ?)')->execute([$path, time(), strlen($body)]);
$call = (int) $db->lastInsertId();
$refuse = static function (int $status, string $error, array $extra = []) use ($nonce, $answer_secret, $db, $call): never {
    $db->prepare('UPDATE calls SET status = ?, error = ? WHERE id = ?')->execute([$status, $error, $call]);
    fk_answer($status, ['ok' => false, 'error' => $error] + $extra, $nonce, $answer_secret);
    exit;
};
$paths = ['/iam/shadow/changes', '/iam/shadow/import', '/iam/check', '/iam/cache/pull', '/iam/accounts/change'];
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !in_array($path, $paths, true)) {
    http_response_code(404);
    exit;
}
if (fk_setting($db, 'down') === '1') {
    $db->prepare('UPDATE calls SET status = 503 WHERE id = ?')->execute([$call]);
    http_response_code(503); // a dead host: nothing signed
    echo 'Service Unavailable';
    exit;
}

// the signing (§API 3)
$pos = (string) base64_decode((string) getenv('FAKE_RID_POS'), true);
$key = (string) ($_SERVER['HTTP_X_RID_KEY'] ?? '');
$time = (string) ($_SERVER['HTTP_X_RID_TIME'] ?? '');
$signature = (string) ($_SERVER['HTTP_X_RID_SIGNATURE'] ?? '');
if ($key === '' || $time === '' || $nonce === '' || $signature === '') {
    $refuse(401, 'unsigned');
}
if ($key !== substr(hash('sha256', $pos), 0, 16)) {
    $refuse(401, 'unknown_key');
}
$sig = base64_decode(strtr($signature, '-_', '+/') . str_repeat('=', (4 - strlen($signature) % 4) % 4), true);
$message = implode("\n", ['rid-request-v1', 'POST', $path, $time, $nonce, hash('sha256', $body)]);
if (!is_string($sig) || strlen($sig) !== 64 || !sodium_crypto_sign_verify_detached($sig, $message, $pos)) {
    $refuse(401, 'signature');
}
if (abs((int) $time - time()) > 60) {
    $refuse(401, 'expired', ['server_time' => time()]);
}
try {
    $db->prepare('INSERT INTO nonces (nonce) VALUES (?)')->execute([$nonce]);
} catch (PDOException) {
    $refuse(409, 'replayed');
}
$delay = fk_setting($db, 'delay');
if ($delay !== null && is_numeric($delay)) {
    usleep((int) ((float) $delay * 1000000));
}
$db->exec('BEGIN IMMEDIATE');
$force = fk_setting($db, 'force');
if ($force !== null) {
    $db->exec("DELETE FROM settings WHERE key = 'force'");
}
$db->exec('COMMIT');
if ($force !== null) {
    $forced = (array) json_decode($force, true);
    $status = (int) ($forced['status'] ?? 500);
    unset($forced['status']);
    $refuse($status, (string) ($forced['error'] ?? 'unknown'), array_diff_key($forced, ['error' => 1]));
}

$data = json_decode($body, true);
if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_string($data['shop'] ?? null) || preg_match('/^[a-z0-9_-]{1,64}$/D', $data['shop']) !== 1) {
    $refuse(422, 'invalid', ['field' => 'shop']);
}
$slug = $data['shop'];
if ($slug === 'demo') {
    $refuse(422, 'demo');
}
if (!is_string($data['epoch'] ?? null) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $data['epoch']) !== 1) {
    $refuse(422, 'invalid', ['field' => 'epoch']);
}
$epoch = $data['epoch'];
$ok = static function (array $reply, int $status = 200) use ($db, $call, $nonce, $answer_secret): never {
    $db->prepare('UPDATE calls SET status = ? WHERE id = ?')->execute([$status, $call]);
    fk_answer($status, ['ok' => true] + $reply, $nonce, $answer_secret);
    exit;
};
$step = fk_setting($db, 'step') ?? 'retired';
// IAM Ban (docs/IAM.md §API (Ban)): the persons the owner banned (setting `banned`, a JSON list of person ids) and whether this request knows `banned`;
// what `knows` each path was sent is kept as the setting `knows:<path>` for the tests
$banned_ids = array_map('intval', (array) json_decode(fk_setting($db, 'banned') ?? '[]', true));
sort($banned_ids);
$knows_banned = is_array($data['knows'] ?? null) && in_array('banned', $data['knows'], true);
$db->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value')->execute(['knows:' . $path, json_encode($data['knows'] ?? null)]);
$shop = static function () use ($db, $slug): ?array {
    $row = $db->query('SELECT * FROM shops WHERE slug = ' . $db->quote($slug))->fetch();

    return $row === false ? null : $row;
};
$person_row = static function (int $person) use ($db, $slug): ?array {
    $row = $db->query('SELECT * FROM people WHERE shop = ' . $db->quote($slug) . ' AND person = ' . $person)->fetch();

    return $row === false ? null : $row;
};
/** One more entry number for the shop: the row's seq */
$bump = static function () use ($db, $slug): int {
    $db->prepare('UPDATE shops SET cache_seq = cache_seq + 1 WHERE slug = ?')->execute([$slug]);

    return (int) $db->query('SELECT cache_seq FROM shops WHERE slug = ' . $db->quote($slug))->fetchColumn();
};
$put = static function (array $p) use ($db, $slug): void {
    $db->prepare('INSERT INTO people (shop, person, username, deleted, paused, kind, hash, password_at, new_password, mfa, totp, seq, name, email) VALUES
        (:shop, :person, :username, :deleted, :paused, :kind, :hash, :password_at, :new_password, :mfa, :totp, :seq, :name, :email)
        ON CONFLICT (shop, person) DO UPDATE SET username = excluded.username, deleted = excluded.deleted, paused = excluded.paused, kind = excluded.kind, hash = excluded.hash,
        password_at = excluded.password_at, new_password = excluded.new_password, mfa = excluded.mfa, totp = excluded.totp, seq = excluded.seq, name = excluded.name, email = excluded.email')
        ->execute(['shop' => $slug] + $p);
};

if ($path === '/iam/shadow/import') {
    $was = $db->query('SELECT retired_in_effect FROM shops WHERE slug = ' . $db->quote($slug))->fetchColumn();
    if ((int) $was === 1) {
        $refuse(409, 'retired'); // an import for a shop retired in effect
    }
    if (!is_array($data['people'] ?? null) || !is_int($data['outbox_seq'] ?? null)) {
        $refuse(422, 'invalid', ['field' => 'people']);
    }
    $db->exec('BEGIN IMMEDIATE');
    $hashes = 0;
    foreach ($data['people'] as $i => $p) {
        $plain = ($p['hash_sealed'] ?? null) !== null ? fk_open((string) $p['hash_sealed'], $intake) : null;
        if (($p['hash_sealed'] ?? null) !== null && $plain === null) {
            $db->exec('ROLLBACK');
            $refuse(422, 'seal', ['field' => 'people.' . $i . '.hash_sealed']);
        }
        $kind = null;
        $hash = null;
        if ($plain !== null) {
            $hashes++;
            [$kind, $hash] = fk_kind((int) $p['hash_version'], $plain);
            if (fk_setting($db, 'corrupt') === (string) $p['person']) {
                $hash = password_hash('not-the-shops-hash', PASSWORD_BCRYPT, ['cost' => 4]); // the test's wrong copy of one hash
            }
        }
        $seq = $bump();
        $db->prepare('INSERT INTO people (shop, person, username, deleted, paused, kind, hash, password_at, new_password, mfa, totp, seq, name, email) VALUES
            (?, ?, ?, ?, 0, ?, ?, ?, ?, 0, NULL, ?, ?, ?) ON CONFLICT (shop, person) DO UPDATE SET username = excluded.username, deleted = excluded.deleted, kind = excluded.kind,
            hash = excluded.hash, password_at = excluded.password_at, new_password = excluded.new_password, seq = excluded.seq, name = excluded.name, email = excluded.email')
            ->execute([$slug, $p['person'], $p['username'], !empty($p['deleted']) ? 1 : 0, $kind, $hash, $p['password_at'] ?? null, !empty($p['new_password_due']) ? 'due' : 'none', $seq, $p['name'] ?? null, $p['email'] ?? null]);
    }
    $db->prepare('INSERT INTO shops (slug, epoch, last, imported, cache_seq, retired_in_effect) VALUES (?, ?, ?, 1, 0, 0) ON CONFLICT (slug) DO UPDATE SET epoch = excluded.epoch, last = ?, imported = 1')
        ->execute([$slug, $epoch, $data['outbox_seq'], $data['outbox_seq']]);
    $db->prepare('INSERT INTO imports (shop, for_what, people, hashes) VALUES (?, ?, ?, ?)')->execute([$slug, (string) ($data['for'] ?? ''), count($data['people']), $hashes]);
    $db->exec('COMMIT');
    $ok(['shop' => $slug, 'batch' => $data['batch'] ?? '', 'repeat' => false, 'counts' => ['people' => count($data['people']), 'hashes' => $hashes]]);
}

$row = $shop();
if ($row === null || (int) $row['imported'] !== 1) {
    $refuse(409, 'not_imported');
}
if ((int) $row['retired_in_effect'] === 0 || $row['epoch'] === null) {
    // not retired in effect: the changes endpoint (the outbox) takes the shop's epoch rules of P1
}

if ($path === '/iam/shadow/changes') {
    if ((int) $row['retired_in_effect'] === 1) {
        $refuse(409, 'retired');
    }
    if (!hash_equals((string) $row['epoch'], $epoch)) {
        $refuse(409, 'epoch_changed');
    }
    $db->exec('BEGIN IMMEDIATE');
    $last = (int) $row['last'];
    $applied = 0;
    foreach ((array) ($data['changes'] ?? []) as $change) {
        $seq = (int) ($change['seq'] ?? 0);
        if ($seq <= $last) {
            continue;
        }
        if ($seq !== $last + 1) {
            $db->exec('ROLLBACK');
            $refuse(409, 'gap', ['expected' => $last + 1]);
        }
        $last = $seq;
        $applied++;
        $p = $person_row((int) $change['person']) ?? ['person' => (int) $change['person'], 'username' => '', 'deleted' => 0, 'paused' => 0, 'kind' => null, 'hash' => null, 'password_at' => null,
            'new_password' => 'none', 'mfa' => 0, 'totp' => null, 'seq' => 0, 'name' => null, 'email' => null];
        $type = (string) $change['type'];
        if (isset($change['username'])) {
            $p['username'] = (string) $change['username'];
        }
        if (array_key_exists('hash_sealed', $change)) {
            $plain = $change['hash_sealed'] === null ? null : fk_open((string) $change['hash_sealed'], $intake);
            [$p['kind'], $p['hash']] = $plain === null ? [null, null] : fk_kind((int) $change['hash_version'], $plain);
            $p['password_at'] = $change['password_at'] ?? null;
            $p['new_password'] = !empty($change['new_password_due']) ? 'due' : 'none';
        }
        if ($type === 'deleted') {
            $p['deleted'] = 1;
        }
        if ($type === 'made') {
            $p['deleted'] = !empty($change['deleted']) ? 1 : 0;
        }
        $p['seq'] = $bump();
        $put($p);
    }
    $db->prepare('UPDATE shops SET last = ? WHERE slug = ?')->execute([$last, $slug]);
    $db->exec('COMMIT');
    $ok(['shop' => $slug, 'acked_through' => $last, 'applied' => $applied, 'repeated' => 0, 'skipped' => 0, 'step' => $step]
        + (fk_setting($db, 'no_banned_list') === '1' ? [] : ['banned' => array_values(array_filter($banned_ids, static fn (int $id): bool => $person_row($id) !== null))]));
}

if ($path === '/iam/check') {
    $username = $data['username'] ?? null;
    if (!is_string($username) || $username === '' || mb_strlen($username) > 160) {
        $refuse(422, 'invalid', ['field' => 'username']);
    }
    $plain = fk_open((string) ($data['password_sealed'] ?? ''), $intake);
    if ($plain === null || $plain === '') {
        $refuse(422, 'seal', ['field' => 'password_sealed']);
    }
    $purpose = (string) ($data['purpose'] ?? 'signin');
    $db->prepare('INSERT INTO checks (shop, username, purpose, device, cursor, hash_version, pw_sha, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$slug, $username, $purpose, (string) ($data['device'] ?? ''), $data['cursor'] ?? null, $data['hash_version'] ?? null, hash('sha256', $plain), (int) ($data['at'] ?? 0)]);
    $found = $db->query('SELECT * FROM people WHERE shop = ' . $db->quote($slug) . ' AND username = ' . $db->quote($username) . ' COLLATE NOCASE AND deleted = 0')->fetch();
    $reply = ['step' => $step, 'current' => true, 'cache_seq' => (int) $row['cache_seq'], 'recorded' => (int) $db->lastInsertId()];
    $limited = fk_setting($db, 'limited');
    if ($limited !== null) {
        $ok($reply + ['answer' => 'limited', 'retry_after' => (int) $limited]);
    }
    if ($found === false || $found['hash'] === null) {
        $ok($reply + ['answer' => 'no', 'reason' => $found === false ? 'no_account' : 'no_password']);
    }
    $good = match ($found['kind']) {
        'md5_wrapped' => password_verify(md5($plain), $found['hash']),
        default => password_verify($plain, $found['hash']),
    };
    $plain = '';
    $is_banned = in_array((int) $found['person'], $banned_ids, true);
    if ($is_banned && !$knows_banned) {
        $ok($reply + ['answer' => 'paused']); // an older build: `paused`, before the password
    }
    if ($is_banned && $good) {
        $ok($reply + ['answer' => 'banned', 'person' => (int) $found['person']]);
    }
    if ($is_banned) {
        $ok($reply + ['answer' => 'no', 'reason' => 'password_differs']);
    }
    if ((int) $found['paused'] === 1) {
        $ok($reply + ['answer' => 'paused']);
    }
    $ok($good ? $reply + ['answer' => 'yes', 'person' => (int) $found['person']] : $reply + ['answer' => 'no', 'reason' => 'password_differs']);
}

if ($path === '/iam/cache/pull') {
    $retiring = (int) $row['retired_in_effect'] === 0;
    if ($step !== 'retired' && (int) $row['retired_in_effect'] === 0) {
        $refuse(409, 'not_retired', ['step' => $step]);
    }
    $pair_id = substr(hash('sha256', $seal_public), 0, 16);
    if (($data['seal_key'] ?? null) !== $pair_id) {
        $refuse(422, 'seal_key');
    }
    $cursor = $data['cursor'] ?? null;
    if (!is_int($cursor) || $cursor < 0) {
        $refuse(422, 'invalid', ['field' => 'cursor']);
    }
    if ($cursor > (int) $row['cache_seq']) {
        $refuse(409, 'cache_ahead', ['cache_seq' => (int) $row['cache_seq']]);
    }
    $shop_step = (string) ($data['shop_step'] ?? '');
    $side = fk_setting($db, 'pull_outbox'); // the test: a change the shop writes while the tool is between its steps 5 and 6
    if ($side !== null && $shop_step === 'retiring' && ($data['limit'] ?? 0) > 1) {
        $db->exec("DELETE FROM settings WHERE key = 'pull_outbox'");
        $file = new PDO('sqlite:' . $side);
        $file->exec('PRAGMA busy_timeout = 10000');
        $file->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (" . time() . ", 'updated', 2, '{\"name\":\"Late\"}')");
    }
    $db->prepare('INSERT INTO pulls (shop, cursor, shop_step, fallbacks, check_rows, at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$slug, $cursor, $shop_step, json_encode($data['fallbacks'] ?? null), isset($data['check']) ? count($data['check']) : null, time()]);
    if ($shop_step === 'retired') {
        if (!hash_equals((string) $row['epoch'], $epoch)) {
            $db->prepare('UPDATE shops SET epoch = ? WHERE slug = ?')->execute([$epoch, $slug]);
        }
        $db->prepare('UPDATE shops SET retired_in_effect = 1 WHERE slug = ?')->execute([$slug]);
    } elseif ($shop_step === 'back') {
        $db->prepare('UPDATE shops SET retired_in_effect = 0 WHERE slug = ?')->execute([$slug]);
    } elseif ($retiring && !hash_equals((string) $row['epoch'], $epoch)) {
        $refuse(409, 'epoch_changed');
    }
    $reply = ['step' => $step, 'retired' => $shop_step === 'retired' || (int) $row['retired_in_effect'] === 1];
    $full = $cursor === 0;
    $check = null;
    if (isset($data['check']) && is_array($data['check'])) {
        $theirs = [];
        foreach ($data['check'] as $r) {
            $theirs[(int) $r[0]] = [(int) $r[1], (string) $r[2]];
        }
        $missing = $extra = $differs = 0;
        foreach ($db->query('SELECT * FROM people WHERE shop = ' . $db->quote($slug))->fetchAll() as $p) {
            if (!isset($theirs[(int) $p['person']])) {
                $missing++;
            } elseif ($theirs[(int) $p['person']] !== [(int) $p['seq'], fk_fp($slug, $p)]) {
                $differs++;
            }
            unset($theirs[(int) $p['person']]);
        }
        $extra = count($theirs);
        $check = ['passed' => $missing + $extra + $differs === 0, 'missing' => $missing, 'extra' => $extra, 'differs' => $differs];
        $full = $full || !$check['passed'];
        $cursor = $check['passed'] ? $cursor : 0;
    }
    $entries = [];
    $more = false;
    $limit = max(1, min(100, (int) ($data['limit'] ?? 100)));
    $rows = $db->query('SELECT * FROM people WHERE shop = ' . $db->quote($slug) . ' AND seq > ' . $cursor . ' ORDER BY seq LIMIT ' . ($limit + 1))->fetchAll();
    if (count($rows) > $limit) {
        $more = true;
        $rows = array_slice($rows, 0, $limit);
    }
    foreach ($rows as $p) {
        $entry = fk_entry($slug, $p, $seal_public);
        $entry['banned'] = in_array((int) $p['person'], $banned_ids, true);
        $entries[] = $entry;
    }
    $new_cursor = $entries === [] ? $cursor : (int) $entries[array_key_last($entries)]['seq'];
    $reply += ['cursor' => $new_cursor, 'more' => $more, 'full' => $full, 'cache_seq' => (int) $row['cache_seq'], 'entries' => $entries];
    if ($check !== null) {
        $reply['check'] = $check;
    }
    $ok($reply);
}

// /iam/accounts/change: written first
if ((int) $row['retired_in_effect'] !== 1 || $step !== 'retired') {
    $refuse(409, 'not_retired', ['step' => $step]);
}
if (!hash_equals((string) $row['epoch'], $epoch)) {
    $refuse(409, 'epoch_changed');
}
$person = $data['person'] ?? null;
if (!is_int($person) || $person < 1 || !is_array($data['changes'] ?? null) || $data['changes'] === [] || count($data['changes']) > 10) {
    $refuse(422, 'invalid', ['field' => 'changes']);
}
if (($data['seal_key'] ?? null) !== substr(hash('sha256', $seal_public), 0, 16)) {
    $refuse(422, 'seal_key');
}
$db->prepare('INSERT INTO account_calls (shop, person, via, by_person, types, at) VALUES (?, ?, ?, ?, ?, ?)')
    ->execute([$slug, $person, (string) ($data['via'] ?? ''), $data['by'] ?? null, implode(',', array_map(static fn ($c) => (string) ($c['type'] ?? ''), $data['changes'])), time()]);
$db->exec('BEGIN IMMEDIATE');
$p = $person_row($person);
foreach ($data['changes'] as $change) {
    $type = (string) ($change['type'] ?? '');
    if ($type !== 'made' && $p === null) {
        $db->exec('ROLLBACK');
        $refuse(409, 'unknown_person');
    }
    if ($type === 'made' && $p !== null && ($data['via'] ?? '') !== 'restore') {
        $db->exec('ROLLBACK');
        $refuse(409, 'exists');
    }
    if ($type !== 'made' && $type !== 'deleted' && (int) $p['deleted'] === 1) {
        $db->exec('ROLLBACK');
        $refuse(409, 'closed');
    }
    $p ??= ['person' => $person, 'username' => '', 'deleted' => 0, 'paused' => 0, 'kind' => null, 'hash' => null, 'password_at' => null, 'new_password' => 'none', 'mfa' => 0, 'totp' => null, 'seq' => 0, 'name' => null, 'email' => null];
    if (isset($change['username'])) {
        $taken = $db->query('SELECT COUNT(*) FROM people WHERE shop = ' . $db->quote($slug) . ' AND username = ' . $db->quote((string) $change['username']) . ' COLLATE NOCASE AND deleted = 0 AND person != ' . $person)->fetchColumn();
        if ((int) $taken > 0) {
            $db->exec('ROLLBACK');
            $refuse(409, 'username_taken');
        }
        $p['username'] = (string) $change['username'];
    }
    if (array_key_exists('hash_sealed', $change)) {
        $plain = $change['hash_sealed'] === null ? null : fk_open((string) $change['hash_sealed'], $intake);
        if ($change['hash_sealed'] !== null && $plain === null) {
            $db->exec('ROLLBACK');
            $refuse(422, 'seal', ['field' => 'hash_sealed']);
        }
        [$p['kind'], $p['hash']] = $plain === null ? [null, null] : fk_kind((int) ($change['hash_version'] ?? 2), $plain);
        $p['password_at'] = $change['password_at'] ?? null;
        $p['new_password'] = !empty($change['new_password_due']) ? 'due' : 'none';
    }
    if (isset($change['new_password']) && in_array($change['new_password'], ['due', 'declined', 'none'], true)) {
        $p['new_password'] = $change['new_password'];
    }
    foreach (['name', 'email'] as $f) {
        if (array_key_exists($f, $change)) {
            $p[$f] = $change[$f];
        }
    }
    if ($type === 'made') {
        $p['deleted'] = !empty($change['deleted']) ? 1 : 0;
        if (array_key_exists('paused', $change) && ($data['via'] ?? '') === 'restore') {
            $p['paused'] = !empty($change['paused']) ? 1 : 0;
        }
    }
    if ($type === 'deleted') {
        $p['deleted'] = 1;
    }
}
$p['seq'] = $bump();
$put($p);
$db->exec('COMMIT');
if (fk_setting($db, 'lost_account') === '1') {
    $db->prepare('UPDATE calls SET status = 502 WHERE id = ?')->execute([$call]);
    http_response_code(502); // committed, but the answer never arrives as Radiance ID's
    echo 'Bad Gateway';
    exit;
}
$ok(['shop' => $slug, 'person' => $person, 'applied' => count($data['changes']), 'cache_seq' => (int) $p['seq'], 'entry' => fk_entry($slug, $p, $seal_public)]);
