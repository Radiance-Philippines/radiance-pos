<?php
use PHPUnit\Framework\TestCase;

/*
 * Every loading state is Sinag, his rays turning at the blueprint's 14°/s (#241; owner, 2026-11-07: "pede ba yung mga
 * loading states si sinag nalang tapos umiikot yung rays???", dialog "Sinag sa gitna ng naglo-load"): the layout carries
 * his two sizes, rpos-motion.js skeleton() returns him, rpos-loading.js dresses the server's placeholders, he shows
 * after 200 ms and never takes a tap, nothing turns faster than 14°/s, and the sign-in page has none of it.
 */
final class LoadingSinagTest extends TestCase
{
    public function test_every_loading_state_is_sinag_at_14_degrees_a_second(): void
    {
        $root = __DIR__ . '/..';
        $layout = (string) file_get_contents($root . '/modules/templates/views/radiance.php');
        $this->assertStringContainsString('<template id="rpos-loading-sinag"><?php $rpos_sinag = [\'size\' => 44', $layout);
        $this->assertStringContainsString('<template id="rpos-loading-sinag-sm"><?php $rpos_sinag = [\'size\' => 22', $layout);
        $this->assertStringContainsString("rpos_asset('css/rpos-loading.css')", $layout);
        $this->assertStringContainsString("rpos_asset('js/rpos-loading.js')", $layout);
        $signin = (string) file_get_contents($root . '/modules/login/views/signin.php');
        $this->assertStringNotContainsString('rpos-loading', $signin, 'nothing moves on the sign-in page');

        $motion = (string) file_get_contents($root . '/public/js/rpos-motion.js');
        $this->assertStringContainsString("var sun = window.rposLoadingSinag ? window.rposLoadingSinag(first === 'suggest') : null;", $motion);
        $css = (string) file_get_contents($root . '/public/css/rpos-loading.css');
        $this->assertStringContainsString('animation: rpos-loading-in 1ms linear 200ms forwards;', $css, 'after 200 ms');
        $this->assertMatchesRegularExpression('/#rpos \.rpos-loading \{[^}]*pointer-events: none;/', $css, 'never takes a tap');
        $this->assertStringContainsString('#rpos .rpos-skeleton-bar, #rpos .rpos-skeleton-box, #rpos .rpos-tile-ghost', $css, 'the grey shapes give way');

        // 14°/s everywhere: Sinag's own turn is 360° in 25.7 s, and no loader speeds it up
        $sinag = (string) file_get_contents($root . '/public/css/rpos-sinag-motion.css');
        $this->assertStringContainsString('animation: rpos-sinag-turn 25.7s linear infinite;', $sinag);
        foreach (['rpos-boost.css', 'rpos-loading.css'] as $file) {
            $this->assertStringNotContainsString('animation-duration', (string) file_get_contents($root . '/public/css/' . $file), $file);
        }
        // Chrome 99 / 109
        $rules = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        foreach ([':has(', 'color-mix(', '@container'] as $newer) {
            $this->assertStringNotContainsString($newer, $rules, $newer);
        }
        $this->assertDoesNotMatchRegularExpression('/[{;\s](translate|rotate|scale)\s*:/', $rules);
    }
}
