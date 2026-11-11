<?php
use PHPUnit\Framework\TestCase;

/*
 * A shop's sessions (#330 LOW-6): public/boot.php keeps a sign-in 2 hours (session.gc_maxlifetime 7200) and clears
 * the old session files 1 request in 100 (gc_probability 1, gc_divisor 100), not the host's 1 in 1000, in the shop's
 * own sessions folder. Read from the real boot.php, run as a shop's request would run it.
 */
final class SessionGcTest extends TestCase
{
    public function test_boot_sets_the_session_lifetime_and_clears_old_files_1_in_100(): void
    {
        $dir = sys_get_temp_dir() . '/rpos-session-gc-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/.env', "BASE_URL=http://127.0.0.1/gc/\nENV=local\nDB_DRIVER=sqlite\n");
        $script = $dir . '/request.php';
        // boot.php goes on into the app (which stops here: no shop file); the settings are read as it ends
        file_put_contents($script, "<?php\ndefine('RPOS_TENANT', 'gc');\ndefine('RPOS_TENANT_DIR', " . var_export($dir, true) . ");\n"
            . 'register_shutdown_function(static function (): void { while (ob_get_level() > 0) { ob_end_clean(); } echo "\nRPOS-SESSION ", json_encode(['
            . '"probability" => ini_get("session.gc_probability"), "divisor" => ini_get("session.gc_divisor"), "lifetime" => ini_get("session.gc_maxlifetime"),'
            . ' "path" => session_save_path(), "name" => session_name()]), "\n"; });' . "\n"
            . 'require ' . var_export(dirname(__DIR__) . '/public/boot.php', true) . ";\n");
        // the host's own setting, as the shop's PHP starts
        exec(escapeshellarg(PHP_BINARY) . ' -d session.gc_probability=1 -d session.gc_divisor=1000 ' . escapeshellarg($script) . ' 2>&1', $out);
        exec('rm -rf ' . escapeshellarg($dir));
        $lines = array_values(preg_grep('/^RPOS-SESSION /', $out) ?: []);
        $this->assertNotSame([], $lines, implode("\n", $out));
        $this->assertSame(['probability' => '1', 'divisor' => '100', 'lifetime' => '7200', 'path' => $dir . '/sessions', 'name' => 'rpos_gc'],
            json_decode(substr((string) end($lines), strlen('RPOS-SESSION ')), true));
    }
}
