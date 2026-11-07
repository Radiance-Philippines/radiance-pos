<?php
use PHPUnit\Framework\TestCase;

/*
 * Dark mode's info is sky blue (#229; owner, 2026-11-07, dialog "Blue, gaya ng light mode"): an info alert, an info toast
 * and Sinag's "Watch how to use" row are blue as in light mode, so they never read as a warning (orange); the primary,
 * buttons and links stay amber (dbe54f2, "Amber, like Sinag"). public/css/rpos-dark.css, loaded after every other sheet.
 */
final class DarkInfoTest extends TestCase
{
    private const CSS = __DIR__ . '/../public/css/rpos-dark.css';

    /** @return array<string, string> the custom properties #rpos[data-mode=dark] sets, the last one of each name */
    private static function dark_vars(string $css): array
    {
        preg_match_all('/#rpos\[data-mode=dark\]\s*\{([^}]*)\}/', $css, $blocks);
        $vars = [];
        foreach ($blocks[1] as $block) {
            preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;]+);/', $block, $m, PREG_SET_ORDER);
            foreach ($m as [, $name, $value]) {
                $vars[$name] = trim($value);
            }
        }

        return $vars;
    }

    public function test_info_is_sky_blue_and_warnings_and_the_primary_keep_their_colours(): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::CSS));
        $vars = self::dark_vars($css);
        // info: sky (Tailwind's sky-500 wash, sky-400 line, sky-200 text)
        $this->assertSame('rgba(14, 165, 233, .12)', $vars['--r-info-wash']);
        $this->assertSame('rgba(56, 189, 248, .35)', $vars['--r-info-line']);
        $this->assertSame('#bae6fd', $vars['--r-info-ink']);
        $this->assertSame('var(--r-info-wash)', $vars['--rpos-alert-info-bg']);
        $this->assertSame('var(--r-info-line)', $vars['--rpos-alert-info-border']);
        $this->assertSame('var(--r-info-ink)', $vars['--rpos-alert-info-text']);
        // a warning stays orange, the primary amber
        $this->assertSame('rgba(249, 115, 22, .12)', $vars['--r-warning-wash']);
        $this->assertSame('#fbbf24', $vars['--r-brand']);
        $this->assertSame('rgba(245, 158, 11, .12)', $vars['--r-brand-wash']);
        $this->assertSame('#f59e0b', $vars['--rpos-primary']);
        // the info toast and Sinag's offer row take the info colours, not the brand's
        $this->assertStringContainsString('#rpos[data-mode=dark] .rpos-toast-info { --rpos-toast-ink: var(--r-info-ink); --rpos-toast-wash: var(--r-info-wash); --rpos-toast-line: var(--r-info-line); }', $css);
        $this->assertStringContainsString('#rpos[data-mode=dark] .rpos-tutorials-offer { background: var(--r-info-wash); border-bottom-color: var(--r-info-line); }', $css);
        $this->assertStringContainsString('#rpos[data-mode=dark] .rpos-tutorials-offer.is-card { border-color: var(--r-info-line); }', $css);
        // light mode is untouched: info is the brand's blue there (radiance-base.css)
        $base = (string) file_get_contents(__DIR__ . '/../public/css/radiance-base.css');
        $this->assertStringContainsString('--rpos-alert-info-bg:var(--r-brand-wash)', $base);
        // what the cashier PCs' Chrome 99 / 109 lack
        foreach (['color-mix(', 'oklch(', ':has(', '@container'] as $newer) {
            $this->assertStringNotContainsString($newer, $css, $newer);
        }
    }
}
