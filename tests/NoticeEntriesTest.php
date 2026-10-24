<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Lang;

/*
 * The notice board's inventory, SRP and receiving cards (#61): the stored text (Item_rules::inventory_notice,
 * srp_notice, Receivings_rules::notices, and OSPOS's own over the years) is read when the board is shown; nothing is
 * changed. A message with any line that is not one of these shapes is shown as before.
 */
require_once __DIR__ . '/../modules/notices/lib/Notice_entries.php';
require_once __DIR__ . '/../modules/items/Item_rules.php';

final class NoticeEntriesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'rpos_home', 'rpos_chat', 'module', 'radiance', 'notices'] as $file) {
            Lang::load($file);
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    public function testAnInventoryUpdateAsRadiancePosWritesIt(): void
    {
        $notice = Item_rules::inventory_notice(1493, 'Silka Soap Papaya & Co 45g', 3000, -1000, 2000, 'Lipa', 'Manual Edit of Quantity');
        $this->assertSame([
            'entries' => [['kind' => 'stock', 'item_id' => 1493, 'name' => 'SILKA SOAP PAPAYA & CO 45G', 'before' => '3', 'change' => '-1', 'after' => '2', 'location' => 'Lipa']],
            'comment' => 'Manual Edit of Quantity',
            'acknowledged_by' => null,
        ], Notice_entries::parse($notice['message']));
        // the inventory dialog names no location, and an empty comment is no comment
        $plain = Item_rules::inventory_notice(7, 'Biogesic', 1500, 1000, 2500, null, '');
        $this->assertSame(['kind' => 'stock', 'item_id' => 7, 'name' => 'BIOGESIC', 'before' => '1.5', 'change' => '1', 'after' => '2.5', 'location' => null], Notice_entries::parse($plain['message'])['entries'][0]);
        $this->assertNull(Notice_entries::parse($plain['message'])['comment']);
        $srp = Item_rules::srp_notice(7, 'Biogesic', '₱5.00', '₱6.50');
        $this->assertSame([['kind' => 'srp', 'item_id' => 7, 'name' => 'BIOGESIC', 'from' => '₱5.00', 'to' => '₱6.50']], Notice_entries::parse($srp['message'])['entries']);
    }

    public function testOsposOwnTextAndAReceiving(): void
    {
        // as OSPOS stored them on the shops (CRLF, the name raw, an old comment on its own line)
        $old = "1493 | <b>AMOXICILLIN 500MG</b> | Current quantity [3.000] | Update quantity [1] | New total quantity [4] on [stock]\r\n\r\nComments: Manual edit of quantity\r\n";
        $this->assertSame(['3', '1', '4', 'stock', 'Manual edit of quantity'], [...array_values(array_intersect_key(Notice_entries::parse($old)['entries'][0], array_flip(['before', 'change', 'after', 'location']))), Notice_entries::parse($old)['comment']]);
        $recv = "12 | <b>BIOGESIC</b> | Received quantity [20] on [Lipa]\n\n13 | <b>NEOZEP</b> | Updated SRP from ₱7.00 to ₱7.50 | Received quantity [5] on [Lipa]\n";
        $this->assertSame([
            ['kind' => 'received', 'item_id' => 12, 'name' => 'BIOGESIC', 'received' => '20', 'location' => 'Lipa'],
            ['kind' => 'received', 'item_id' => 13, 'name' => 'NEOZEP', 'from' => '₱7.00', 'to' => '₱7.50', 'received' => '5', 'location' => 'Lipa'],
        ], Notice_entries::parse($recv)['entries']);
        // acknowledged (Notice_store::acknowledge, and OSPOS before it): who did it, under the lines
        $acked = Notice_entries::parse($recv . "\n\n<b>Acknowledged by:</b> <span class='badge'>Admin, Company</span>");
        $this->assertSame([2, 'Admin, Company'], [count($acked['entries']), $acked['acknowledged_by']]);
        $title = '<a href="https://pos.radianceph.com/pgt/public/receivings/receipt/88" target="_blank" rel="noopener noreferrer" data-receiving-id="88">RECV 88 INVENTORY UPDATES</a>';
        $this->assertSame(['text' => 'RECV 88 INVENTORY UPDATES', 'receiving_id' => 88], Notice_entries::receiving_title($title));
        $this->assertNull(Notice_entries::receiving_title('ITEM BIOGESIC SRP UPDATE'));
    }

    public function testAnythingElseIsShownAsBefore(): void
    {
        $this->assertNull(Notice_entries::parse('<h3>What\'s New?</h3><p>Notice Board</p>'));
        $this->assertNull(Notice_entries::parse("12 | <b>BIOGESIC</b> | Received quantity [20] on [Lipa]\nPlease count again."), 'one unknown line: the whole message as before');
        $this->assertNull(Notice_entries::parse(''));
        $this->assertNull(Notice_entries::parse("12 | <b>X</b> | Received quantity [2] on [A]\n\nComments: odd"), 'a comment only goes with an inventory change');
    }

    public function testTheCardsShowTheItemAndWhatChanged(): void
    {
        AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '2', 'quantity_decimals' => '0', 'thousands_separator' => '1', 'number_locale' => 'en_PH', 'dateformat' => 'm/d/Y']);
        $parsed = Notice_entries::parse("1493 | <b>SILKA &lt;45G&gt;</b> | Current quantity [3.000] | Update quantity [-1] | New total quantity [2] on [Lipa]\n\nComments: <script>x</script>");
        $render = static function (array $parsed, array $items, array $can): string {
            $rpos_parsed = $parsed;
            $notice_items = $items;
            $notice_can = $can;
            ob_start();
            require __DIR__ . '/../modules/home/views/notice_entries.php';

            return (string) ob_get_clean();
        };
        $items = [1493 => ['name' => 'Silka <Soap> 45g', 'item_number' => '4800001', 'unit_price' => 4500, 'stock' => 2000]];
        $html = $render($parsed, $items, ['items' => true]);
        $this->assertStringContainsString('<a class="rpos-nc-row is-stock" href="' . BASE_URL . 'items?search=Silka%20%3CSoap%3E%2045g"', $html);
        $this->assertStringContainsString('<strong class="rpos-nc-name">Silka &lt;Soap&gt; 45g</strong>', $html, 'the item as it is now, escaped');
        $this->assertStringContainsString('4800001 · ₱45.00 · stock 2', $html);
        // every chip the same: a label over the value
        $this->assertStringContainsString('<span class="rpos-nc-chip"><small>Before</small><b>3</b></span>', $html);
        $this->assertStringContainsString('<span class="rpos-nc-chip rpos-nc-delta is-down"><small>Change</small><b>−1</b></span>', $html);
        $this->assertStringContainsString('<span class="rpos-nc-chip is-after"><small>After</small><b>2</b></span>', $html);
        $this->assertMatchesRegularExpression('#<span class="rpos-nc-chip rpos-nc-loc"><small>Location</small><b><svg[^>]*>.*</svg>Lipa</b></span>#s', $html);
        $this->assertStringContainsString('<small>Comment</small>x</p>', $html, 'the comment as text, its tags out');
        $this->assertStringNotContainsString('<script>', $html);
        // no Items: the card does not open; an item gone from Items says so
        $none = $render($parsed, [], ['items' => false]);
        $this->assertStringContainsString('<span class="rpos-nc-row is-stock">', $none);
        $this->assertStringNotContainsString('href=', $none);
        $this->assertStringContainsString('<strong class="rpos-nc-name">SILKA &lt;45G&gt;</strong>', $none, 'the name from the notice');
        $this->assertStringContainsString(Lang::line('rpos_home_notice_item_gone'), $none);
        // a receiving with many lines: five, then the rest behind "Show all"
        $lines = [];
        for ($i = 1; $i <= 8; $i++) {
            $lines[] = "$i | <b>ITEM $i</b> | Received quantity [$i] on [Lipa]";
        }
        $many = $render(Notice_entries::parse(implode("\n\n", $lines)), [], ['items' => true]);
        $this->assertSame(8, substr_count($many, 'class="rpos-nc-row'));
        $this->assertStringContainsString('<summary>' . Lang::line('rpos_home_notice_show_all', '8') . '</summary>', $many);
        $this->assertSame(5, substr_count(explode('<details', $many)[0], 'class="rpos-nc-row'));
    }

    public function testEveryCardNamesWhoMadeIt(): void
    {
        require_once __DIR__ . '/../modules/notices/lib/Notice_html.php';
        require_once __DIR__ . '/../modules/notices/lib/Notice_store.php';
        $notice = ['notice_id' => 9, 'title' => 'ITEM BIOGESIC INVENTORY UPDATE', 'message' => "7 | <b>BIOGESIC</b> | Current quantity [1.000] | Update quantity [4] | New total quantity [5] on [stock]\n\nComments: ",
            'category' => 'UPDATE', 'created_at' => '2026-10-12 07:30:00', 'acknowledgeable' => 0, 'isAcknowledged' => 0, 'author_id' => 14, 'author_first' => 'Maria', 'author_last' => 'Santos'];
        $render = static function (array $notices): string {
            $notice_total = count($notices);
            $notice_offset = 0;
            $notice_shown = count($notices);
            $notice_items = [];
            $notice_can = ['items' => false, 'receivings' => false];
            ob_start();
            require __DIR__ . '/../modules/home/views/notice_cards.php';

            return (string) ob_get_clean();
        };
        $html = $render([$notice + ['rpos_entries' => Notice_entries::parse($notice['message']), 'rpos_receiving' => null]]);
        $this->assertStringContainsString('<span class="rpos-nc-actor" data-rpos-person="14" title="Made by Maria Santos">', $html, 'their card on hover (#73)');
        $this->assertStringContainsString('aria-hidden="true">MS</span><span class="rpos-nc-actor-name">Maria Santos</span>', $html);
        $this->assertStringContainsString('October 12, 2026, 7:30 AM', $html);
        // no author on the notice (or the person is gone): no name, the date as before
        $html = $render([['author_id' => null, 'author_first' => null, 'author_last' => null] + $notice + ['rpos_entries' => null, 'rpos_receiving' => null]]);
        $this->assertStringNotContainsString('rpos-nc-actor', $html);
    }
}
