<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Display;
use Radiance\Pos\Shop;

/*
 * An order emailed to its supplier (modules/orders/lib/Order_mail, #77): the customer email's sender (Sales_mail) with
 * a capture transport, so nothing is ever sent; the message (to the supplier, from the shop, the order's number, items,
 * quantities, costs, total and note in the receipt email's design); what is recorded on the order (when, to whom, by
 * whom, how many times; open -> sent); the plain refusals (no address, email not set up, received or cancelled); and a
 * local shop's RPOS_MAIL_CAPTURE folder getting a .eml file in place of mail.
 */
require_once __DIR__ . '/OrdersStoreTest.php';
require_once __DIR__ . '/../modules/orders/lib/Order_mail.php';

final class OrdersMailTest extends TestCase
{
    private Db $db;
    private string $file;
    private Order_store $orders;
    /** @var list<array{to: string, subject: string, headers: string, body: string}> */
    private array $captured = [];
    private int $order_id;

    public static function setUpBeforeClass(): void
    {
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_orders_test_shop('orders_mail');
        \Radiance\Lang::use('en-US');
        foreach (['rpos_orders', 'receivings', 'items', 'suppliers', 'common'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->orders = new Order_store($this->db);
        $this->order_id = $this->orders->create(['supplier_id' => 3, 'location_id' => 1, 'employee_id' => 1, 'comment' => "Deliver before Friday\nThank you"], [
            ['item_id' => 1, 'quantity' => 2000, 'receiving_quantity' => 10000, 'cost_price' => 480],
            ['item_id' => 2, 'quantity' => 5000, 'receiving_quantity' => 1000, 'cost_price' => 875],
        ], '2026-10-25 09:00:00');
    }

    protected function tearDown(): void
    {
        rpos_orders_test_drop($this->file);
        unset($GLOBALS['rpos_env']['RPOS_MAIL_CAPTURE']);
    }

    private function sender(string $from = 'shop@pgt.test'): Sales_mail
    {
        return new Sales_mail(['email' => $from, 'company' => 'PGT Pharmacy', 'protocol' => 'smtp', 'smtp_host' => 'smtp.invalid', 'smtp_port' => '25'], function (array $message): bool {
            $this->captured[] = $message;

            return true;
        });
    }

    private function shop(): array
    {
        return ['company' => 'PGT Pharmacy', 'logo' => '', 'address' => "12 Rizal St\nBacolod", 'phone' => '034 123 4567', 'email' => 'shop@pgt.test', 'dateformat' => 'm/d/Y', 'show_location' => false];
    }

    private function display(): Display
    {
        return new Display(new Shop(['currency_symbol' => '₱', 'currency_decimals' => '2', 'quantity_decimals' => '0', 'thousands_separator' => '1']));
    }

    private function deliver(?Sales_mail $sender = null, string $now = '2026-10-25 10:00:00'): array
    {
        return Order_mail::deliver($sender ?? $this->sender(), $this->orders, $this->orders->order($this->order_id), $this->orders->lines($this->order_id), $this->shop(), $this->display(), 1, $now);
    }

    public function test_the_order_is_captured_not_sent_and_recorded(): void
    {
        [$sent, $key, $args] = $this->deliver();
        $number = 'PO ' . $this->order_id;
        $this->assertSame([true, 'rpos_orders_email_sent', [$number, 'orders@unilab.test']], [$sent, $key, $args]);
        $this->assertCount(1, $this->captured, 'handed to the capture transport, nothing sent');
        $mail = $this->captured[0];
        $this->assertSame('orders@unilab.test', $mail['to']);
        $this->assertSame('Order ' . $number . ' from PGT Pharmacy', $mail['subject']);
        $this->assertStringContainsString('From: PGT Pharmacy <shop@pgt.test>', $mail['headers']);
        $this->assertStringContainsString('Content-Type: text/html; charset=UTF-8', $mail['headers']);
        $html = base64_decode(str_replace("\r\n", '', $mail['body']));
        foreach (['Purchase order', $number, 'Hello Juan,', 'PGT Pharmacy would like to order the items below.', 'BIOGESIC', '2 packs × 10 = 20', '₱4.80 each', '₱96.00',
                  'ADVIL', '>5<', '₱43.75', '₱139.75', 'Deliver before Friday<br />', 'Please reply to confirm', '12 Rizal St<br />', 'Sent by PGT Pharmacy · Manager Test', \Radiance\Brand::DEFAULT] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $order = $this->orders->order($this->order_id);
        $this->assertSame(['sent', '2026-10-25 10:00:00', 'orders@unilab.test', 1, 1], [$order['status'], $order['sent_at'], $order['sent_to'], (int) $order['sent_by'], (int) $order['sent_count']]);

        $this->deliver(null, '2026-10-26 08:00:00');
        $order = $this->orders->order($this->order_id);
        $this->assertSame(['sent', '2026-10-26 08:00:00', 2], [$order['status'], $order['sent_at'], (int) $order['sent_count']], 'emailed again: the last time and the count');
    }

    public function test_a_partly_received_order_asks_for_the_rest(): void
    {
        $this->db->insert('receivings', ['receiving_time' => '2026-10-26 08:00:00', 'supplier_id' => 3, 'employee_id' => 1, 'payment_type' => 'Cash', 'comment' => '', 'reference' => null]);
        $this->orders->record_receipt($this->order_id, 1, [['item_id' => 2, 'received' => \Radiance\Pos\Num::int(5)]], '2026-10-26 08:00:00');
        $this->assertSame('partial', $this->orders->order($this->order_id)['status']);
        $this->deliver();
        $html = base64_decode(str_replace("\r\n", '', $this->captured[0]['body']));
        $this->assertStringContainsString('PGT Pharmacy is still waiting for the rest of this order', $html);
        $this->assertStringContainsString('20 still to come', $html);
        $this->assertStringContainsString('Received, thank you', $html);
        $this->assertSame('partial', $this->orders->order($this->order_id)['status'], 'a reminder does not change what came');
    }

    public function test_plain_refusals_send_nothing_and_record_nothing(): void
    {
        $number = 'PO ' . $this->order_id;
        $this->assertSame([false, 'rpos_orders_email_not_set_up', []], $this->deliver($this->sender('not-an-address')), 'the shop has no sender address');
        $this->db->exec("UPDATE {people} SET email = '' WHERE person_id = 3");
        $this->assertSame([false, 'rpos_orders_email_no_address', ['UNILAB INC']], $this->deliver());
        $this->db->exec("UPDATE {people} SET email = 'juan at unilab' WHERE person_id = 3");
        $this->assertSame([false, 'rpos_orders_email_no_address', ['UNILAB INC']], $this->deliver(), 'not an address');
        $this->db->exec("UPDATE {people} SET email = 'orders@unilab.test' WHERE person_id = 3");
        $this->orders->cancel($this->order_id, 1, '2026-10-25 11:00:00');
        $this->assertSame([false, 'rpos_orders_email_not_live', [$number]], $this->deliver());
        $this->assertSame([], $this->captured);
        $order = $this->orders->order($this->order_id);
        $this->assertSame([null, 0], [$order['sent_at'], (int) $order['sent_count']]);
        $this->assertSame('MERCURY has no email address, so this order cannot be emailed.', \Radiance\Lang::line('rpos_orders_email_no_address', 'MERCURY'));
    }

    public function test_a_local_shop_writes_the_mail_to_its_capture_folder(): void
    {
        $dir = sys_get_temp_dir() . '/rpos-orders-mail-' . bin2hex(random_bytes(4));
        $GLOBALS['rpos_env']['RPOS_MAIL_CAPTURE'] = $dir;
        \Radiance\AppConfig::set_all(['email' => 'shop@pgt.test', 'company' => 'PGT Pharmacy', 'protocol' => 'smtp', 'smtp_host' => '', 'smtp_port' => '', 'smtp_pass' => '']);
        try {
            [$sent] = $this->deliver(Sales_mail::from_settings());
            $this->assertTrue($sent, 'smtp is not set up, yet the capture folder takes it: nothing leaves the computer');
            $files = glob($dir . '/*.eml') ?: [];
            $this->assertCount(1, $files);
            [$headers, $body] = explode("\r\n\r\n", (string) file_get_contents($files[0]), 2);
            $this->assertStringContainsString('To: <orders@unilab.test>', $headers);
            $this->assertStringContainsString('BIOGESIC', base64_decode(str_replace("\r\n", '', $body)));
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }
}
