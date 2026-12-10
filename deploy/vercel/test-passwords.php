<?php
declare(strict_types=1);

/*
 * The testing container (Dockerfile.vercel): every sign-in of the test shop on RPOS_TEST_PASSWORD, nobody asked for a
 * new password at the first sign-in; Radiance support (no password, core/Support) and the access keys' people keep
 * theirs. A shop other than "test" gets its own company name, so the two shops are told apart at a glance. Prints the
 * usernames that sign in, for the testers (the deployment's log).
 *   php deploy/vercel/test-passwords.php <pos.sqlite> [shop]
 */
$file = $argv[1] ?? '';
$shop = $argv[2] ?? 'test';
$password = (string) getenv('RPOS_TEST_PASSWORD');
if ($file === '' || !is_file($file) || $password === '') {
    fwrite(STDERR, "usage: RPOS_TEST_PASSWORD=... php deploy/vercel/test-passwords.php <pos.sqlite>\n");
    exit(2);
}
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA busy_timeout = 5000');
$where = "deleted = 0 AND lower(username) <> 'super' AND username NOT LIKE '~access-key:%'";
$db->beginTransaction();
$db->prepare("UPDATE employees SET password = ?, hash_version = 2 WHERE $where")->execute([password_hash($password, PASSWORD_BCRYPT)]);
$has_auth = (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rpos_person_auth'")->fetchColumn() === 1;
if ($has_auth) {
    $db->exec('UPDATE rpos_person_auth SET new_password_due = NULL');
}
if ($shop !== 'test') {
    $db->prepare("UPDATE app_config SET value = value || ' (' || ? || ')' WHERE key = 'company'")->execute([$shop]);
}
$db->commit();
$names = $db->query("SELECT username FROM employees WHERE $where ORDER BY person_id")->fetchAll(PDO::FETCH_COLUMN);
echo 'radiance-pos test: ' . $shop . ': sign-ins on RPOS_TEST_PASSWORD: ' . implode(', ', $names) . "\n";
