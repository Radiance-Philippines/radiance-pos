<?php
use PHPUnit\Framework\TestCase;

/*
 * Every stylesheet of public/css closes what it opens. Found 2026-10-25 (#100): two merges each dropped the "}" of a
 * phone-only @media block, so every rule after it (Settings' sections, the BIR badge's place, the cash count's
 * "open the drawer first" page) applied on phones only.
 */
final class CssBalanceTest extends TestCase
{
    public function test_every_block_is_closed(): void
    {
        $files = glob(__DIR__ . '/../public/css/*.css') ?: [];
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            // comments and strings may hold braces of their own
            $css = (string) preg_replace(['#/\*.*?\*/#s', '/"(?:[^"\\\\]|\\\\.)*"/', "/'(?:[^'\\\\]|\\\\.)*'/"], '', (string) file_get_contents($file));
            $depth = 0;
            $lowest = 0;
            foreach (str_split($css) as $char) {
                $depth += $char === '{' ? 1 : ($char === '}' ? -1 : 0);
                $lowest = min($lowest, $depth);
            }
            $this->assertSame(0, $lowest, basename($file) . ': a } with nothing open');
            $this->assertSame(0, $depth, basename($file) . ': a block left open');
        }
    }
}
