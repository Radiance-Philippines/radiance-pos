<?php
use PHPUnit\Framework\TestCase;

/*
 * Sinag's update notice (#129; owner, 2026-10-27: "the mechanism from store loco saying that theres an update
 * happening", dialog "Full screen, like store-loco"): tools/update-notice.php writes the line's release state at the
 * site root whole, never cached, only for real releases and shop folders; deploy/activate.sh writes "updating" after the
 * closed-shop check and before anything is migrated, gives the screens their grace, and "done" with the line's release
 * however it ends; core/Release names the code's release and where a shop reads the state; her words in both languages,
 * the same keys in the same order, in the owner's terms.
 */
require_once __DIR__ . '/../tools/update-notice.php';

final class UpdateNoticeTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/rpos-update-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        foreach (['state.json', '.htaccess', 'state.json.next', '.htaccess.next'] as $f) {
            @unlink($this->root . '/rpos-update/' . $f);
        }
        @rmdir($this->root . '/rpos-update');
        @rmdir($this->root);
    }

    private function state(): array
    {
        return json_decode((string) file_get_contents($this->root . '/rpos-update/state.json'), true);
    }

    public function test_the_state_is_written_whole_for_the_lines_shops_and_never_cached(): void
    {
        $this->assertNull(rpos_update_notice($this->root, 'updating', '20261028010203-abc1234', ['lmt', 'pgt', 'lmt'], 1761600000));
        $this->assertSame(['v' => 1, 'state' => 'updating', 'release' => '20261028010203-abc1234', 'shops' => ['lmt', 'pgt'], 'at' => 1761600000], $this->state());
        $this->assertSame('0644', substr(sprintf('%o', fileperms($this->root . '/rpos-update/state.json')), -4), 'the web server reads it');
        $htaccess = (string) file_get_contents($this->root . '/rpos-update/.htaccess');
        $this->assertStringContainsString('Header always set Cache-Control "no-store"', $htaccess, 'never kept by the CDN');
        $this->assertNull(rpos_update_notice($this->root, 'done', '20261027083319-b44f014', ['lmt', 'pgt'], 1761600060));
        $this->assertSame(['state' => 'done', 'release' => '20261027083319-b44f014'], array_intersect_key($this->state(), ['state' => 1, 'release' => 1]));
        $this->assertFileDoesNotExist($this->root . '/rpos-update/state.json.next', 'renamed over, not written in place');
        // a .htaccess someone else put there is left alone
        file_put_contents($this->root . '/rpos-update/.htaccess', "# someone else's\n");
        $this->assertNull(rpos_update_notice($this->root, 'done', 'r1', ['lmt'], 1761600120));
        $this->assertSame("# someone else's\n", file_get_contents($this->root . '/rpos-update/.htaccess'));
    }

    public function test_only_a_real_state_release_and_shop_folders(): void
    {
        $this->assertNotNull(rpos_update_notice($this->root . '/nope', 'done', 'r1', ['lmt'], 1));
        $this->assertNotNull(rpos_update_notice($this->root, 'paused', 'r1', ['lmt'], 1));
        $this->assertNotNull(rpos_update_notice($this->root, 'done', 'r1"<script>', ['lmt'], 1));
        $this->assertNotNull(rpos_update_notice($this->root, 'done', 'r1', ['../lmt'], 1));
        $this->assertNotNull(rpos_update_notice($this->root, 'done', 'r1', ['LMT'], 1));
        $this->assertFileDoesNotExist($this->root . '/rpos-update/state.json', 'nothing written on a refusal');
    }

    public function test_activate_says_updating_before_migrating_and_done_however_it_ends(): void
    {
        $sh = (string) file_get_contents(dirname(__DIR__) . '/deploy/activate.sh');
        $gate = strpos($sh, 'every shop on core/$channel is closed');
        $updating = strpos($sh, 'notice updating "$release"');
        $trap = strpos($sh, "trap 'notice done");
        $grace = strpos($sh, 'sleep "${RPOS_UPDATE_GRACE:-20}"');
        $migrate = strpos($sh, 'tools/migrate.php');
        $switch = strpos($sh, 'mv -Tf "$link.next" "$link"');
        foreach (['gate' => $gate, 'updating' => $updating, 'trap' => $trap, 'grace' => $grace, 'migrate' => $migrate, 'switch' => $switch] as $what => $at) {
            $this->assertNotFalse($at, $what);
        }
        $this->assertTrue($gate < $updating && $updating < $trap && $trap < $grace && $grace < $migrate && $migrate < $switch, 'closed-shop check, updating, done on any exit, the grace, then migrate and switch');
        $this->assertStringContainsString('"$RELEASES/$release/tools/update-notice.php" "$root" "$1" "$2" "${notice_shops[@]}"', $sh, "the release's own tool, for the line's shop folders");
        $this->assertStringContainsString('notice done "$(basename "$(readlink "$link"', $sh, 'done names the release the line is on when it ends');
    }

    public function test_the_release_and_where_a_shop_reads_its_state(): void
    {
        $this->assertSame(basename(dirname(__DIR__)), \Radiance\Release::id(), "the code's folder: core/releases/<release> on the host");
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', \Radiance\Release::id());
        $this->assertSame(['url' => '/rpos-update/state.json', 'shop' => 'lmt'], \Radiance\Release::notice_source('https://posv3.radianceph.com/lmt/'));
        $this->assertSame(['url' => '/rpos-update/state.json', 'shop' => 'tutorial2'], \Radiance\Release::notice_source('http://127.0.0.1:8097/tutorial2/'));
        $this->assertSame(['url' => '/pos/rpos-update/state.json', 'shop' => 'pgt'], \Radiance\Release::notice_source('https://example.test/pos/pgt/'));
    }

    public function test_her_words_in_both_languages_in_the_owners_terms(): void
    {
        $pairs = static function (string $code): array {
            $out = [];
            foreach (file(dirname(__DIR__) . '/language/' . $code . '/rpos_update_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
                if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                    $out[] = [$m[1], stripcslashes($m[2])];
                }
            }

            return $out;
        };
        $en = $pairs('en-US');
        $tl = $pairs('tl-PH');
        $this->assertSame(array_column($en, 0), array_column($tl, 0));
        $this->assertSame(['rpos_update_title', 'rpos_update_text', 'rpos_update_hold', 'rpos_update_done_title', 'rpos_update_done_text', 'rpos_update_slow', 'rpos_update_refresh'], array_column($en, 0), 'the words public/js/rpos-update.js says (Templates::update_words)');
        foreach ($tl as [$key, $value]) {
            $this->assertNotSame('', $value, $key);
            foreach (['/\binventor(y|ies)\b/iu', '/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\brows?\b/iu', '/\bkawani\b/iu', '/\bkustomer\b/iu'] as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $value, $key);
            }
        }
    }
}
