<?php
use PHPUnit\Framework\TestCase;

/*
 * Linked mode (C-076; RadOSPOS hooks/radiance_link.php, Secure_Controller, views/partial/header.php) in modules/guard:
 * while the shop's .env says RADIANCE_LINKED=true, Radiance Store manages the catalogue and the receivings. Every
 * receivings action and the item / item kit writes are refused with RadOSPOS's message and a 403 (JSON for HTMX, AJAX
 * and POST; a page otherwise); Receivings leaves the menu; everything else, selling first, carries on. The banner and
 * the menu were checked on the running dev shop (home page at laptop, tablet and phone widths).
 */
if (!class_exists('Trongate')) {
    require_once __DIR__ . '/../engine/Trongate.php';
}
require_once __DIR__ . '/../modules/guard/Guard.php';

final class LinkedModeTest extends TestCase
{
    private const LINKED = ['RADIANCE_LINKED' => 'true'];

    public static function setUpBeforeClass(): void
    {
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_radiance');
    }

    public function test_linked_only_when_the_env_says_exactly_true(): void
    {
        $this->assertTrue(Guard::linked(self::LINKED));
        foreach ([[], ['RADIANCE_LINKED' => 'TRUE'], ['RADIANCE_LINKED' => '1'], ['RADIANCE_LINKED' => 'false'], ['RADIANCE_LINKED' => '']] as $env) {
            $this->assertFalse(Guard::linked($env), json_encode($env));
            $this->assertNull(Guard::linked_refusal($env, 'receivings', 'index'));
            $this->assertNull(Guard::linked_refusal($env, 'items', 'save'));
        }
    }

    public function test_every_receivings_action_is_refused(): void
    {
        $methods = ['index', 'stock_item_search', 'supplier_search', 'receipt', 'change_mode', 'add', 'edit_item', 'delete_item', 'select_supplier', 'remove_supplier', 'set_comment', 'set_reference', 'set_print_after_sale', 'cancel_receiving', 'complete', 'requisition_complete', 'edit', 'save', 'delete', 'pick_supplier', 'anything'];
        foreach ($methods as $method) {
            $this->assertSame('rpos_radiance_linked_receivings', Guard::linked_refusal(self::LINKED, 'receivings', $method), $method);
        }
        $this->assertSame('rpos_radiance_linked_receivings', Guard::linked_refusal(self::LINKED, 'Receivings', 'INDEX'));
    }

    public function test_every_orders_action_is_refused_as_receivings_are(): void
    {
        // orders to suppliers (modules/orders, #77) are part of receiving: Radiance Store has them while linked
        foreach (['index', 'search', 'show', 'email', 'email_preview', 'cancel', 'low_stock', 'low_stock_rows', 'create', 'anything'] as $method) {
            $this->assertSame('rpos_radiance_linked_receivings', Guard::linked_refusal(self::LINKED, 'orders', $method), $method);
            $this->assertNull(Guard::linked_refusal([], 'orders', $method), $method . ' while not linked');
        }
        foreach (['save_order', 'from_order', 'edit_order', 'unlink_order'] as $method) {
            $this->assertSame('rpos_radiance_linked_receivings', Guard::linked_refusal(self::LINKED, 'receivings', $method), $method);
        }
        $this->assertSame(['orders', 'show'], Guard::clean_route(['pgt', 'Orders.', 'Show?x=1']));
    }

    public function test_the_item_and_kit_writes_are_refused_and_nothing_else(): void
    {
        foreach (['save', 'delete', 'bulk_update', 'save_inventory', 'import_csv_file', 'remove_logo', 'SAVE'] as $method) {
            $this->assertSame('rpos_radiance_linked_products', Guard::linked_refusal(self::LINKED, 'items', $method), $method);
        }
        foreach (['index', 'search', 'export', 'view', 'attributes', 'bulk_edit', 'csv_import', 'generate_csv_file', 'inventory', 'count_details', 'pic', 'pic_thumb'] as $method) {
            $this->assertNull(Guard::linked_refusal(self::LINKED, 'items', $method), $method);
        }
        foreach (['save', 'delete'] as $method) {
            $this->assertSame('rpos_radiance_linked_products', Guard::linked_refusal(self::LINKED, 'item_kits', $method), $method);
        }
        foreach (['index', 'search', 'export', 'view', 'suggest_items', 'suggest_kit_items'] as $method) {
            $this->assertNull(Guard::linked_refusal(self::LINKED, 'item_kits', $method), $method);
        }
        // selling and everything else carry on
        foreach (['sales' => ['index', 'add', 'complete', 'manage', 'save', 'delete'], 'customers' => ['save', 'delete'], 'suppliers' => ['save'], 'taxes' => ['save'], 'giftcards' => ['save'], 'expenses' => ['save'], 'cashups' => ['save'], 'config' => ['save_general'], 'home' => ['index'], 'login' => ['submit'], 'radiance_sync' => ['manifest']] as $module => $methods) {
            foreach ($methods as $method) {
                $this->assertNull(Guard::linked_refusal(self::LINKED, $module, $method), "$module/$method");
            }
        }
    }

    public function test_the_module_is_read_as_core_dispatches_it(): void
    {
        // engine/Core.php lowercases the module and drops everything but a-z 0-9 - _: these all reach Receivings
        foreach (['Receivings', 'receivings.', 'RECEIVINGS%', 'rece!ivings', 'receivings?x=1'] as $segment) {
            [$module] = Guard::clean_route(['pgt', $segment, 'index']);
            $this->assertSame('receivings', $module, $segment);
            $this->assertSame('rpos_radiance_linked_receivings', Guard::linked_refusal(self::LINKED, $module, 'index'));
        }
        $this->assertSame(['items', 'save'], Guard::clean_route(['pgt', 'Items', 'Save?x=1']));
        $this->assertSame(['home', 'index'], Guard::clean_route(['pgt']));
        $this->assertSame(['login', 'index'], Guard::clean_route(['pgt', 'login?next=items']));
    }

    public function test_receivings_leaves_the_menu(): void
    {
        $menu = [['module_id' => 'home'], ['module_id' => 'items'], ['module_id' => 'item_kits'], ['module_id' => 'receivings'], ['module_id' => 'sales']];
        $this->assertSame([['module_id' => 'home'], ['module_id' => 'items'], ['module_id' => 'item_kits'], ['module_id' => 'sales']], Guard::menu_without_locked($menu, self::LINKED));
        $this->assertSame($menu, Guard::menu_without_locked($menu, ['RADIANCE_LINKED' => 'false']));
        $this->assertTrue(Guard::locked_module('receivings', self::LINKED));
        $this->assertFalse(Guard::locked_module('items', self::LINKED), 'Items stays: the list, the stock card and selling need it');
        $this->assertFalse(Guard::locked_module('receivings', []));
    }

    public function test_an_htmx_request_gets_json_and_the_toast(): void
    {
        $response = Guard::linked_response('rpos_radiance_linked_products', ['REQUEST_METHOD' => 'POST', 'HTTP_HX_REQUEST' => 'true']);
        $this->assertSame(403, $response['status']);
        $this->assertSame('{"success":false,"message":"Products are now added and edited in Radiance Store."}', $response['body']);
        $this->assertSame([
            'Content-Type: application/json',
            'HX-Trigger: {"rpos-toast":{"type":"danger","message":"Products are now added and edited in Radiance Store."}}',
            'HX-Reswap: none',
        ], $response['headers']);
        // a GET from HTMX too (receivings' item search)
        $get = Guard::linked_response('rpos_radiance_linked_receivings', ['REQUEST_METHOD' => 'GET', 'HTTP_HX_REQUEST' => 'true']);
        $this->assertSame('{"success":false,"message":"Receivings are now done in Radiance Store."}', $get['body']);
    }

    public function test_ajax_and_post_get_json_as_radospos(): void
    {
        foreach ([['REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], ['REQUEST_METHOD' => 'POST']] as $server) {
            $response = Guard::linked_response('rpos_radiance_linked_receivings', $server);
            $this->assertSame([403, ['Content-Type: application/json'], '{"success":false,"message":"Receivings are now done in Radiance Store."}'], array_values($response), json_encode($server));
        }
    }

    public function test_a_page_otherwise(): void
    {
        $response = Guard::linked_response('rpos_radiance_linked_receivings', ['REQUEST_METHOD' => 'GET']);
        $this->assertSame(403, $response['status']);
        $this->assertSame(['Content-Type: text/html; charset=utf-8'], $response['headers']);
        $this->assertStringContainsString('<title>Managed in Radiance Store</title>', $response['body']);
        $this->assertStringContainsString('<h1 style="font-size:1.25rem">Receivings are now done in Radiance Store.</h1>', $response['body']);
        $this->assertStringContainsString('<p>Selling continues here as usual.</p>', $response['body']);
        $this->assertStringContainsString('<a href="' . htmlspecialchars(rtrim(BASE_URL, '/') . '/sales', ENT_QUOTES) . '">Back to Sales</a>', $response['body']);
    }

    public function test_the_wording_in_both_languages(): void
    {
        $read = static function (string $code): array {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_radiance_lang.php';

            return $lang;
        };
        $en = $read('en-US');
        $tl = $read('tl-PH');
        $this->assertSame(array_keys($en), array_keys($tl), 'same keys, same order');
        $this->assertSame('Receivings are now done in Radiance Store.', $en['rpos_radiance_linked_receivings'], 'RadOSPOS hooks/radiance_link.php');
        $this->assertSame('Products are now added and edited in Radiance Store.', $en['rpos_radiance_linked_products']);
        $this->assertSame('Products and receivings are now managed in Radiance Store. Selling continues here as usual.', $en['rpos_radiance_linked_notice'], 'RadOSPOS views/partial/header.php');
        foreach ($tl as $key => $line) {
            $this->assertNotSame('', $line, $key);
            $this->assertNotSame($en[$key], $line, "$key is translated");
        }
    }

    public function test_the_layout_hides_and_shows_as_radospos(): void
    {
        $templates = (string) file_get_contents(__DIR__ . '/../modules/templates/Templates.php');
        $this->assertStringContainsString("Guard::menu_without_locked(\\Radiance\\Grants::menu_with_home(", $templates);
        $this->assertStringContainsString("\$data['modules'] = Guard::menu_without_locked(\$data['modules'])", $templates, 'the home / office grid too');
        $view = (string) file_get_contents(__DIR__ . '/../modules/templates/views/radiance.php');
        $this->assertMatchesRegularExpression('/if \(!empty\(\$rpos_linked\)\).*tw-alert tw-alert-info tw-text-center radiance-linked-notice.*rpos_radiance_linked_notice/s', $view);
    }
}
