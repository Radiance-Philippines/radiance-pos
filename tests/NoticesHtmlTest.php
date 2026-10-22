<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/notices/lib/Notice_html.php: notices as safe HTML, ported from RadOSPOS helpers/radiance_html_helper.php
 * (release 850e450, C-112). The expected values were produced by RadOSPOS's own helper on PHP 8.4; on the pgt copy
 * all 1,934 stored titles and messages also came out byte for byte the same (2026-10-22).
 */
require_once __DIR__ . '/../modules/notices/lib/Notice_html.php';

final class NoticesHtmlTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function radospos(): array
    {
        return [
            'formatting kept' => ['<b>Radiance POS:</b> Update Version 3.4.3', '<b>Radiance POS:</b> Update Version 3.4.3'],
            'script shown as text' => ['<script>alert(1)</script>', '&lt;script&gt;alert(1)&lt;/script&gt;'],
            'img shown as text' => ['<img src=x onerror=alert(1)>', '&lt;img src=x onerror=alert(1)&gt;'],
            'javascript link loses its href' => ['<a href="javascript:alert(1)">x</a>', '<a>x</a>'],
            'receiving link rebuilt' => [
                '<a href="https://shop.test/receivings/receipt/12" target="_self" data-receiving-id="12" onclick="x()">RECV 12</a> INVENTORY UPDATES',
                '<a href="https://shop.test/receivings/receipt/12" target="_blank" rel="noopener noreferrer" data-receiving-id="12">RECV 12</a> INVENTORY UPDATES',
            ],
            'mailto in single quotes' => ["<a href='mailto:support@radianceph.com'>mail</a>", '<a href="mailto:support@radianceph.com">mail</a>'],
            'a path without quotes' => ['<a href=/rel/public/x>path</a>', '<a href="/rel/public/x" target="_blank" rel="noopener noreferrer">path</a>'],
            'the acknowledgement badge' => ["<b>Acknowledged by:</b> <span class='badge'>Juan, Cruz</span>", '<b>Acknowledged by:</b> <span class="badge">Juan, Cruz</span>'],
            'other span attributes dropped' => ['<span class="badge evil" style="x">y</span>', '<span>y</span>'],
            'open tags closed' => ['<b>open <i>nested</b> after', '<b>open <i>nested</i></b> after'],
            'stray close dropped' => ['</p>stray close', 'stray close'],
            'entities as RadOSPOS' => ['a < b and c > d &amp; &lt;b&gt; &#128240;', 'a &lt; b and c &gt; d &amp; <b> &#128240;</b>'],
            'void tags' => ['<br/><br><hr /><BR>', '<br><br><hr><br>'],
            'lists' => ['<h3 class="x">T</h3><ul><li>one<li>two</ul>', '<h3>T</h3><ul><li>one<li>two</li></li></ul>'],
            'a space in the href' => ['<a href="https://x.test/a b">sp</a>', '<a>sp</a>'],
            'a quote in the href' => ['<a href="https://x.test/\'q">q</a>', '<a>q</a>'],
            'unknown tag as text' => ['<p onmouseover="x">p</p><div>div</div>', '<p>p</p>&lt;div&gt;div&lt;/div&gt;'],
            'line breaks untouched' => ["line1\r\nline2", "line1\r\nline2"],
            'empty' => ['', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('radospos')]
    public function testSameAsRadospos(string $input, string $expected): void
    {
        $this->assertSame($expected, Notice_html::html($input));
    }

    public function testNothingExecutableSurvives(): void
    {
        $nasty = '<a href="https://ok.test" onclick="steal()">x</a><svg onload=1><iframe src=//x></iframe><a href=" javascript:x">y</a><p style="background:url(x)">z</p>';
        $safe = Notice_html::html($nasty);
        preg_match_all('/<[^>]+>/', $safe, $tags);
        $this->assertNotEmpty($tags[0]);
        foreach ($tags[0] as $tag) {
            // the real tags (everything else is escaped text): allowlisted, no event handler, no style, no script URL
            $this->assertMatchesRegularExpression('#^</?(a|p)( href="https://ok\.test" target="_blank" rel="noopener noreferrer")?>$#', $tag);
        }
    }

    public function testPlainText(): void
    {
        $this->assertSame('RECV 12 INVENTORY UPDATES', Notice_html::text('<a href="x" data-receiving-id="12">RECV 12</a> INVENTORY UPDATES'));
        $this->assertSame('Radiance POS: Update & more', Notice_html::text('<b>Radiance POS:</b> Update &amp; more'));
    }
}
