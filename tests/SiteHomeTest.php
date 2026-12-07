<?php
use PHPUnit\Framework\TestCase;

/*
 * posv3.radianceph.com's home page (deploy/site/index.php; owner, 2026-12-07): the free plan's front door, sign-in to a
 * shop, the apps, and Sinag in today's season with its rays turning, drawn from the paying shops' release. Each case
 * runs the page in its own PHP process (it defines constants and sends a header), from a site root laid out as
 * deploy/site.sh lays it out: index.php beside an _rpos folder, and $HOME/radiance-pos/core/current the release.
 */
final class SiteHomeTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rpos-site-home-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/home/radiance-pos/core', 0777, true);
        mkdir($this->tmp . '/public_html', 0777, true);
        copy(dirname(__DIR__) . '/deploy/site/index.php', $this->tmp . '/public_html/index.php');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    private function render(string $query = ''): string
    {
        $cmd = 'cd ' . escapeshellarg($this->tmp . '/public_html') . ' && HOME=' . escapeshellarg($this->tmp . '/home')
            . ' ' . escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg('$_GET = []; parse_str(' . var_export($query, true) . ', $_GET); require "index.php";') . ' 2>/dev/null';

        return (string) shell_exec($cmd);
    }

    public function testWithTheReleaseSinagIsTheShopsOwnAndTurns(): void
    {
        symlink(dirname(__DIR__), $this->tmp . '/home/radiance-pos/core/current');
        mkdir($this->tmp . '/public_html/_rpos');
        foreach (['css', 'js', 'images'] as $name) {
            symlink(dirname(__DIR__) . '/public/' . $name, $this->tmp . '/public_html/_rpos/' . $name);
        }
        $html = $this->render();
        $this->assertStringContainsString('class="rpos-sinag', $html, 'the layered Sinag');
        $this->assertStringContainsString('class="rpos-sinag-ring"', $html, 'the ray ring');
        $this->assertStringNotContainsString('data-still', $html, 'the ring turns (rpos-sinag-motion.css)');
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/_rpos/css/rpos-sinag-motion\.css#', $html);
        $this->assertMatchesRegularExpression('#<script src="/_rpos/js/rpos-sinag\.js#', $html);
        $this->assertStringContainsString('src="/_rpos/images/sinag/', $html);
        $this->assertStringNotContainsString('class="h-sun"', $html);
    }

    public function testWithoutHomeThePagesPlaceGivesTheAccount(): void
    {
        // as on Hostinger's web PHP: no HOME; the page sits at <home>/domains/<site>/public_html/index.php
        $site = $this->tmp . '/home/domains/posv3.radianceph.com/public_html';
        mkdir($site . '/_rpos', 0777, true);
        foreach (['css', 'js', 'images'] as $name) {
            symlink(dirname(__DIR__) . '/public/' . $name, $site . '/_rpos/' . $name);
        }
        copy(dirname(__DIR__) . '/deploy/site/index.php', $site . '/index.php');
        symlink(dirname(__DIR__), $this->tmp . '/home/radiance-pos/core/current');
        $html = (string) shell_exec('cd ' . escapeshellarg($site) . ' && env -u HOME ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require "index.php";') . ' 2>/dev/null');
        $this->assertStringContainsString('class="rpos-sinag-ring"', $html);
    }

    public function testWithoutTheReleaseTheStillSinagStandsIn(): void
    {
        $html = $this->render();
        $this->assertStringContainsString('<img class="h-sun" src="/sinag-160.webp"', $html);
        $this->assertStringNotContainsString('class="rpos-sinag', $html);
        $this->assertStringContainsString('</html>', $html, 'the page is whole');
    }

    public function testThePageSaysWhatTheFreePlanIsAndWhereToStart(): void
    {
        $html = $this->render();
        $this->assertStringContainsString('href="/signup/"', $html, 'Open your free shop');
        $this->assertStringContainsString('Open your free shop', $html);
        $this->assertStringContainsString('id="sign-in"', $html, 'sign in to an existing shop');
        $this->assertStringContainsString('id="h-shop"', $html);
        foreach (['>1<', '>2<', '>300<', '>500<', 'not an official receipt'] as $limit) {
            $this->assertStringContainsString($limit, $html, 'the free plan: ' . $limit);
        }
        $this->assertStringContainsString('radiance-pos-android/latest.json', $html);
        $this->assertStringContainsString('radiance-pos-windows/latest.json', $html);
        $this->assertStringContainsString('lang="fil"', $html, 'English and Filipino');
        // every button and link-button has a leading icon
        preg_match_all('#<(a|button) class="h-btn[^"]*"[^>]*>(.{0,4})#s', (string) preg_replace('#<script.*?</script>#s', '', $html), $buttons);
        $this->assertNotEmpty($buttons[0]);
        foreach ($buttons[2] as $start) {
            $this->assertStringStartsWith('<svg', $start);
        }
    }

    public function testTheSiteRootServesIt(): void
    {
        $htaccess = (string) file_get_contents(dirname(__DIR__) . '/deploy/site/htaccess');
        $this->assertStringContainsString('DirectoryIndex index.php index.html', $htaccess);
        $site = (string) file_get_contents(dirname(__DIR__) . '/deploy/site.sh');
        $this->assertStringContainsString('for name in css js images; do ln -sfn "$RPOS_HOME/core/current/public/$name" "$root/_rpos/$name"; done', $site);
        $this->assertStringNotContainsString('ln -sfn "$RPOS_HOME/core/current/public" ', $site, 'never public/ itself: its PHP would answer outside a shop');
        $this->assertStringContainsString('$SRC/../../public/images/sinag/sinag-160.webp', $site);
        $this->assertFileExists(dirname(__DIR__) . '/public/images/sinag/sinag-160.webp');
    }
}
