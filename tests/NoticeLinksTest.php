<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * A notice that says where to go opens that place (#207; owner, 2026-11-01: "dapat yung mga gantong notice rekta may
 * link na daretso eh"; modules/notices/lib/Notice_links): the place stored with the notice (one of the known places
 * only), or for a notice made before, the place its own text names (the receiving and DR its title links to, a page
 * named as the menu names it, in English and Taglish); the board's button for whoever may open it and the reason for
 * whoever may not, never a button that goes nowhere; the notice board's footer draws them. The people test shop has
 * Radiance support (1), an admin (2), a manager (3: items, sales, employees) and a cashier (4: sales).
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/notices/lib/Notice_links.php';
require_once __DIR__ . '/../modules/notices/lib/Notice_store.php';
require_once __DIR__ . '/../modules/notices/lib/Notice_html.php';

final class NoticeLinksTest extends TestCase
{
    private const FILES = ['common', 'module', 'rpos_home', 'radiance', 'notices', 'error', 'rpos_refusal'];

    private Db $db;
    private string $file;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (self::FILES as $file) {
            Lang::load($file);
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('notice_links');
        // Receiving, held by the admin only; an item, and one deleted
        $this->db->insert('modules', ['name_lang_key' => 'module_receivings', 'desc_lang_key' => 'module_receivings_desc', 'sort' => 60, 'module_id' => 'receivings']);
        $this->db->insert('permissions', ['permission_id' => 'receivings', 'module_id' => 'receivings']);
        $this->db->insert('grants', ['permission_id' => 'receivings', 'person_id' => 2, 'menu_group' => 'home']);
        foreach ([[7, 'Biogesic 500mg', 0], [8, 'Gone Syrup', 1]] as [$id, $name, $deleted]) {
            $this->db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => 'MED', 'description' => '', 'cost_price' => 100, 'unit_price' => 200, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => $deleted]);
        }
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    public function testANoticeStoresOneOfTheKnownPlacesOnly(): void
    {
        $this->assertSame(['target_route' => 'phones', 'target_id' => 5], Notice_links::target('phones', 5));
        $this->assertSame(['target_route' => 'phones', 'target_id' => null], Notice_links::target('phones'), 'a page: its record is not needed');
        $this->assertSame(['target_route' => 'receivings/receipt', 'target_id' => 88], Notice_links::target('receivings/receipt', 88));
        foreach ([['reports', 1], ['https://example.com', 1], ['items', null], ['receiving_drafts/show', 0]] as [$route, $id]) {
            try {
                Notice_links::target($route, $id);
                $this->fail($route . ' was taken');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // read back: the stored place wins; a stored route that is not a place is no place (nothing from the file is
        // made a link unchecked), and its text is not read either
        $this->assertSame(['route' => 'phones', 'id' => 5], Notice_links::of(['target_route' => 'phones', 'target_id' => 5, 'message' => 'Office > Time clock']));
        $this->assertSame(['route' => 'items', 'id' => 7], Notice_links::of(['target_route' => 'items', 'target_id' => '7']));
        $this->assertNull(Notice_links::of(['target_route' => 'javascript:alert(1)', 'target_id' => 1, 'message' => 'Office > Phones']));
        $this->assertNull(Notice_links::of(['target_route' => 'items', 'target_id' => null]), 'an item notice without its item');
    }

    public function testANoticeFromBeforeOpensThePlaceItsTextNames(): void
    {
        // the phone notice as modules/api wrote it before #207, in both languages
        foreach (['en-US', 'tl-PH'] as $code) {
            $notice = ['title' => Lang::in($code, 'rpos_phones', 'rpos_phones_notice_title', 'Ana Marie Santos'),
                'message' => Lang::in($code, 'rpos_phones', 'rpos_phones_notice_message', 'Ana Marie Santos', 'samsung SM-S928B'), 'target_route' => null, 'target_id' => null];
            $this->assertSame(['route' => 'phones', 'id' => null], Notice_links::of($notice), $code);
        }
        // the receiving notice's title link (Receivings_rules::notices), the DR's (Draft_store::notify_overdue, escaped)
        $this->assertSame(['route' => 'receivings/receipt', 'id' => 88], Notice_links::of(['title' => '<a href="https://pos.radianceph.com/pgt/public/receivings/receipt/88" target="_blank" rel="noopener noreferrer" data-receiving-id="88">RECV 88 INVENTORY UPDATES</a>', 'message' => '']));
        $this->assertSame(['route' => 'receiving_drafts/show', 'id' => 12], Notice_links::of(['title' => '<a href="http://shop/demo/receiving_drafts/show/12">DR 1068780 (SAMPLE &amp; CO) still waits for approval</a>', 'message' => 'DR 1068780, dated 2026-03-19, is still a draft']));
        // a page the menu's way, as stored escaped by the notice form, any case
        $this->assertSame(['route' => 'timesheet', 'id' => null], Notice_links::of(['title' => 'Your hours', 'message' => 'Check them in <b>office &gt; time clock</b> every Friday.']));
        // nothing named: no place
        $this->assertNull(Notice_links::of(['title' => 'Welcome to POS v3', 'message' => 'Please watch the tutorials for your work (Tutorials on the menu).']));
        $this->assertNull(Notice_links::of(['title' => 'ITEM BIOGESIC INVENTORY UPDATE', 'message' => '7 | <b>BIOGESIC</b> | Current quantity [1.000] | Update quantity [4] | New total quantity [5] on [stock]']));
        $this->assertSame('phones', Notice_links::named()['office > phones']);
        $this->assertSame('phones', Notice_links::named()['opisina > mga phone']);
    }

    public function testTheButtonOpensThePlaceOrSaysWhyNot(): void
    {
        $notices = [
            ['notice_id' => 1, 'title' => 'Phone waiting for approval: Ana', 'message' => '', 'target_route' => 'phones', 'target_id' => 5],
            ['notice_id' => 2, 'title' => 'Phone waiting for approval: Ben', 'message' => 'Ben linked a phone (x). Approve or reject it in Office > Phones.', 'target_route' => null, 'target_id' => null],
            ['notice_id' => 3, 'title' => 'RECV 88 INVENTORY UPDATES', 'message' => '', 'target_route' => 'receivings/receipt', 'target_id' => 88],
            ['notice_id' => 4, 'title' => 'DR 1 still waits for approval', 'message' => '', 'target_route' => 'receiving_drafts/show', 'target_id' => 12],
            ['notice_id' => 5, 'title' => 'ITEM BIOGESIC SRP UPDATE', 'message' => '', 'target_route' => 'items', 'target_id' => 7],
            ['notice_id' => 6, 'title' => 'ITEM GONE SYRUP SRP UPDATE', 'message' => '', 'target_route' => 'items', 'target_id' => 8],
            ['notice_id' => 7, 'title' => 'Thank you, team', 'message' => 'Sales are up.', 'target_route' => null, 'target_id' => null],
        ];
        // the admin opens every place: the phone's person ringed on Phones, the receipt, the DR, the item in Items
        $admin = Notice_links::buttons($this->db, 2, $notices, false);
        $this->assertSame([1, 2, 3, 4, 5, 6], array_keys($admin), 'the memo names no place: no button');
        $this->assertSame(['route' => 'phones', 'url' => BASE_URL . 'phones?focus=5', 'label' => 'Open Office > Phones', 'icon' => 'smartphone', 'denied' => null], $admin[1]);
        $this->assertSame(BASE_URL . 'phones', $admin[2]['url'], 'an older notice: the page');
        $this->assertSame([BASE_URL . 'receivings/receipt/88', 'Open the receiving', 'receipt'], [$admin[3]['url'], $admin[3]['label'], $admin[3]['icon']]);
        $this->assertSame([BASE_URL . 'receiving_drafts/show/12', 'Open the DR', 'file-text'], [$admin[4]['url'], $admin[4]['label'], $admin[4]['icon']]);
        $this->assertSame([BASE_URL . 'items?search=Biogesic%20500mg', 'Open the item', 'tag'], [$admin[5]['url'], $admin[5]['label'], $admin[5]['icon']]);
        $this->assertSame([null, Lang::line('rpos_home_notice_item_gone')], [$admin[6]['url'], $admin[6]['denied']], 'an item deleted since: said, no button');
        // linked to Radiance Store: its receivings are there
        $this->assertSame([null, 'Receivings are now done in Radiance Store.'], [Notice_links::buttons($this->db, 2, $notices, true)[3]['url'], Notice_links::buttons($this->db, 2, $notices, true)[3]['denied']]);

        // the cashier may open none of them: why, in plain words, never a link
        $cashier = Notice_links::buttons($this->db, 4, $notices, false);
        $this->assertSame([null, null, null, null, null, null], array_column($cashier, 'url'));
        $this->assertSame('Only the owner or an admin (the Employees permission) can open Office > Phones.', $cashier[1]['denied']);
        $this->assertSame('Open Office > Phones', $cashier[1]['label']);
        $this->assertStringStartsWith("You don't have access to Receiving. Ask the owner to give it to you: Office > Employees > your name > Permissions.", (string) $cashier[3]['denied']);
        $this->assertSame($cashier[3]['denied'], $cashier[4]['denied'], 'a DR is the Receiving module\'s');
        $this->assertStringStartsWith("You don't have access to Items.", (string) $cashier[5]['denied']);
        $this->assertSame($cashier[5]['denied'], $cashier[6]['denied'], 'who may not open Items is not told what is in it');
        // the manager holds Employees and Items, not Receiving: may give it to themselves
        $manager = Notice_links::buttons($this->db, 3, $notices, false);
        $this->assertSame([BASE_URL . 'phones?focus=5', BASE_URL . 'items?search=Biogesic%20500mg'], [$manager[1]['url'], $manager[5]['url']]);
        $this->assertStringContainsString('You can give it to yourself', (string) $manager[3]['denied']);
        // Radiance support approves no shop's phones (core/Phones::may_approve)
        $this->assertNull(Notice_links::buttons($this->db, 1, $notices, false)[1]['url']);
        $this->assertSame([], Notice_links::buttons($this->db, 2, [$notices[6]], false));

        // in Taglish, the menu's own words
        $reload = new ReflectionProperty(Lang::class, 'loaded');
        Lang::use('tl-PH');
        $reload->setValue(null, []);
        Lang::load('rpos_home');
        try {
            $this->assertSame('Buksan ang Opisina > Mga phone', Notice_links::buttons($this->db, 2, $notices, false)[1]['label']);
            $this->assertSame('Ang may-ari o admin lang (ang permission sa Mga tauhan) ang makakabukas ng Opisina > Mga phone.', Notice_links::buttons($this->db, 4, $notices, false)[1]['denied']);
        } finally {
            Lang::use('en-US');
            $reload->setValue(null, []);
            foreach (self::FILES as $file) {
                Lang::load($file);
            }
        }
    }

    public function testTheBoardDrawsTheButtonWithItsIconOrTheReason(): void
    {
        $notice = ['notice_id' => 9, 'title' => 'Phone waiting for approval: Ana Marie Santos', 'message' => 'Ana Marie Santos linked a phone (samsung SM-S928B). Approve or reject it in Office > Phones.',
            'category' => 'SYSTEM', 'created_at' => '2026-11-01 18:14:00', 'acknowledgeable' => 0, 'isAcknowledged' => 0, 'author_id' => null, 'author_first' => null, 'author_last' => null,
            'rpos_entries' => null, 'rpos_receiving' => null];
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
        $go = ['route' => 'phones', 'url' => BASE_URL . 'phones?focus=5', 'label' => 'Open Office > Phones', 'icon' => 'smartphone', 'denied' => null];
        $html = $render([$notice + ['rpos_go' => $go]]);
        $this->assertStringContainsString('<a class="tw-btn tw-btn-primary tw-btn-sm rpos-nc-go" href="' . BASE_URL . 'phones?focus=5" data-rpos-notice-go="phones"><span class="glyphicon glyphicon-smartphone rpos-icon" aria-hidden="true"></span><span>Open Office &gt; Phones</span></a>', $html, 'its icon first (#179)');
        $this->assertStringContainsString('class="tw-card-footer rpos-nc-foot"', $html);
        $this->assertLessThan(strpos($html, 'rpos-nc-go'), strpos($html, 'November 1, 2026, 6:14 PM'), 'in the footer, after the date');

        $html = $render([$notice + ['rpos_go' => ['url' => null, 'denied' => 'Only the owner or an admin (the Employees permission) can open Office > Phones.'] + $go]]);
        $this->assertStringContainsString('<span class="rpos-nc-go is-denied" role="note" data-rpos-notice-go="phones"><span class="glyphicon glyphicon-lock rpos-icon" aria-hidden="true"></span><span>Only the owner or an admin (the Employees permission) can open Office &gt; Phones.</span></span>', $html);
        $this->assertStringNotContainsString('<a class="tw-btn', $html, 'never a button that goes nowhere');

        // no place (or a view rendered without it): the footer as before
        $this->assertStringNotContainsString('rpos-nc-go', $render([$notice]));
    }
}
