<?php
/**
 * A stand-in Radiance ID for the tests (radiance-pos #321), served by PHP's built-in server, as radianceph's
 * admin/tests/Support/FakeRadianceId.php stands in for it there (branch iam-p1):
 *   PHP_CLI_SERVER_WORKERS=4 FAKE_RID_DB=<state.sqlite> FAKE_RID_POS=<b64> FAKE_RID_ANSWER=<b64> FAKE_RID_INTAKE=<b64> \
 *     php -S 127.0.0.1:<port> tests/fixtures/fake_radiance_id.php
 *
 * POST /iam/shadow/changes and /iam/shadow/import as docs/IAM.md §API 3, 4, 5 and 7 say, written apart from
 * core/RadianceId (the signing as the admin's App\Support\Iam\IamSignature, the queue as its ShadowChanges, the copy as
 * its ShadowImport): the signing headers checked (the POS key's id, ±60 s, the nonce once, the Ed25519 signature over
 * the method, path, time, nonce and the body's SHA-256), the shop file's epoch checked on both (the admin's pattern
 * /^[A-Za-z0-9_-]{16,64}$/D, else 422 invalid naming `epoch`; #354), the shop's changes applied in order (not_imported
 * before its first copy, 409 epoch_changed from another epoch than the last copy's, out_of_order, 409 gap with
 * `expected`, numbers already applied acknowledged again and not applied twice), a copy taken (its counts checked, a new
 * epoch taken whatever its outbox_seq, else stale when older than the changes applied), every sealed hash opened with
 * the intake key, in memory only, and every answer signed back with the answer key over the request's nonce.
 *
 * POST /iam/shadow/compare (#321 step 6, §API 6) as the admin's ShadowCompare checks it: v 1, the shop, the username (1 to
 * 160), result ok|denied, method password, hash_version 1 to 3 or null, at, address (an IP or null), the shop copied
 * before (else 409 not_imported), the password opened with the intake key in memory only and written down as its length
 * and SHA-256 (the test's own scratch file: a real Radiance ID forgets it) so a test can tell it is the one typed; the
 * answer {ok, recorded, outcome}. A `compares` table in the state file (shop, username, result, hash_version, address,
 * at, method, pw_len, pw_sha: never the sealed value).
 * POST /iam/check (P2, #360, §API (P2) 1): v 1, shop (never demo: 422 demo), username 1 to 160, password_sealed (opened with the
 * intake key in memory only, kept as its length and SHA-256), epoch (the pattern), outbox_seq (int >= 0), hash_version 1 to
 * 3 or null, address (an IP or null), device web|windows|android|unknown, at; the shop copied before (else 409
 * not_imported). The answer {ok, step, answer, current, reason?, recorded} comes from the test's settings: `check` (JSON
 * {answer, current, step}: given to every check until changed) or, when `check_sha` (a password's SHA-256) is set, yes
 * when the password typed is that one and no (reason password_differs) when not; current is true unless `check` says. Each
 * check is a row in `checks` (shop, username, device, epoch, outbox_seq, hash_version, pw_len, pw_sha). A changes batch
 * may carry outbox_seq and fallbacks (checked, kept in `beats`: shop, outbox_seq, fallbacks JSON, changes).
 * P5a (radiance-pos #386): /iam/roles/import and /iam/roles/compare (§P5.9 1, 2) keep each body as it came in `roles_bodies` (the test
 * creates it) and answer ok; the setting `roles_mismatch` (a JSON list of person ids) is the compare's `mismatch`.
 * Its state (FAKE_RID_DB, the test's own scratch file): shops (slug, imported, last, epoch), the nonces, what was
 * applied (seq, type, person, whether its seal opened: never a hash or a sealed value), the copies taken (imports:
 * batch, epoch, outbox_seq, people, seals opened, whether the epoch was new), each call, and the test's modes:
 *   answer   good | bad_signature (signed with another key) | lost (applied, then a 502 nobody signed)
 *   force    a JSON answer {"status": n, ...} given once, before anything is applied
 *   delay    seconds (a number) every call sleeps before it answers: a slow Radiance ID
 * Keys: FAKE_RID_POS (POS v3's host key, public), FAKE_RID_ANSWER (the answer key's 64-byte secret), FAKE_RID_INTAKE
 * (the intake key pair, crypto_box keypair), base64; made up by the test, never real ones.
 */

function fake_rid_db(): PDO
{
    $pdo = new PDO('sqlite:' . getenv('FAKE_RID_DB'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA busy_timeout = 10000');

    return $pdo;
}

function fake_rid_setting(PDO $db, string $key): ?string
{
    $value = $db->query('SELECT value FROM settings WHERE key = ' . $db->quote($key))->fetchColumn();

    return $value === false ? null : (string) $value;
}

function fake_rid_b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** The answer, signed back over the request's nonce (as the admin's VerifyIamRequest::sign) */
function fake_rid_answer(int $status, array $body, string $nonce, string $secret): void
{
    $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
    $time = time();
    $message = implode("\n", ['rid-answer-v1', preg_match('/^[0-9a-f]{32}$/D', $nonce) === 1 ? $nonce : '', (string) $status, (string) $time, hash('sha256', $raw)]);
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store, private, max-age=0');
    header('X-Rid-Key: ' . substr(hash('sha256', sodium_crypto_sign_publickey_from_secretkey($secret)), 0, 16));
    header('X-Rid-Time: ' . $time);
    header('X-Rid-Signature: ' . fake_rid_b64url(sodium_crypto_sign_detached($message, $secret)));
    echo $raw;
}

$db = fake_rid_db();
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$nonce = (string) ($_SERVER['HTTP_X_RID_NONCE'] ?? '');
$answer_secret = (string) base64_decode((string) getenv('FAKE_RID_ANSWER'), true);
$mode = fake_rid_setting($db, 'answer') ?? 'good';
if ($mode === 'bad_signature') {
    $answer_secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x07", 32)));
}
$db->prepare('INSERT INTO calls (path, at, bytes) VALUES (?, ?, ?)')->execute([$path, time(), strlen($body)]);
$call = (int) $db->lastInsertId();
$refuse = static function (int $status, string $error, array $extra = []) use ($nonce, $answer_secret, $db, $call): never {
    $db->prepare('UPDATE calls SET status = ?, error = ? WHERE id = ?')->execute([$status, $error, $call]);
    fake_rid_answer($status, ['ok' => false, 'error' => $error] + $extra, $nonce, $answer_secret);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !in_array($path, ['/iam/shadow/changes', '/iam/shadow/import', '/iam/shadow/compare', '/iam/check', '/iam/roles/import', '/iam/roles/compare'], true)) {
    http_response_code(404);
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
if (preg_match('/^\d{1,12}$/D', $time) !== 1 || preg_match('/^[0-9a-f]{32}$/D', $nonce) !== 1 || preg_match('/^[A-Za-z0-9_-]+$/D', $signature) !== 1) {
    $refuse(400, 'malformed');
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

// a slow Radiance ID (the test's `delay`)
$delay = fake_rid_setting($db, 'delay');
if ($delay !== null && is_numeric($delay)) {
    usleep((int) ((float) $delay * 1000000));
}

// the test's one forced answer
$db->exec('BEGIN IMMEDIATE');
$force = fake_rid_setting($db, 'force');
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
$intake = (string) base64_decode((string) getenv('FAKE_RID_INTAKE'), true);
if ($path === '/iam/check') {
    $db->exec('CREATE TABLE IF NOT EXISTS checks (id INTEGER PRIMARY KEY AUTOINCREMENT, shop TEXT, username TEXT, device TEXT, epoch TEXT, outbox_seq INTEGER, hash_version INTEGER, pw_len INTEGER, pw_sha TEXT, at INTEGER)');
    if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_string($data['shop'] ?? null) || preg_match('/^[a-z0-9_-]{1,64}$/D', $data['shop']) !== 1) {
        $refuse(422, 'invalid', ['field' => 'shop']);
    }
    $username = $data['username'] ?? null;
    if (!is_string($username) || $username === '' || mb_strlen($username) > 160) {
        $refuse(422, 'invalid', ['field' => 'username']);
    }
    if (!is_string($data['epoch'] ?? null) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $data['epoch']) !== 1) {
        $refuse(422, 'invalid', ['field' => 'epoch']);
    }
    if (!is_int($data['outbox_seq'] ?? null) || $data['outbox_seq'] < 0) {
        $refuse(422, 'invalid', ['field' => 'outbox_seq']);
    }
    $version = $data['hash_version'] ?? null;
    if ($version !== null && (!is_int($version) || $version < 1 || $version > 3)) {
        $refuse(422, 'invalid', ['field' => 'hash_version']);
    }
    $address = $data['address'] ?? null;
    if ($address !== null && (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false)) {
        $refuse(422, 'invalid', ['field' => 'address']);
    }
    if (!in_array($data['device'] ?? null, ['web', 'windows', 'android', 'unknown'], true) || !is_int($data['at'] ?? null)) {
        $refuse(422, 'invalid', ['field' => 'device']);
    }
    if ($data['shop'] === 'demo') {
        $refuse(422, 'demo');
    }
    $row = $db->query('SELECT imported FROM shops WHERE slug = ' . $db->quote($data['shop']))->fetch();
    if ($row === false || (int) $row['imported'] !== 1) {
        $refuse(409, 'not_imported');
    }
    $sealed = $data['password_sealed'] ?? null;
    $bytes = is_string($sealed) && $sealed !== '' && strlen($sealed) <= 1024 ? base64_decode($sealed, true) : false;
    $plain = is_string($bytes) ? @sodium_crypto_box_seal_open($bytes, $intake) : false;
    if (!is_string($plain) || $plain === '') {
        $refuse(422, 'seal', ['field' => 'password_sealed']);
    }
    $sha = hash('sha256', $plain);
    $db->prepare('INSERT INTO checks (shop, username, device, epoch, outbox_seq, hash_version, pw_len, pw_sha, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$data['shop'], $username, $data['device'], $data['epoch'], $data['outbox_seq'], $version, strlen($plain), $sha, $data['at']]);
    $recorded = (int) $db->lastInsertId();
    $plain = '';
    $set = (array) json_decode((string) fake_rid_setting($db, 'check'), true);
    $known = fake_rid_setting($db, 'check_sha');
    $reply = ['ok' => true, 'step' => (string) ($set['step'] ?? 'decide'), 'answer' => (string) ($set['answer'] ?? 'yes'), 'current' => (bool) ($set['current'] ?? true), 'recorded' => $recorded];
    if ($known !== null && !isset($set['answer'])) {
        $reply['answer'] = hash_equals($known, $sha) ? 'yes' : 'no';
    }
    if ($reply['answer'] === 'no') {
        $reply['reason'] = 'password_differs';
    }
    $db->prepare('UPDATE calls SET status = 200 WHERE id = ?')->execute([$call]);
    fake_rid_answer(200, $reply, $nonce, $answer_secret);
    exit;
}
if ($path === '/iam/shadow/compare') {
    // a sign-in's compare (§API 6): the admin's ShadowCompare validators, then the password opened in memory only
    if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_string($data['shop'] ?? null) || preg_match('/^[a-z0-9_-]{1,64}$/D', $data['shop']) !== 1) {
        $refuse(422, 'invalid', ['field' => 'shop']);
    }
    $username = $data['username'] ?? null;
    if (!is_string($username) || $username === '' || mb_strlen($username) > 160) {
        $refuse(422, 'invalid', ['field' => 'username']);
    }
    if (!in_array($data['result'] ?? null, ['ok', 'denied'], true)) {
        $refuse(422, 'invalid', ['field' => 'result']);
    }
    if (array_key_exists('method', $data) && $data['method'] !== null && $data['method'] !== 'password') {
        $refuse(422, 'invalid', ['field' => 'method']);
    }
    $version = $data['hash_version'] ?? null;
    if ($version !== null && (!is_int($version) || $version < 1 || $version > 3)) {
        $refuse(422, 'invalid', ['field' => 'hash_version']);
    }
    $at = $data['at'] ?? null;
    if ($at !== null && (!is_int($at) || $at < 0)) {
        $refuse(422, 'invalid', ['field' => 'at']);
    }
    $address = $data['address'] ?? null;
    if ($address !== null && (!is_string($address) || strlen($address) > 45 || filter_var($address, FILTER_VALIDATE_IP) === false)) {
        $refuse(422, 'invalid', ['field' => 'address']);
    }
    if ($data['shop'] === 'demo') {
        $refuse(422, 'demo');
    }
    $row = $db->query('SELECT imported FROM shops WHERE slug = ' . $db->quote($data['shop']))->fetch();
    if ($row === false || (int) $row['imported'] !== 1) {
        $refuse(409, 'not_imported');
    }
    $sealed = $data['password_sealed'] ?? null;
    $bytes = is_string($sealed) && $sealed !== '' && strlen($sealed) <= 1024 ? base64_decode($sealed, true) : false;
    $plain = is_string($bytes) ? @sodium_crypto_box_seal_open($bytes, $intake) : false;
    if (!is_string($plain) || $plain === '') {
        $refuse(422, 'seal', ['field' => 'password_sealed']);
    }
    $db->prepare('INSERT INTO compares (shop, username, result, hash_version, address, at, method, pw_len, pw_sha) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$data['shop'], $username, $data['result'], $version, $address, $at, $data['method'] ?? 'password', strlen($plain), hash('sha256', $plain)]);
    $recorded = (int) $db->lastInsertId();
    $plain = '';
    $db->prepare('UPDATE calls SET status = 200 WHERE id = ?')->execute([$call]);
    fake_rid_answer(200, ['ok' => true, 'recorded' => $recorded, 'outcome' => 'match'], $nonce, $answer_secret);
    exit;
}
if ($path === '/iam/roles/import' || $path === '/iam/roles/compare') {
    // P5a (radianceph docs/IAM.md §P5.9 1, 2; radiance-pos #386): the body is kept as it came, for the test to compare with its fixture
    if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_string($data['shop'] ?? null) || preg_match('/^[a-z0-9_-]{1,64}$/D', $data['shop']) !== 1) {
        $refuse(422, 'invalid', ['field' => 'shop']);
    }
    if ($data['shop'] === 'demo') {
        $refuse(422, 'demo');
    }
    if (!is_string($data['epoch'] ?? null) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $data['epoch']) !== 1) {
        $refuse(422, 'invalid', ['field' => 'epoch']);
    }
    $db->exec('CREATE TABLE IF NOT EXISTS roles_bodies (id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT, shop TEXT, body TEXT)');
    $db->prepare('INSERT INTO roles_bodies (path, shop, body) VALUES (?, ?, ?)')->execute([$path, $data['shop'], $body]);
    $db->prepare('UPDATE calls SET status = 200 WHERE id = ?')->execute([$call]);
    if ($path === '/iam/roles/compare') {
        $mismatch = fake_rid_setting($db, 'roles_mismatch');
        fake_rid_answer(200, ['ok' => true, 'mismatch' => $mismatch !== null ? (array) json_decode($mismatch, true) : []], $nonce, $answer_secret);
        exit;
    }
    $people = [];
    foreach ((array) ($data['people'] ?? []) as $p) {
        $people[] = ['person' => (int) $p['person'], 'role' => 'cashier', 'plus' => [], 'minus' => [], 'exact' => true];
    }
    fake_rid_answer(200, ['ok' => true, 'mapped' => count((array) ($data['permissions'] ?? [])), 'unmapped' => [], 'matched' => count($people), 'people' => $people, 'counts' => $data['counts'] ?? []], $nonce, $answer_secret);
    exit;
}
// the shop file's epoch (§API 4, 5: the admin's ShadowImport::EPOCH), on a copy and on every batch
$epoch = is_array($data) ? ($data['epoch'] ?? null) : null;
if (is_array($data) && (!is_string($epoch) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $epoch) !== 1)) {
    $refuse(422, 'invalid', ['field' => 'epoch']);
}
if (is_string($epoch)) {
    $db->prepare('UPDATE calls SET epoch = ? WHERE id = ?')->execute([$epoch, $call]);
}

if ($path === '/iam/shadow/import') {
    // a shop's copy (§API 4): the counts it says match its list, every seal opens, a new epoch taken whatever its
    // outbox_seq, else stale when older than the changes applied
    if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_string($data['shop'] ?? null) || preg_match('/^[a-z0-9_-]{1,64}$/D', $data['shop']) !== 1) {
        $refuse(422, 'invalid', ['field' => 'shop']);
    }
    if ($data['shop'] === 'demo') {
        $refuse(422, 'demo');
    }
    if (!is_string($data['batch'] ?? null) || preg_match('/^[A-Za-z0-9._:-]{8,80}$/D', $data['batch']) !== 1) {
        $refuse(422, 'invalid', ['field' => 'batch']);
    }
    if (!is_int($data['outbox_seq'] ?? null) || $data['outbox_seq'] < 0 || !is_int($data['exported_at'] ?? null)) {
        $refuse(422, 'invalid', ['field' => 'outbox_seq']);
    }
    if (!is_array($data['people'] ?? null) || !array_is_list($data['people']) || !is_array($data['counts'] ?? null)) {
        $refuse(422, 'invalid', ['field' => 'people']);
    }
    $people = $data['people'];
    $hashes = 0;
    $opened = 0;
    foreach ($people as $i => $p) {
        if (!is_array($p) || !is_int($p['person'] ?? null) || !is_string($p['username'] ?? null)) {
            $refuse(422, 'invalid', ['field' => 'people.' . $i]);
        }
        if (($p['hash_sealed'] ?? null) !== null) {
            $hashes++;
            $bytes = is_string($p['hash_sealed']) && strlen($p['hash_sealed']) <= 1024 ? base64_decode($p['hash_sealed'], true) : false;
            $plain = is_string($bytes) ? @sodium_crypto_box_seal_open($bytes, $intake) : false;
            if (!is_string($plain) || $plain === '') {
                $refuse(422, 'seal', ['field' => 'people.' . $i . '.hash_sealed']);
            }
            $opened += preg_match('/^(\$2y\$|\$argon2|[0-9a-f]{32}$)/', $plain) === 1 ? 1 : 0;
            $plain = '';
        }
    }
    if (($data['counts']['people'] ?? null) !== count($people) || ($data['counts']['hashes'] ?? null) !== $hashes) {
        $refuse(422, 'counts_differ', ['count' => 'people']);
    }
    $shop = $data['shop'];
    $db->exec('BEGIN IMMEDIATE');
    $row = $db->query('SELECT imported, last, epoch FROM shops WHERE slug = ' . $db->quote($shop))->fetch();
    $was = $row === false ? null : $row['epoch'];
    $restarted = $was !== null && $was !== $epoch;
    $last = $row === false ? 0 : (int) $row['last'];
    if (!$restarted && $data['outbox_seq'] < $last) {
        $db->exec('ROLLBACK');
        $refuse(409, 'stale', ['changes_seq' => $last]);
    }
    $last = $restarted ? $data['outbox_seq'] : max($last, $data['outbox_seq']);
    $db->prepare('INSERT INTO shops (slug, imported, last, epoch) VALUES (?, 1, ?, ?) ON CONFLICT (slug) DO UPDATE SET imported = 1, last = excluded.last, epoch = excluded.epoch')->execute([$shop, $last, $epoch]);
    $db->prepare('INSERT INTO imports (shop, batch, epoch, outbox_seq, people, opened, restarted) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$shop, $data['batch'], $epoch, $data['outbox_seq'], count($people), $opened, $restarted ? 1 : 0]);
    $db->prepare('UPDATE calls SET status = 200, changes = ? WHERE id = ?')->execute([count($people), $call]);
    $db->exec('COMMIT');
    fake_rid_answer(200, ['ok' => true, 'shop' => $shop, 'batch' => $data['batch'], 'repeat' => false, 'counts' => ['people' => count($people), 'hashes' => $hashes]], $nonce, $answer_secret);
    exit;
}

// the shop's changes, in order (§API 5)
if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_string($data['shop'] ?? null) || !is_array($data['changes'] ?? null)) {
    $refuse(422, 'invalid', ['field' => 'changes']);
}
$shop = $data['shop'];
$db->exec('BEGIN IMMEDIATE');
$row = $db->query('SELECT imported, last, epoch FROM shops WHERE slug = ' . $db->quote($shop))->fetch();
if ($row === false || (int) $row['imported'] !== 1 || $row['epoch'] === null) {
    $db->exec('ROLLBACK');
    $refuse(409, 'not_imported');
}
if (!hash_equals((string) $row['epoch'], $epoch)) {
    // another epoch than the shop's last copy: a restored shop file, a full re-copy first
    $db->exec('ROLLBACK');
    $refuse(409, 'epoch_changed');
}
$last = (int) $row['last'];
$next = null;
$todo = [];
$repeated = 0;
foreach ($data['changes'] as $i => $change) {
    $seq = $change['seq'] ?? null;
    if (!is_int($seq) || !in_array($change['type'] ?? null, ['made', 'renamed', 'password_set', 'updated', 'deleted'], true) || !is_int($change['person'] ?? null) || !is_int($change['at'] ?? null)) {
        $db->exec('ROLLBACK');
        $refuse(422, 'invalid', ['field' => 'changes.' . $i]);
    }
    if ($next !== null && $seq !== $next) {
        $db->exec('ROLLBACK');
        $refuse(422, 'out_of_order', ['field' => 'changes.' . $i . '.seq']);
    }
    $next = $seq + 1;
    if ($seq <= $last) {
        $repeated++;
        continue;
    }
    if ($todo === [] && $seq !== $last + 1) {
        $db->exec('ROLLBACK');
        $refuse(409, 'gap', ['expected' => $last + 1]);
    }
    $todo[] = $change;
}
if (array_key_exists('outbox_seq', $data) || array_key_exists('fallbacks', $data)) {
    if (!is_int($data['outbox_seq'] ?? null) || $data['outbox_seq'] < 0 || (isset($data['fallbacks']) && !is_array($data['fallbacks']))) {
        $db->exec('ROLLBACK');
        $refuse(422, 'invalid', ['field' => 'outbox_seq']);
    }
    $db->exec('CREATE TABLE IF NOT EXISTS beats (id INTEGER PRIMARY KEY AUTOINCREMENT, shop TEXT, outbox_seq INTEGER, fallbacks TEXT, changes INTEGER, at INTEGER)');
    $db->prepare('INSERT INTO beats (shop, outbox_seq, fallbacks, changes, at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$shop, $data['outbox_seq'], json_encode($data['fallbacks'] ?? null), count($data['changes']), time()]);
}
$applied = $db->prepare('INSERT INTO applied (shop, seq, type, person, sealed, opened) VALUES (?, ?, ?, ?, ?, ?)');
foreach ($todo as $i => $change) {
    $sealed = array_key_exists('hash_sealed', $change) && $change['hash_sealed'] !== null;
    $opened = 0;
    if ($sealed) {
        // opened in memory, checked for a hash's shape, forgotten: never kept or logged
        $bytes = is_string($change['hash_sealed']) && strlen($change['hash_sealed']) <= 1024 ? base64_decode($change['hash_sealed'], true) : false;
        $plain = is_string($bytes) ? @sodium_crypto_box_seal_open($bytes, $intake) : false;
        if (!is_string($plain) || $plain === '') {
            $db->exec('ROLLBACK');
            $refuse(422, 'seal', ['field' => 'changes.' . $i . '.hash_sealed']);
        }
        $opened = preg_match('/^(\$2y\$|\$argon2|[0-9a-f]{32}$)/', $plain) === 1 ? 1 : 0;
        $plain = '';
    }
    $applied->execute([$shop, $change['seq'], $change['type'], $change['person'], $sealed ? 1 : 0, $opened]);
}
if ($todo !== []) {
    $last = (int) $todo[array_key_last($todo)]['seq'];
    $db->prepare('UPDATE shops SET last = ? WHERE slug = ?')->execute([$last, $shop]);
}
$db->prepare('UPDATE calls SET status = ?, changes = ?, first_seq = ? WHERE id = ?')->execute([$mode === 'lost' ? 502 : 200, count($data['changes']), $data['changes'][0]['seq'] ?? null, $call]);
$db->exec('COMMIT');

if ($mode === 'lost') {
    // applied, but the answer never arrives as Radiance ID's
    http_response_code(502);
    echo 'Bad Gateway';
    exit;
}
fake_rid_answer(200, ['ok' => true, 'shop' => $shop, 'acked_through' => $last, 'applied' => count($todo), 'repeated' => $repeated, 'skipped' => 0], $nonce, $answer_secret);
