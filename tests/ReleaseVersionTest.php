<?php
use PHPUnit\Framework\TestCase;
use Radiance\Release;

/*
 * The release version (radiance-flow#32; owner, 2026-11-18: "wala ba tayong versioning?"): VERSION in the release tree's
 * root first, else the third field of public/build.txt, else none; the footer reads "Radiance POS · V3 · <version>" with
 * one and exactly what it read before without.
 */
final class ReleaseVersionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-release-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/public', 0777, true);
        Release::from($this->dir);
    }

    protected function tearDown(): void
    {
        Release::from(null);
        foreach ([$this->dir . '/VERSION', $this->dir . '/public/build.txt'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        rmdir($this->dir . '/public');
        rmdir($this->dir);
    }

    private function footer(): string
    {
        if (!defined('RPOS_VERSION')) {
            define('RPOS_VERSION', '3.0.0');
        }
        ob_start();
        try {
            require __DIR__ . '/../modules/templates/views/footer.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        preg_match('/<p class="radiance-footer-text"><strong>(.*?)<\/strong>/s', $html, $m);

        return html_entity_decode(strip_tags($m[1] ?? ''), ENT_QUOTES, 'UTF-8');
    }

    public function testVersionFileOnly(): void
    {
        file_put_contents($this->dir . '/VERSION', "2026.11.18.4\n");
        $this->assertSame('2026.11.18.4', Release::version());
        $this->assertSame('', Release::build());
        $this->assertSame(' (version 2026.11.18.4)', Release::note());
    }

    public function testBuildTxtThreeFields(): void
    {
        file_put_contents($this->dir . '/public/build.txt', "b82a941 2026-11-18T09:00:00Z 2026.11.18.1\n");
        $this->assertSame('2026.11.18.1', Release::version());
        $this->assertSame('b82a941 2026-11-18T09:00:00Z', Release::build());
        $this->assertSame(' (release b82a941 2026-11-18T09:00:00Z, version 2026.11.18.1)', Release::note());
    }

    public function testVersionFileWinsOverBuildTxt(): void
    {
        file_put_contents($this->dir . '/VERSION', "2026.11.18.5\n");
        file_put_contents($this->dir . '/public/build.txt', "b82a941 2026-11-18T09:00:00Z 2026.11.18.1\n");
        $this->assertSame('2026.11.18.5', Release::version());
    }

    public function testBuildTxtTwoFieldsIsNoVersion(): void
    {
        file_put_contents($this->dir . '/public/build.txt', "b82a941 2026-10-22T09:00:00Z\n");
        $this->assertNull(Release::version());
        $this->assertSame(' (release b82a941 2026-10-22T09:00:00Z)', Release::note());
    }

    public function testNeitherIsNoVersionAndNeverThrows(): void
    {
        $this->assertNull(Release::version());
        $this->assertSame('', Release::build());
        $this->assertSame('', Release::note());
        Release::from($this->dir . '/missing');
        $this->assertNull(Release::version());
    }

    public function testJunkIsNoVersion(): void
    {
        file_put_contents($this->dir . '/VERSION', "<script>alert(1)</script>\n");
        $this->assertNull(Release::version());
    }

    public function testFooterWithAndWithoutAVersion(): void
    {
        $plain = $this->footer();
        $this->assertSame('© ' . date('Y') . ' · Radiance POS · V3', $plain);

        file_put_contents($this->dir . '/VERSION', "2026.11.18.1\n");
        Release::from($this->dir);
        $this->assertSame('© ' . date('Y') . ' · Radiance POS · V3 · 2026.11.18.1', $this->footer());
    }
}
