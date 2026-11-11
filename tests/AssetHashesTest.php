<?php
use PHPUnit\Framework\TestCase;

/*
 * The static files versioned by their content (#330; tools/asset-hashes.php at release, rpos_asset()): an address
 * changes only when the file's content does (never for a new change time: the host's unpack gives every file one), the
 * CSS's own url()s are versioned too, and deploy/assets.htaccess keeps them a year, immutable, for static files only,
 * in the four folders the shops link to and nowhere else (pages, PHP answers and a shop's uploads keep no such rule).
 */
require_once __DIR__ . '/../tools/asset-hashes.php';

final class AssetHashesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-assets-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    /** A release's public/ as the build leaves it; $png the background picture's bytes */
    private function release(string $name, string $png = 'PNG-1', ?int $mtime = null): string
    {
        $public = $this->dir . '/' . $name . '/public';
        $files = [
            'css/app.css' => ".a{background:url('../images/bg.png')}.b{src:url(../fonts/f.ttf) format('truetype')}"
                . ".c{background:url(\"data:image/svg+xml,%3Csvg%3E\")}.d{background:url(https://example.invalid/x.png)}"
                . '.e{background:url(../images/gone.png)}.f{background:url(../images/bg.png?v=old)}.g{background:url(#mask)}',
            'css/lib/plain.css' => '.p{color:red}',
            'js/app.js' => 'console.log(1);',
            'js/lib/leaflet/leaflet.css' => '.l{background-image:url(images/layers.png)}',
            'images/bg.png' => $png,
            'images/sinag/a.webp' => 'WEBP',
            'fonts/f.ttf' => 'TTF',
            'index.php' => '<?php echo 1;',
            'boot.php' => '<?php',
            'build.txt' => 'abc1234 2026-11-12T00:00:00Z',
        ];
        foreach ($files as $path => $text) {
            @mkdir(dirname($public . '/' . $path), 0777, true);
            file_put_contents($public . '/' . $path, $text);
            if ($mtime !== null) {
                touch($public . '/' . $path, $mtime);
            }
        }

        return $public;
    }

    private static function htaccess(): string
    {
        return dirname(__DIR__) . '/deploy/assets.htaccess';
    }

    public function test_the_manifest_lists_every_static_file_by_its_contents_hash(): void
    {
        $public = $this->release('a');
        $manifest = rpos_asset_hashes($public, self::htaccess());
        $this->assertSame(['build.txt', 'css/app.css', 'css/lib/plain.css', 'fonts/f.ttf', 'images/bg.png', 'images/sinag/a.webp', 'js/app.js', 'js/lib/leaflet/leaflet.css'], array_keys($manifest),
            'no PHP file, no dotfile (the .htaccess), not the manifest itself');
        $this->assertSame(substr(hash('sha256', 'PNG-1'), 0, 12), $manifest['images/bg.png']);
        $this->assertSame($manifest, include $public . '/asset-hashes.php');
        $this->assertSame([], glob($public . '/.*.tmp'), 'written whole');

        // the CSS's own url()s: versioned when they name a file here; data:, other hosts, fragments, a missing file and one
        // versioned already are left as they are
        $css = (string) file_get_contents($public . '/css/app.css');
        $this->assertStringContainsString("url('../images/bg.png?v=" . $manifest['images/bg.png'] . "')", $css);
        $this->assertStringContainsString('url(../fonts/f.ttf?v=' . $manifest['fonts/f.ttf'] . ')', $css);
        $this->assertStringContainsString('url("data:image/svg+xml,%3Csvg%3E")', $css);
        $this->assertStringContainsString('url(https://example.invalid/x.png)', $css);
        $this->assertStringContainsString('url(../images/gone.png)', $css);
        $this->assertStringContainsString('url(../images/bg.png?v=old)', $css);
        $this->assertStringContainsString('url(#mask)', $css);
        $this->assertSame(substr(hash('sha256', $css), 0, 12), $manifest['css/app.css'], 'the CSS hashed as written');
        $this->assertSame('.l{background-image:url(images/layers.png)}', file_get_contents($public . '/js/lib/leaflet/leaflet.css'));

        // a second run changes nothing
        $this->assertSame($manifest, rpos_asset_hashes($public, self::htaccess()));
        $this->assertSame($css, file_get_contents($public . '/css/app.css'));
    }

    public function test_an_address_changes_only_when_the_files_content_does(): void
    {
        $a = rpos_asset_hashes($this->release('a', 'PNG-1', 1_700_000_000), self::htaccess());
        // the next release: every file a new change time (the host's unpack), nothing else changed
        $b = rpos_asset_hashes($this->release('b', 'PNG-1', 1_800_000_000), self::htaccess());
        $this->assertSame($a, $b, 'a new change time is no new address');
        // the one after: the background picture changed, so it and the CSS that names it get new addresses; nothing else
        $c = rpos_asset_hashes($this->release('c', 'PNG-2', 1_800_000_000), self::htaccess());
        $this->assertSame(['css/app.css', 'images/bg.png'], array_keys(array_diff_assoc($c, $a)));

        $public = $this->dir . '/a/public/';
        $url = static fn (string $path, array $hashes): string => rpos_asset_url($path, $hashes, $public, 'https://posv3.example/shop/');
        $this->assertSame('https://posv3.example/shop/images/bg.png?v=' . $a['images/bg.png'], $url('images/bg.png', $a));
        $this->assertSame($url('/images/bg.png', $a), $url('images/bg.png', $b), 'the same file in the next release: the same address');
        $this->assertNotSame($url('images/bg.png', $a), $url('images/bg.png', $c));
        $this->assertSame($url('js/app.js', $a), $url('js/app.js', $c));
    }

    public function test_without_a_manifest_the_change_time_as_before(): void
    {
        $public = $this->release('dev', 'PNG-1', 1_750_000_000);
        $this->assertSame('/shop/images/bg.png?v=1750000000', rpos_asset_url('images/bg.png', [], $public . '/', '/shop/'));
        $this->assertSame('/shop/images/none.png', rpos_asset_url('images/none.png', [], $public . '/', '/shop/'), 'no file: no version');
    }

    public function test_the_year_long_rule_is_for_static_files_in_the_linked_folders_only(): void
    {
        $public = $this->release('a');
        rpos_asset_hashes($public, self::htaccess());
        foreach (['css', 'js', 'images', 'fonts'] as $folder) {
            $this->assertFileEquals(self::htaccess(), $public . '/' . $folder . '/.htaccess', $folder);
        }
        $this->assertFileDoesNotExist($public . '/.htaccess', 'not public/ itself');
        $this->assertSame(['css', 'fonts', 'images', 'js'], array_map('basename', array_map('dirname', self::found($this->dir, '.htaccess'))), 'nowhere else');

        $rule = (string) file_get_contents(self::htaccess());
        $this->assertSame(1, preg_match('/<FilesMatch "([^"]+)">/', $rule, $m));
        $this->assertSame(1, substr_count($rule, 'Header '), 'one header');
        $this->assertStringContainsString('Header set Cache-Control "public, max-age=31536000, immutable"', $rule, 'on answers that succeed (not "always": never a 404)');
        $files = '/' . str_replace('/', '\/', $m[1]) . '/';
        foreach (['app.css', 'rpos-sales.js', 'bg.png', 'a.jpg', 'a.jpeg', 'a.webp', 'favicon.svg', 'favicon.ico', 'f.ttf', 'f.woff2', 'benta.mp4', 'benta.en.jpg'] as $static) {
            $this->assertSame(1, preg_match($files, $static), $static . ' is kept a year');
        }
        foreach (['index.php', 'boot.php', 'login', 'not-found.html', 'page.htm', 'state.json', 'build.txt', 'asset-hashes.php', 'x.phtml', 'app.css.php', 'app.js.map', '.htaccess'] as $answer) {
            $this->assertSame(0, preg_match($files, $answer), $answer . ' is not');
        }
        // the shops' own folder and the site root keep no such rule: their pages, PHP answers and uploads/ (a logo, item
        // pictures replaced under the same name) are never made cacheable
        foreach (['deploy/tenant.htaccess', 'deploy/site/htaccess'] as $other) {
            $text = (string) file_get_contents(dirname(__DIR__) . '/' . $other);
            $this->assertStringNotContainsString('immutable', $text, $other);
            $this->assertStringNotContainsString('max-age=31536000, ', $text, $other);
        }
    }

    /** @return list<string> every $name under $dir */
    private static function found(string $dir, string $name): array
    {
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir . '/a', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getFilename() === $name) {
                $out[] = $f->getPathname();
            }
        }
        sort($out);

        return $out;
    }
}
