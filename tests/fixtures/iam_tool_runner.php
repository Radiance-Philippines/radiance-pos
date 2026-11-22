<?php
/**
 * Runs one of POS v3's Radiance ID tools in a PROCESS of its own, as the host runs it (no DB_PREFIX, the shop file's own table
 * names), against the stand-in Radiance ID: the tests' runner for tools/iam-retire.php and tools/iam-send.php (radiance-pos #366).
 *   IAM_TEST_CONFIG='{"url":..,"intake":..,"answer":[..],"home":..}' php iam_tool_runner.php <retire|retire-new-key|back|send> <root> [<slug>]
 * Prints what the tool prints (counts only) and exits with its code. Test keys only; never a real shop.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$repo = dirname(__DIR__, 2);
require $repo . '/core/autoload.php';
require $repo . '/modules/db/Db.php';
require $repo . '/tools/iam-retire.php';
$config = json_decode((string) getenv('IAM_TEST_CONFIG'), true);
\Radiance\RadianceId::use(is_array($config) ? $config : []);
[$what, $root, $slug] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? ''];
putenv('RPOS_HOME=' . $root);
$code = match ($what) {
    'retire' => rpos_iam_retire($root, $slug, false, STDOUT, STDERR),
    'retire-new-key' => rpos_iam_retire($root, $slug, true, STDOUT, STDERR),
    'back' => rpos_iam_retire_back($root, $slug, STDOUT, STDERR),
    'send' => rpos_iam_send_main(['iam-send.php'], STDOUT, STDERR),
    'pull' => (static function () use ($root, $slug): int {
        $r = rpos_iam_pull_shop($slug, $root . '/tenants/' . $slug . '/pos.sqlite', $root);
        fwrite(STDOUT, $r['line'] . "\n");

        return $r['look'] ? 1 : 0;
    })(),
    // the Flow job posv3.iam.retire (core/Flow/IamRetire) with IAM_JOB_PARAMS: prints {"events": [every NDJSON line], "result": ..}
    'job' => (static function () use ($root): int {
        $events = [];
        $c = new \Radiance\Flow\Context((array) json_decode((string) getenv('IAM_JOB_PARAMS'), true), '', '', time() + 300, static function (array $e) use (&$events): void {
            $events[] = $e;
        }, (string) (json_decode((string) getenv('IAM_JOB_PARAMS'), true)['shop'] ?? ''));
        $result = \Radiance\Flow\Handlers::all($root)['posv3.iam.retire']['run']($c);
        fwrite(STDOUT, json_encode(['events' => $events, 'result' => $result, 'outputs' => $c->outputs()]));

        return 0;
    })(),
    default => 2,
};
exit($code);
