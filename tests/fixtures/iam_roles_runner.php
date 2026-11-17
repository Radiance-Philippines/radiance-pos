<?php
/**
 * One Employees save in a PROCESS of its own, as the host runs it (no DB_PREFIX, the shop file's own table names), with the
 * save hook of core/RadianceIdRoles on, against the stand-in Radiance ID (radiance-pos #386, tests/RadianceIdRolesTest.php):
 *   IAM_TEST_CONFIG='{"url":..,"intake":..,"answer":[..],"home":..}' php iam_roles_runner.php <root> <slug> <person> <grant,grant>
 * Saves the person (their grants as given), then runs what the shutdown function would after the answer. Prints
 * "saved <id>", "queued <ids>" and "after"; exits 0 whatever Radiance ID does. Test keys only; never a real shop.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$repo = dirname(__DIR__, 2);
require $repo . '/core/autoload.php';
require $repo . '/modules/db/Db.php';
require $repo . '/modules/people/lib/People_store.php';
require $repo . '/modules/employees/lib/Employee_store.php';
$config = json_decode((string) getenv('IAM_TEST_CONFIG'), true);
\Radiance\RadianceId::use(is_array($config) ? $config : []);
[$root, $slug, $person, $grants] = [$argv[1] ?? '', $argv[2] ?? '', (int) ($argv[3] ?? 0), (string) ($argv[4] ?? '')];
putenv('RPOS_HOME=' . $root);
$file = $root . '/tenants/' . $slug . '/pos.sqlite';
$db = Db::connect('roles_runner', ['driver' => 'sqlite', 'path' => $file]);
\Radiance\RadianceIdOutbox::use_switch(true);
\Radiance\RadianceIdCompare::use_shop($slug);
\Radiance\RadianceIdCompare::use_finisher(static fn (): bool => true);
$grant = [];
foreach (array_filter(explode(',', $grants)) as $id) {
    $grant[$id] = 'home';
}
$row = $db->select('SELECT * FROM {people} WHERE person_id = :p', ['p' => $person])[0];
unset($row['person_id']);
$saved = (new Employee_store($db))->save($person, $row, ['username' => (string) $db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person])], $grant);
echo 'saved ' . $saved . "\n";
echo 'queued ' . implode(',', \Radiance\RadianceIdRoles::pending()) . "\n";
\Radiance\RadianceIdRoles::flush($slug, $file, $root);
echo "after\n";
exit(0);
