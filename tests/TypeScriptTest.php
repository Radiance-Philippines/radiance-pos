<?php
use PHPUnit\Framework\TestCase;

/*
 * The browser code is TypeScript (#291): ts/rpos*.ts, built into public/js/rpos*.js by tools/build-js.sh (the release
 * minifies it). Every script a page loads has its source; the build is there and not older than it; the sources stay
 * as strict as they were made (no any, nothing suppressed, only erasable syntax); the tools stay pinned.
 */
final class TypeScriptTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__);
    }

    /** @return list<string> the scripts' names (rpos-sales, rpos...) */
    private static function sources(): array
    {
        $names = array_map(static fn (string $f): string => basename($f, '.ts'), glob(self::root() . '/ts/rpos*.ts') ?: []);
        sort($names);

        return $names;
    }

    public function test_every_script_a_page_loads_has_its_source(): void
    {
        $sources = self::sources();
        $this->assertGreaterThanOrEqual(45, count($sources));
        $loaded = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::root() . '/modules', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() === 'php' && preg_match_all("#js/(rpos[a-z-]*)\.js#", (string) file_get_contents($file->getPathname()), $m)) {
                foreach ($m[1] as $name) {
                    $loaded[$name] = $file->getPathname();
                }
            }
        }
        $this->assertNotEmpty($loaded);
        foreach ($loaded as $name => $where) {
            $this->assertContains($name, $sources, "$where loads js/$name.js: its source is ts/$name.ts");
        }
    }

    public function test_the_build_is_there_and_not_older_than_its_source(): void
    {
        foreach (self::sources() as $name) {
            $js = self::root() . '/public/js/' . $name . '.js';
            $this->assertFileExists($js, "public/js/$name.js is built from ts/$name.ts: run tools/build-js.sh");
            $this->assertGreaterThanOrEqual(filemtime(self::root() . '/ts/' . $name . '.ts'), filemtime($js), "public/js/$name.js is older than ts/$name.ts: run tools/build-js.sh");
        }
        $this->assertStringContainsString("\n/public/js/rpos*.js\n", (string) file_get_contents(self::root() . '/.gitignore'), 'the build is not committed');
    }

    public function test_the_sources_stay_strict(): void
    {
        $config = (string) file_get_contents(self::root() . '/tsconfig.json');
        $options = json_decode((string) preg_replace('#^\s*//.*$#m', '', $config), true)['compilerOptions'] ?? [];
        $this->assertTrue($options['strict'] ?? false);
        $this->assertTrue($options['erasableSyntaxOnly'] ?? false, 'esbuild only strips types: what ships is the code as written');
        $this->assertTrue($options['noEmit'] ?? false, 'tsc only checks; esbuild builds');
        $this->assertSame('force', $options['moduleDetection'] ?? null, 'each script its own scope, as the page loads it');
        $files = array_merge(glob(self::root() . '/ts/*.ts') ?: [], glob(self::root() . '/ts/types/*.ts') ?: []);
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            // the comments say "any" in English; the code may not
            $code = (string) preg_replace(['#/\*.*?\*/#s', '#(?<![:"\'])//[^\n]*#'], '', $text);
            $name = basename($file);
            $this->assertDoesNotMatchRegularExpression('#@ts-(ignore|expect-error|nocheck)#', $text, $name);
            $this->assertDoesNotMatchRegularExpression('#(:\s*any\b|\bas\s+any\b|<any>|\bany\[\])#', $code, "$name: no any");
        }
    }

    public function test_the_tools_stay_pinned(): void
    {
        $package = json_decode((string) file_get_contents(self::root() . '/package.json'), true);
        $this->assertTrue($package['private'] ?? false);
        foreach ($package['devDependencies'] as $name => $version) {
            $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version, "$name: an exact version");
        }
        $lock = json_decode((string) file_get_contents(self::root() . '/package-lock.json'), true);
        foreach (['typescript', 'esbuild', 'htmx.org', 'qrcode-generator', '@types/leaflet'] as $name) {
            $this->assertSame($package['devDependencies'][$name], $lock['packages']['node_modules/' . $name]['version'] ?? null, $name);
        }
        $build = (string) file_get_contents(self::root() . '/tools/build-js.sh');
        $this->assertStringContainsString('--target=chrome99', $build, 'the cashier PCs\' Chrome 99 to 109');
        $deploy = (string) file_get_contents(self::root() . '/.github/workflows/deploy.yml');
        $this->assertStringContainsString('OUT="$out/public/js" MINIFY=1 tools/build-js.sh', $deploy);
        $this->assertStringContainsString('tools/build-js.sh --check', (string) file_get_contents(self::root() . '/.github/workflows/ci.yml'));
    }
}
