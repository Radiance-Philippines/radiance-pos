<?php
use PHPUnit\Framework\TestCase;

/*
 * The register's tiles in their own scroll area (#233; owner, 2026-11-07, on his tablet: "hindi scrollable yung tiles",
 * dialog "Oo, sariling scroll ang tiles"): where the sale sits beside the tiles, only the tiles scroll, in a box as tall
 * as the screen allows, so the search box and the sale stay in view; a phone (one column) scrolls the page.
 * public/js/rpos-tiles.js fit(), public/css/rpos-tiles.css.
 */
final class TilesBoxTest extends TestCase
{
    public function test_the_tiles_scroll_in_their_own_box_beside_the_sale(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../public/js/rpos-tiles.js');
        $css = (string) file_get_contents(__DIR__ . '/../public/css/rpos-tiles.css');
        // only where the sale is beside the tiles; else (a phone) no box
        $this->assertStringContainsString("var beside = !!sale && sale.offsetParent !== null && sale.getBoundingClientRect().left >= p.getBoundingClientRect().right - 1;", $js);
        $this->assertStringContainsString("p.classList.remove('is-boxed');", $js);
        // as tall as the screen allows under the search and the tabs, Show more under it, never less than BOX_MIN
        $this->assertStringContainsString('var BOX_MIN = 280;', $js);
        $this->assertStringContainsString('var height = Math.max(BOX_MIN, Math.floor(window.innerHeight - top - under - 16));', $js);
        $this->assertStringContainsString("p.style.setProperty('--rpos-tiles-h', height + 'px');", $js);
        // worked out again when the tiles come, the register is drawn, and the screen turns or changes size
        $this->assertGreaterThanOrEqual(3, substr_count($js, "        fit();\n"), 'after a load, a failed load and every drawn()');
        $this->assertStringContainsString("window.addEventListener('resize', refit);", $js);
        $this->assertStringContainsString("window.addEventListener('orientationchange', refit);", $js);
        $this->assertStringContainsString('window.requestAnimationFrame ? window.requestAnimationFrame(now) : setTimeout(now, 16)', $js, 'called on window, never detached');
        // the box: only the tiles move, the page does not scroll on past its end
        $this->assertMatchesRegularExpression('/#rpos \.rpos-tiles-panel\.is-boxed \.rpos-tiles-body \{[^}]*max-height: var\(--rpos-tiles-h, none\);[^}]*overflow-y: auto; overscroll-behavior-y: contain;/', $css);
        // the cashier PCs' Chrome 99 / 109
        $rules = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        foreach (['color-mix(', '@container', 'overflow: clip'] as $newer) {
            $this->assertStringNotContainsString($newer, $rules, $newer);
        }
    }
}
