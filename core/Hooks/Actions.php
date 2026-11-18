<?php
namespace Radiance\Hooks;

use Radiance\Activity;
use Radiance\Pos\Cart;
use Radiance\Pos\Line;
use Radiance\Pos\Num;
use Radiance\Pos\SaveRows;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;

/**
 * What a webhook does with a payload (#382, phase 1: the generic hook). The owner picks ONE action per hook and maps the
 * payload's fields to it with dotted paths (core/Hooks/Path):
 *
 *   order        a held sale for the counter. Lines come from a list in the payload (items), each with an item (its
 *                item number or id) and a quantity; the price is always the shop's own (a price in the payload is ignored, the
 *                shop's normal rules apply when the cashier resumes it). It is saved exactly as the register's On hold
 *                saves one: sale_status suspended, sale_type POS, no payment, no taxes, no stock moved, no number. NOTHING
 *                BECOMES A SALE BY ITSELF: a cashier resumes it from the register's On hold list and rings it up, and the
 *                BIR receipt is issued then (a plain hold is its cashier's own, #218: it is held for assign_to, else for
 *                whoever made the hook, and the owner and admins, who see every hold, can clear it).
 *   notice       a MEMO notice to every employee of the shop (title, message).
 *   payment_ref  a note on a sale found by a mapped reference (its POS number, sale id or invoice number): the provider's
 *                payment reference, amount and name, written to the activity log against the sale. The sale itself is
 *                never touched (a completed sale is locked, #97).
 *
 * run() answers ['ok' => bool, 'result' => the words for the deliveries list, 'ref' => 'sale:12' | 'notice:5' | ...]. A
 * payload that cannot be mapped is not ok, with the reason, and nothing is written. With $dry nothing is written either way:
 * the answer says what would be done (the form's "Test mapping").
 */
final class Actions
{
    public const ORDER = 'order';
    public const NOTICE = 'notice';
    public const PAYMENT_REF = 'payment_ref';
    public const ALL = [self::ORDER, self::NOTICE, self::PAYMENT_REF];

    /** The mapping keys of each action: key => [required, is a path (else a plain value)] */
    public const FIELDS = [
        self::ORDER => ['items' => [true, true], 'item' => [true, true], 'qty' => [false, true], 'reference' => [false, true], 'customer' => [false, true], 'note' => [false, true], 'assign_to' => [false, false]],
        self::NOTICE => ['title' => [true, true], 'message' => [true, true]],
        self::PAYMENT_REF => ['sale' => [true, true], 'reference' => [true, true], 'amount' => [false, true], 'provider' => [false, true], 'note' => [false, true]],
    ];

    /** Most lines an order may bring: a payload of thousands is a mistake, not an order */
    public const MAX_LINES = 100;

    /**
     * @param array<string, mixed> $hook the rpos_hooks row
     * @param array<mixed> $payload
     * @return array{ok: bool, result: string, ref: string, reference?: ?string}
     */
    public static function run(object $db, array $hook, array $payload, bool $dry = false): array
    {
        $mapping = json_decode((string) ($hook['mapping'] ?? '{}'), true);
        $mapping = is_array($mapping) ? $mapping : [];

        return match ((string) ($hook['action'] ?? '')) {
            self::ORDER => self::order($db, $hook, $mapping, $payload, $dry),
            self::NOTICE => self::notice($db, $hook, $mapping, $payload, $dry),
            self::PAYMENT_REF => self::payment_ref($db, $hook, $mapping, $payload, $dry),
            default => self::fail('unknown_action'),
        };
    }

    /** @return array{ok: bool, result: string, ref: string} */
    private static function fail(string $reason, string ...$args): array
    {
        return ['ok' => false, 'result' => self::code('rpos_hooks_why_' . $reason, ...$args), 'ref' => ''];
    }

    /** @return array{ok: bool, result: string, ref: string} */
    private static function done(string $key, string $ref, string ...$args): array
    {
        return ['ok' => true, 'result' => self::code($key, ...$args), 'ref' => $ref];
    }

    /**
     * A result as it is kept: the language line's key and its arguments, joined by the unit separator, so it is shown in
     * the language of whoever reads it (the delivery's detail), not the one that happened to run it
     */
    public static function code(string $key, string ...$args): string
    {
        return implode("\x1f", [$key, ...array_map(static fn (string $a): string => str_replace("\x1f", ' ', $a), $args)]);
    }

    /** A kept result in the language in use; one that is not a language line (an older text) comes back as it is */
    public static function words(string $result): string
    {
        $parts = explode("\x1f", $result);
        $key = array_shift($parts);
        if ($key === null || !str_starts_with($key, 'rpos_hooks_')) {
            return $result;
        }

        // a count of lines is kept as {lines:N} and said here, so "1 line" or "1 linya" is the reader's language, not the language of the day it came
        $parts = array_map(static fn (string $part): string => (string) preg_replace_callback('/\{lines:(\d+)\}/', static fn (array $m): string => (int) $m[1] === 1
            ? \Radiance\Lang::line('rpos_hooks_lines_one') : \Radiance\Lang::line('rpos_hooks_lines_many', $m[1]), $part), $parts);

        return \Radiance\Lang::line($key, ...$parts);
    }

    private static function say(string $key, string ...$args): string
    {
        return \Radiance\Lang::line($key, ...$args);
    }

    // ------------------------------------------------------------------------------------------------- order

    /**
     * @param array<string, mixed> $mapping
     * @param array<mixed> $payload
     * @return array{ok: bool, result: string, ref: string}
     */
    private static function order(object $db, array $hook, array $mapping, array $payload, bool $dry): array
    {
        $at = (string) ($mapping['items'] ?? '');
        $list = Path::get($payload, $at);
        if (!is_array($list) || $list === [] || !array_is_list($list)) {
            return self::fail('no_lines', $at);
        }
        if (count($list) > self::MAX_LINES) {
            return self::fail('too_many_lines', (string) self::MAX_LINES);
        }
        $person = self::cashier($db, $hook, $mapping);
        if ($person === null) {
            return self::fail('no_cashier');
        }
        $store = new SqliteStore($db);
        $shop = new Shop(\Radiance\Features::effective($store->config()));
        $cart = new Cart($shop, $store);
        $location = self::location($db, $person);
        $names = [];
        foreach ($list as $n => $row) {
            $number = $n + 1;
            if (!is_array($row)) {
                return self::fail('line_not_object', (string) $number);
            }
            $key = Path::text($row, $mapping['item'] ?? null);
            if ($key === null) {
                return self::fail('line_no_item', (string) $number, (string) ($mapping['item'] ?? ''));
            }
            $item = $store->find_item($key, false);
            if ($item === null) {
                return self::fail('line_item_unknown', (string) $number, mb_substr($key, 0, 60));
            }
            if ((int) $item['is_serialized'] === 1) {
                return self::fail('line_serialized', (string) $number, (string) $item['name']);
            }
            $quantity = Num::int(1);
            if (!empty($mapping['qty'])) {
                $text = Path::text($row, $mapping['qty']);
                $parsed = $text === null ? null : Num::parse_text($text);
                if ($parsed === null || !$parsed->gt(0) || $parsed->gt(1000000)) {
                    return self::fail('line_bad_quantity', (string) $number, (string) ($mapping['qty'] ?? ''));
                }
                $quantity = $parsed;
            }
            $names[] = (string) $item['name'] . ' × ' . $quantity->text();
            $discount = Num::zero();
            $cart->add_item((string) $item['item_id'], $quantity, $location, $discount, Line::PERCENT, Cart::PRICE_MODE_STANDARD, null, null, null, null, null, false, null);
        }
        $reference = Path::text($payload, $mapping['reference'] ?? null);
        $customer = Path::text($payload, $mapping['customer'] ?? null);
        $note = Path::text($payload, $mapping['note'] ?? null);
        $comment = mb_substr(implode(' · ', array_filter([
            self::say('rpos_hooks_order_comment', (string) $hook['name']),
            $reference !== null ? '#' . $reference : null,
            $customer,
            $note,
        ], static fn (?string $part): bool => $part !== null && $part !== '')), 0, 250);
        $summary = '{lines:' . count($names) . '}: ' . implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ', …' : '');
        if ($dry) {
            return self::done('rpos_hooks_would_hold', '', $summary);
        }
        // one order, one hold: the same order number (the mapped reference) held before by this hook gives that hold back, never a second
        if ($reference !== null) {
            $first = $db->value("SELECT action_ref FROM {rpos_hook_deliveries} WHERE hook_id = :h AND reference = :r AND status = 'done' AND action_ref LIKE 'sale:%' ORDER BY delivery_id LIMIT 1",
                ['h' => $hook['hook_id'] ?? '', 'r' => mb_substr($reference, 0, 100)]);
            if ($first !== null) {
                $done = self::done('rpos_hooks_held_again', (string) $first, substr((string) $first, 5), $reference);
                $done['reference'] = $reference;

                return $done;
            }
        }
        $saver = new SaveRows($shop, $store, date('Y-m-d H:i:s'));
        $id = $saver->save(-1, SaveRows::SUSPENDED, array_values($cart->lines), -1, $person, $comment, null, null, null, SaveRows::SALE_TYPE_POS, [], [[], []]);
        if ($id === -1) {
            return self::fail('not_held');
        }

        $done = self::done('rpos_hooks_held', 'sale:' . $id, (string) $id, $summary);
        $done['reference'] = $reference;

        return $done;
    }

    /**
     * Who the order is held for: the employee the mapping names (assign_to), else the one who made the hook; never one
     * deleted or Radiance support
     * @param array<string, mixed> $mapping
     */
    private static function cashier(object $db, array $hook, array $mapping): ?int
    {
        foreach ([(int) ($mapping['assign_to'] ?? 0), (int) ($hook['created_by'] ?? 0)] as $person) {
            if ($person > 0 && $db->value('SELECT 1 FROM {employees} WHERE person_id = :p AND deleted = 0', ['p' => $person]) !== null && !\Radiance\Support::is($db, $person)) {
                return $person;
            }
        }

        return null;
    }

    /** The branch the order is held at: the first one this person may sell from, else the shop's first branch */
    private static function location(object $db, int $person): int
    {
        $id = $db->value("SELECT s.location_id FROM {stock_locations} s JOIN {permissions} p ON p.location_id = s.location_id
            JOIN {grants} g ON g.permission_id = p.permission_id WHERE g.person_id = :person AND p.module_id = 'sales' AND s.deleted = 0
            ORDER BY s.location_id LIMIT 1", ['person' => $person]);
        if ($id === null) {
            $id = $db->value('SELECT location_id FROM {stock_locations} WHERE deleted = 0 ORDER BY location_id LIMIT 1');
        }

        return (int) ($id ?? 1);
    }

    // ------------------------------------------------------------------------------------------------- notice

    /**
     * @param array<string, mixed> $mapping
     * @param array<mixed> $payload
     * @return array{ok: bool, result: string, ref: string}
     */
    private static function notice(object $db, array $hook, array $mapping, array $payload, bool $dry): array
    {
        $title = Path::text($payload, $mapping['title'] ?? null);
        if ($title === null) {
            return self::fail('no_field', 'title', (string) ($mapping['title'] ?? ''));
        }
        $message = Path::text($payload, $mapping['message'] ?? null);
        if ($message === null) {
            return self::fail('no_field', 'message', (string) ($mapping['message'] ?? ''));
        }
        $title = mb_substr($title, 0, 255);
        $message = mb_substr($message, 0, 20000);
        if ($dry) {
            return self::done('rpos_hooks_would_notice', '', $title);
        }
        $author = (int) ($hook['created_by'] ?? 0);
        if ($author <= 0 || $db->value('SELECT 1 FROM {employees} WHERE person_id = :p AND deleted = 0', ['p' => $author]) === null) {
            return self::fail('no_cashier');
        }
        require_once dirname(__DIR__, 2) . '/modules/notices/lib/Notice_store.php';
        $notices = new \Notice_store($db);
        // the text is escaped here and shown through Notice_html (which only gives back plain formatting): a payload never
        // brings markup into the notice board
        $html = '<p>' . nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), false) . '</p>';
        $id = $notices->save(null, [
            'category' => 'MEMO',
            'title' => htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
            'message' => $html,
            'stock_location' => \Notice_store::ALL,
        ], $notices->recipients_for('MEMO', \Notice_store::ALL, []), $author, date('Y-m-d H:i:s'));

        return self::done('rpos_hooks_noticed', 'notice:' . $id, (string) $id);
    }

    // ------------------------------------------------------------------------------------------------- payment_ref

    /**
     * @param array<string, mixed> $mapping
     * @param array<mixed> $payload
     * @return array{ok: bool, result: string, ref: string}
     */
    private static function payment_ref(object $db, array $hook, array $mapping, array $payload, bool $dry): array
    {
        $sale_text = Path::text($payload, $mapping['sale'] ?? null);
        if ($sale_text === null) {
            return self::fail('no_field', 'sale', (string) ($mapping['sale'] ?? ''));
        }
        $reference = Path::text($payload, $mapping['reference'] ?? null);
        if ($reference === null) {
            return self::fail('no_field', 'reference', (string) ($mapping['reference'] ?? ''));
        }
        $sale = self::find_sale($db, $sale_text);
        if ($sale === null) {
            return self::fail('sale_unknown', mb_substr($sale_text, 0, 60));
        }
        $amount = Path::text($payload, $mapping['amount'] ?? null);
        $provider = Path::text($payload, $mapping['provider'] ?? null);
        $note = Path::text($payload, $mapping['note'] ?? null);
        $line = implode(' · ', array_filter(['POS ' . $sale['sale_id'], $provider, mb_substr($reference, 0, 80), $amount, $note !== null ? mb_substr($note, 0, 120) : null,
            self::say('rpos_hooks_via', (string) $hook['name'])], static fn (?string $part): bool => $part !== null && $part !== ''));
        if ($dry) {
            return self::done('rpos_hooks_would_note', '', (string) $sale['sale_id'], mb_substr($reference, 0, 80));
        }
        Activity::log($db, 'sale.payment_ref', 'sales', (string) $sale['sale_id'], $line, null,
            ['reference' => mb_substr($reference, 0, 80), 'amount' => $amount, 'provider' => $provider, 'hook' => (string) $hook['hook_id'], 'name' => (string) ($hook['name'] ?? '')], 0);

        return self::done('rpos_hooks_noted', 'sale:' . $sale['sale_id'], (string) $sale['sale_id'], mb_substr($reference, 0, 80));
    }

    /**
     * The sale a reference names: "POS 12" or 12 (its sale id), else an invoice number; a sale that was never rung is
     * found too, the answer says what it is
     * @return array<string, mixed>|null
     */
    private static function find_sale(object $db, string $text): ?array
    {
        if (preg_match('/^(?:POS\s*)?(\d{1,12})$/i', trim($text), $m) === 1) {
            $sale = $db->row('SELECT sale_id, sale_status FROM {sales} WHERE sale_id = :id', ['id' => (int) $m[1]]);
            if ($sale !== null) {
                return $sale;
            }
        }

        return $db->row('SELECT sale_id, sale_status FROM {sales} WHERE invoice_number = :n ORDER BY sale_id LIMIT 1', ['n' => trim($text)]);
    }
}
