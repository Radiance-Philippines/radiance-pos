<?php
use PHPUnit\Framework\TestCase;
use Radiance\Hooks\Actions;
use Radiance\Hooks\Path;

/*
 * Reading a webhook's payload (#382, core/Hooks/Path): JSON or an urlencoded form, a field by its dotted path, a template with
 * {paths}, a payload shown with its secrets masked, the paths the mapping form accepts; and the results kept with a delivery
 * (Actions::code / words: a language key and its values, said in the language of whoever reads them).
 */
final class HooksPathTest extends TestCase
{
    public function test_json_and_a_form_are_read_and_anything_else_is_not(): void
    {
        $this->assertSame(['order' => ['id' => 'A-1']], Path::parse('{"order":{"id":"A-1"}}', 'application/json; charset=utf-8'));
        $this->assertSame(['order' => ['id' => 'A-1']], Path::parse('{"order":{"id":"A-1"}}', ''), 'JSON without a type is still JSON');
        $this->assertSame(['order' => ['id' => 'A-1'], 'name' => 'Ana'], Path::parse('order%5Bid%5D=A-1&name=Ana', 'application/x-www-form-urlencoded'));
        $this->assertNull(Path::parse('12', 'application/json'), 'a JSON scalar is not a payload');
        $this->assertNull(Path::parse('not data', 'text/plain'));
        $this->assertNull(Path::parse('--b\r\nContent-Disposition: form-data; name="a"\r\n\r\n1\r\n--b--', 'multipart/form-data; boundary=b'), 'multipart is not read');
    }

    public function test_a_dotted_path_finds_keys_and_list_places(): void
    {
        $data = ['order' => ['id' => 'A-1', 'lines' => [['sku' => 'X1', 'qty' => 2], ['sku' => 'X2']]], 'zero' => 0, 'flag' => false];
        $this->assertSame('A-1', Path::get($data, 'order.id'));
        $this->assertSame('X2', Path::get($data, 'order.lines.1.sku'));
        $this->assertSame(2, Path::get($data, 'order.lines.0.qty'));
        $this->assertNull(Path::get($data, 'order.nope'));
        $this->assertNull(Path::get($data, 'order.id.deeper'), 'a text has no keys');
        $this->assertNull(Path::get($data, ''));
        $this->assertSame(0, Path::get($data, 'zero'), 'a false-looking value is a value');
    }

    public function test_text_is_a_path_or_a_template(): void
    {
        $data = ['order' => ['id' => 'A-1'], 'customer' => ['name' => 'Ana'], 'total' => 250.5, 'ok' => true, 'blank' => ''];
        $this->assertSame('A-1', Path::text($data, 'order.id'));
        $this->assertSame('250.5', Path::text($data, 'total'));
        $this->assertSame('true', Path::text($data, 'ok'));
        $this->assertNull(Path::text($data, 'blank'), 'an empty value is nothing');
        $this->assertNull(Path::text($data, 'order'), 'a list or object is not text');
        $this->assertNull(Path::text($data, ''));
        $this->assertNull(Path::text($data, null));
        $this->assertSame('Order A-1 from Ana', Path::text($data, 'Order {order.id} from {customer.name}'));
        $this->assertSame('Order A-1 from', Path::text($data, 'Order {order.id} from {missing}'), 'a missing part is left out');
        $this->assertNull(Path::text($data, '{missing}'), 'a template with nothing filled is nothing');
    }

    public function test_the_screen_never_shows_a_secret(): void
    {
        $body = json_encode(['order' => ['id' => 'A-1'], 'password' => 'hunter2', 'api_key' => 'k-123', 'card' => ['number' => '4111', 'cvv' => '123'], 'items' => [['token' => 't-9', 'sku' => 'X']]]);
        [$text, $parsed] = Path::pretty($body, 'application/json');
        $this->assertTrue($parsed);
        foreach (['hunter2', 'k-123', '4111', 't-9', '"123"'] as $secret) {
            $this->assertStringNotContainsString($secret, $text, $secret);
        }
        $this->assertStringContainsString('A-1', $text);
        $this->assertStringContainsString('"sku": "X"', $text);
        $this->assertStringContainsString(Path::MASK, $text);
        // a body that is not data is cut and its secret-looking fields masked too
        [$raw, $parsed] = Path::pretty('password=hunter2&name=Ana', 'text/plain');
        $this->assertFalse($parsed);
        $this->assertStringNotContainsString('hunter2', $raw);
        $this->assertStringContainsString('name=Ana', $raw);
    }

    public function test_the_mapping_form_accepts_paths_and_templates_only(): void
    {
        foreach (['order.id', 'a', 'lines.0.sku', 'item_number', 'x-y.z', 'Order {order.id}', '{a.b} and {c}'] as $good) {
            $this->assertTrue(Path::valid($good), $good);
        }
        foreach (['', '  ', 'order..id', '.id', 'id.', 'a b', 'a;b', "a\nb", 'Order {}', str_repeat('a', 201)] as $bad) {
            $this->assertFalse(Path::valid($bad), json_encode($bad));
        }
    }

    public function test_a_kept_result_is_said_in_the_readers_language(): void
    {
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_hooks');
        $kept = Actions::code('rpos_hooks_why_line_item_unknown', '2', 'ABC');
        $this->assertSame("rpos_hooks_why_line_item_unknown\x1f2\x1fABC", $kept);
        $this->assertSame('Line 2: this shop has no item ABC.', Actions::words($kept));
        $this->assertSame('Something older, as text', Actions::words('Something older, as text'), 'a text that is not a language line comes back as it is');
        $this->assertSame("a b", explode("\x1f", Actions::code('rpos_hooks_x', "a\x1fb"))[1], 'a separator inside a value cannot split it');
    }

    public function test_the_activity_log_shows_a_webhook_by_its_name_and_a_result_in_its_proper_plural(): void
    {
        require_once dirname(__DIR__) . '/modules/table/Table_query.php';
        require_once dirname(__DIR__) . '/modules/activity_log/lib/Activity_list.php';
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_hooks');
        $row = ['what_table' => 'rpos_hooks', 'what_id' => '0b2c20ccb8582f86114a5ff7', 'after_json' => '{"name":"Online store orders"}'];
        $this->assertSame('Webhook: Online store orders', Activity_list::record_html($row));
        $this->assertSame('Webhook: …4a5ff7', Activity_list::record_html(['after_json' => null] + $row), 'a row from before the name was kept: the end of the id, never the whole raw id');
        $this->assertSame('Webhook message 7 (Online store orders)', Activity_list::record_html(['what_table' => 'rpos_hook_deliveries', 'what_id' => '7'] + $row));
        $this->assertSame('1 line', \Radiance\Lang::line('rpos_hooks_lines_one'));
        $this->assertSame('2 lines', \Radiance\Lang::line('rpos_hooks_lines_many', '2'));
        // details are said in the VIEWER's language: a row written in English reads in Filipino for a Filipino viewer (and the other way)
        $written_in_english = ['action' => 'hook.created', 'summary' => 'Online store orders · Held sale', 'after_json' => '{"name":"Online store orders","action":"order"}'];
        $replayed = ['action' => 'hook.replayed', 'summary' => 'Online store orders · Done', 'after_json' => '{"name":"Online store orders","status":"failed"}'];
        $old_row = ['action' => 'hook.created', 'summary' => 'Old store · notice', 'after_json' => null];
        $reset = static function (string $code): void {
            foreach (['loaded', 'lines'] as $name) {
                $p = new \ReflectionProperty(\Radiance\Lang::class, $name);
                $p->setValue(null, []);
            }
            \Radiance\Lang::use($code);
            \Radiance\Lang::load('rpos_hooks');
        };
        try {
            $reset('tl-PH');
            $kept = Actions::code('rpos_hooks_held', '65', '{lines:1}: Vitamin C × 12');
            $this->assertSame('Naka-hold na benta POS 65: 1 linya: Vitamin C × 12.', Actions::words($kept), 'a result kept in English days ago is said in Filipino');
            $this->assertSame('Naka-hold na benta POS 66: 2 linya: A × 1, B × 2.', Actions::words(Actions::code('rpos_hooks_held', '66', '{lines:2}: A × 1, B × 2')));
            $this->assertSame('Online store orders · Naka-hold na benta', Activity_list::summary($written_in_english));
            $this->assertSame('Online store orders · Nabigo', Activity_list::summary($replayed));
            $this->assertSame('Old store · notice', Activity_list::summary($old_row), 'a row from before keeps the text it was written with');
            $reset('en-US');
            $this->assertSame('Held sale POS 65: 1 line: Vitamin C × 12.', Actions::words($kept));
            $this->assertSame('Online store orders · Held sale', Activity_list::summary($written_in_english));
            $this->assertSame('Online store orders · Failed', Activity_list::summary($replayed));
            $this->assertSame('x', Activity_list::summary(['action' => 'sale.completed', 'summary' => 'x', 'after_json' => '{"name":"n","action":"order"}']), 'only webhook rows are re-said');
        } finally {
            $reset('en-US');
        }
        $this->assertSame(['1 linya', '2 linya'], [\Radiance\Lang::in('tl-PH', 'rpos_hooks', 'rpos_hooks_lines_one'), \Radiance\Lang::in('tl-PH', 'rpos_hooks', 'rpos_hooks_lines_many', '2')]);
    }
}
