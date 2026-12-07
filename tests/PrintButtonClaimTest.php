<?php
use PHPUnit\Framework\TestCase;

/*
 * `data-print` marks a Print button: ts/rpos-sales.ts and ts/rpos-receivings.ts print the page on any click inside
 * closest('[data-print]'). A label or setting must never be named data-print, or every click inside that element prints
 * the page (2026-12-07: the chat panel on the Register carried data-print="Print" as a label, so opening a branch chat
 * or a direct message printed the Register). Labels use another name (the chat's is data-print-label).
 */
final class PrintButtonClaimTest extends TestCase
{
    public function test_only_print_buttons_carry_data_print(): void
    {
        $root = dirname(__DIR__);
        $found = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/modules', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $path = (string) $f;
            if (!str_ends_with($path, '.php') || !str_contains($path, '/views/')) {
                continue;
            }
            // PHP blocks out first: their closing tag would end an HTML tag early for the pattern below
            $text = (string) preg_replace('/<\?(php|=).*?\?>/s', 'x', (string) file_get_contents($path));
            // data-print as a whole attribute name (not data-print-after-sale and the like)
            if (preg_match_all('/<(\w+)\b[^>]*\sdata-print(?![\w-])[^>]*>/', $text, $m)) {
                foreach ($m[0] as $i => $tag) {
                    if (!in_array($m[1][$i], ['a', 'button'], true)) {
                        $found[] = substr($path, strlen($root) + 1) . ': <' . $m[1][$i] . '>';
                    }
                }
            }
        }
        $this->assertSame([], $found, 'data-print on something that is not a Print button');
    }

    public function test_the_chat_reads_its_print_label_from_data_print_label(): void
    {
        $root = dirname(__DIR__);
        $view = (string) file_get_contents($root . '/modules/chat/views/chat.php');
        $this->assertStringContainsString('data-print-label="', $view);
        $this->assertDoesNotMatchRegularExpression('/\sdata-print=/', $view);
        $this->assertStringContainsString("getAttribute('data-print-label')", (string) file_get_contents($root . '/ts/rpos-chat.ts'));
    }
}
