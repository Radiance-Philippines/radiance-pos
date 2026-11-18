<?php
use PHPUnit\Framework\TestCase;

/*
 * Poppins is the font of every POS v3 web screen (#422; owner, 2026-11-19: "Poppins sa buong POS v3"), the Radiance
 * brand font. No view or stylesheet names Source Sans any more, the base token starts with Poppins, and the two page
 * shells load Poppins from Google Fonts.
 */
final class BrandFontTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__);
    }

    public function test_no_view_or_css_names_source_sans(): void
    {
        $found = [];
        foreach (['modules', 'public/css', 'deploy', 'engine', 'ts'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root() . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || preg_match('/\.(php|css|html|ts|js)$/', $f->getFilename()) !== 1 || $f->getSize() > 5_000_000) {
                    continue;
                }
                if (preg_match('/source[\s+_-]*sans/i', (string) file_get_contents($f->getPathname())) === 1) {
                    $found[] = substr($f->getPathname(), strlen($this->root()) + 1);
                }
            }
        }
        $this->assertSame([], $found, 'still names Source Sans');
    }

    public function test_base_font_token_is_poppins(): void
    {
        $css = (string) file_get_contents($this->root() . '/public/css/radiance-base.css');
        $this->assertSame(1, preg_match('/--rpos-font-sans:\s*"Poppins",\s*system-ui/', $css));
    }

    public function test_page_shells_load_poppins(): void
    {
        foreach (['modules/login/views/signin.php', 'modules/templates/views/radiance.php'] as $file) {
            $this->assertStringContainsString('family=Poppins:wght@400;500;600;700&display=swap', (string) file_get_contents($this->root() . '/' . $file), $file);
        }
    }
}
