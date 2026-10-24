<?php
require_once __DIR__ . '/Order_rules.php';
require_once __DIR__ . '/Order_store.php';
require_once dirname(__DIR__, 2) . '/sales/Sales_mail.php';

use Radiance\Lang;
use Radiance\Pos\Display;
use Radiance\Pos\Num;

/**
 * An order emailed to its supplier (owner, 2026-10-25: "can email suppliers for orders", #77): the mail is
 * views/email_order.php, sent by the customer email's sender (modules/sales/Sales_mail: the shop's own Settings >
 * Email; RPOS_MAIL_CAPTURE on a local shop writes .eml files instead; the tests pass a capture transport, never
 * real mail). Each email is recorded on the order: when, to which address, by whom; an open order becomes sent.
 * Plainly refused, nothing sent: a supplier without a valid email address, a shop whose email is not set up, an
 * order that is received or cancelled.
 */
final class Order_mail
{
    /**
     * What the email shows, from the order (Order_store::order), its lines (Order_store::lines) and the shop
     * @param array{company: string, logo: string, address: string, phone: string, email: string, dateformat: string, show_location: bool} $shop
     */
    public static function data(array $order, array $lines, array $shop, Display $display): array
    {
        $number = Order_rules::number((int) $order['order_id']);
        $supplier = self::supplier_name($order);
        $contact = trim((string) $order['supplier_first_name'] . ' ' . (string) $order['supplier_last_name']);
        $address = trim(implode("\n", array_filter([trim((string) $order['supplier_address']), trim((string) $order['supplier_zip'] . ' ' . (string) $order['supplier_city'])], static fn (string $s): bool => $s !== '')));
        $partial = (string) $order['status'] === 'partial';
        $rows = [];
        foreach ($lines as $line) {
            $cost = Num::scaled((int) $line['cost_price'], 2);
            $sub = array_filter([(string) ($line['item_number'] ?? ''), Lang::line('rpos_orders_each', $display->currency($cost))], static fn (string $s): bool => $s !== '');
            $left = '';
            if ($partial) {
                $still = max(0, (int) $line['ordered'] - (int) $line['received']);
                $left = $still === 0 ? Lang::line('rpos_orders_email_line_received') : Lang::line('rpos_orders_email_line_left', Order_rules::quantity_text($still));
            }
            $rows[] = [
                'name' => (string) ($line['name'] ?? ('#' . $line['item_id'])),
                'sub' => implode(' · ', $sub),
                'quantity' => self::quantity((int) $line['quantity'], (int) $line['receiving_quantity']),
                'total' => $display->currency(Num::scaled(Order_store::total([$line]), 2)),
                'left' => $left,
            ];
        }
        $deliver = array_filter([(string) $shop['company'], trim((string) $shop['address']), $shop['show_location'] ? (string) ($order['location_name'] ?? '') : ''], static fn (string $s): bool => $s !== '');
        $stamp = strtotime((string) $order['created_at']) ?: time();

        return [
            'number' => $number,
            'subject' => Lang::line('rpos_orders_email_subject', $number, (string) $shop['company']),
            'date' => date($shop['dateformat'] ?: 'm/d/Y', $stamp),
            'hello' => Lang::line('rpos_orders_email_hello', $contact !== '' && $contact !== $supplier ? (string) $order['supplier_first_name'] : $supplier),
            'intro' => Lang::line($partial ? 'rpos_orders_email_intro_rest' : 'rpos_orders_email_intro', (string) $shop['company']),
            'supplier_block' => implode("\n", array_filter([$supplier, $contact !== $supplier ? $contact : '', $address], static fn (string $s): bool => $s !== '')),
            'deliver_block' => implode("\n", $deliver),
            'lines' => $rows,
            'total' => $display->currency(Num::scaled(Order_store::total($lines), 2)),
            'note' => trim((string) $order['comment']),
            'confirm' => Lang::line('rpos_orders_email_confirm'),
            'company' => (string) $shop['company'],
            'logo' => (string) $shop['logo'],
            'address' => (string) $shop['address'],
            'phone' => (string) $shop['phone'],
            'email' => (string) $shop['email'],
            'employee' => trim((string) $order['employee_first_name'] . ' ' . (string) $order['employee_last_name']),
        ];
    }

    /** [to, subject, html] */
    public static function compose(array $order, array $lines, array $shop, Display $display): array
    {
        $m = self::data($order, $lines, $shop, $display);

        return [trim((string) ($order['supplier_email'] ?? '')), $m['subject'], self::render($m)];
    }

    public static function render(array $m): string
    {
        ob_start();
        require dirname(__DIR__) . '/views/email_order.php';

        return (string) ob_get_clean();
    }

    /**
     * Send it and record it. The answer is what the person is told: [sent, language key, its arguments]
     * @return array{0: bool, 1: string, 2: list<string>}
     */
    public static function deliver(Sales_mail $sender, Order_store $orders, array $order, array $lines, array $shop, Display $display, int $person_id, string $now): array
    {
        $number = Order_rules::number((int) $order['order_id']);
        if (!Order_rules::is_live((string) $order['status'])) {
            return [false, 'rpos_orders_email_not_live', [$number]];
        }
        [$to, $subject, $html] = self::compose($order, $lines, $shop, $display);
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [false, 'rpos_orders_email_no_address', [self::supplier_name($order)]];
        }
        if (!$sender->configured()) {
            return [false, 'rpos_orders_email_not_set_up', []];
        }
        if (!$sender->send($to, $subject, $html)) {
            return [false, 'rpos_orders_email_failed', [$number, $to]];
        }
        $orders->mark_sent((int) $order['order_id'], $to, $person_id, $now);

        return [true, 'rpos_orders_email_sent', [$number, $to]];
    }

    /** "1 item", "12 items" */
    public static function items_text(int $count): string
    {
        return $count === 1 ? Lang::line('rpos_orders_one_item') : Lang::line('rpos_orders_email_items', (string) $count);
    }

    /** "3 packs × 10 = 30", or "30" when it is bought by the piece */
    public static function quantity(int $quantity, int $pack): string
    {
        if ($pack === 1000 || $pack <= 0) {
            return Order_rules::quantity_text($quantity);
        }

        return Lang::line('rpos_orders_packs', Order_rules::quantity_text($quantity), Order_rules::quantity_text($pack), Order_rules::quantity_text(Order_rules::ordered_units($quantity, $pack)));
    }

    /** The supplier as the shop knows it: the company, else the contact's name */
    public static function supplier_name(array $order): string
    {
        $company = trim((string) ($order['company_name'] ?? ''));

        return $company !== '' ? $company : trim((string) ($order['supplier_first_name'] ?? '') . ' ' . (string) ($order['supplier_last_name'] ?? ''));
    }
}
