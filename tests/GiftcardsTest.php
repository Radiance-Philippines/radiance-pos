<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/giftcards: the form's rules (series and random numbering, the customer box, the value) and the store on a
 * real SQLite shop file (tests/TaxesStoreTest.php's shop): the next series number, a random number that is free, the
 * unique number (deleted cards and other letter case included), saving, the soft delete, and that a card saved here
 * is charged by the register (core/Pos on SqliteStore) as before.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/giftcards/lib/Giftcard_rules.php';
require_once __DIR__ . '/../modules/giftcards/lib/Giftcard_store.php';

final class GiftcardsTest extends TestCase
{
    private Db $db;
    private string $file;
    private Giftcard_store $store;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'customers', 'giftcards', 'rpos_office'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('giftcards');
        $this->store = new Giftcard_store($this->db);
        date_default_timezone_set('Asia/Manila');
        $this->db->transaction(function (Db $db): void {
            foreach ([7 => ['Rosemarie', 'Saba', 0], 8 => ['Old', 'Customer', 1]] as $id => [$first, $last, $deleted]) {
                $db->insert('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '0917', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
                $db->insert('customers', ['person_id' => $id, 'company_name' => $id === 7 ? 'PGT' : null, 'employee_id' => 1, 'deleted' => $deleted]);
            }
        });
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function ctx(?array $existing = null, string $numbering = Giftcard_rules::SERIES): array
    {
        $id = $existing !== null ? (int) $existing['giftcard_id'] : null;

        return [
            'existing' => $existing,
            'numbering' => $numbering,
            'customer' => fn (int $person_id): ?array => $this->store->customer($person_id),
            'number_taken' => fn (string $n): bool => $this->store->number_taken($n, $id),
        ];
    }

    public function test_the_next_series_number_counts_only_all_digit_numbers_deleted_cards_too(): void
    {
        $this->assertSame('1', $this->store->next_number());
        $this->store->save(null, ['giftcard_number' => 'RPOS-GC-ref', 'value' => 26600, 'person_id' => null], '2026-10-22 01:23:17');
        $this->assertSame('1', $this->store->next_number());
        $this->store->save(null, ['giftcard_number' => '9', 'value' => 100, 'person_id' => null], '2026-10-22 08:00:00');
        $this->store->save(null, ['giftcard_number' => '10', 'value' => 100, 'person_id' => null], '2026-10-22 08:00:00');
        $this->assertSame('11', $this->store->next_number(), 'numerically, not as text (9 < 10)');
        $this->store->delete([3]);
        $this->assertSame('11', $this->store->next_number(), 'a deleted card still holds its number');
        $this->assertSame('1000', Giftcard_store::plus_one('999'));
        $this->assertSame('12345678901234567890', Giftcard_store::plus_one('12345678901234567889'));
    }

    public function test_series_numbers_are_required_numbers_and_unique(): void
    {
        $this->store->save(null, ['giftcard_number' => '1', 'value' => 100, 'person_id' => null], '2026-10-22 08:00:00');
        $this->store->delete([1]);
        $post = ['person_name' => '', 'person_id' => '', 'giftcard_number' => '', 'giftcard_amount' => '500'];
        $this->assertSame(['giftcards_number_required', []], Giftcard_rules::parse($post, $this->ctx())['errors']['giftcard_number']);
        $this->assertSame(['giftcards_number', []], Giftcard_rules::parse(['giftcard_number' => 'ABC'] + $post, $this->ctx())['errors']['giftcard_number']);
        $taken = Giftcard_rules::parse(['giftcard_number' => '1'] + $post, $this->ctx())['errors']['giftcard_number'];
        $this->assertSame('Gift Card Number 1 is already used by another gift card.', Office_rules::message($taken), 'the deleted card 1 still holds it');
        $ok = Giftcard_rules::parse(['giftcard_number' => '2'] + $post, $this->ctx());
        $this->assertSame([], $ok['errors']);
        $this->assertSame(['giftcard_number' => '2', 'value' => 50000, 'person_id' => null], $ok['card']);
    }

    public function test_random_numbers_are_made_on_save_and_a_saved_card_keeps_one(): void
    {
        $this->store->save(null, ['giftcard_number' => 'ABC123-100DE00', 'value' => 10000, 'person_id' => null], '2026-10-22 08:00:00');
        $post = ['person_name' => '', 'person_id' => '', 'giftcard_number' => '', 'giftcard_amount' => '1,000.00'];
        $parsed = Giftcard_rules::parse($post, $this->ctx(null, Giftcard_rules::RANDOM));
        $this->assertSame([], $parsed['errors']);
        $this->assertTrue($parsed['generate']);
        $this->assertNull($parsed['card']['giftcard_number']);

        // Giftcard::generate_unique_giftcard_name: 6 hex digits, "-", the value with "." as "DE", capitals; a taken one is tried again
        $tries = ['abc123', 'abc123', 'f00d42'];
        $saved = $this->store->save(null, $parsed['card'], '2026-10-22 09:00:00', static function (callable $taken) use (&$tries): string {
            return Giftcard_rules::random_number('100.00', $taken, static function () use (&$tries): string { return array_shift($tries); });
        });
        $this->assertSame('F00D42-100DE00', $saved['giftcard_number']);
        $this->assertSame('F00D42-100DE00', $this->db->value('SELECT giftcard_number FROM {giftcards} WHERE giftcard_id = :id', ['id' => $saved['giftcard_id']]));
        $this->assertMatchesRegularExpression('/^[0-9A-F]{6}-1,000DE00$/', Giftcard_rules::random_number('1,000.00', static fn (): bool => false));

        // a saved card cannot lose its number; another letter case of a taken number is taken
        $existing = $this->store->card($saved['giftcard_id']);
        $this->assertSame(['giftcards_number_required', []], Giftcard_rules::parse($post, $this->ctx($existing, Giftcard_rules::RANDOM))['errors']['giftcard_number']);
        $this->assertArrayHasKey('giftcard_number', Giftcard_rules::parse(['giftcard_number' => 'abc123-100de00'] + $post, $this->ctx($existing, Giftcard_rules::RANDOM))['errors']);
        $this->assertSame([], Giftcard_rules::parse(['giftcard_number' => 'f00d42-100DE00'] + $post, $this->ctx($existing, Giftcard_rules::RANDOM))['errors'], 'its own number');
    }

    public function test_the_customer_box_and_the_value(): void
    {
        $post = ['person_name' => 'Rosemarie Saba [PGT] [0917]', 'person_id' => '7', 'giftcard_number' => '5', 'giftcard_amount' => '266'];
        $this->assertSame(7, Giftcard_rules::parse($post, $this->ctx())['card']['person_id']);
        // an emptied box unlinks the card even with the old id still in the hidden field (RadOSPOS kept it)
        $this->assertNull(Giftcard_rules::parse(['person_name' => ''] + $post, $this->ctx())['card']['person_id']);
        // a deleted customer, or a person who is no customer, cannot be given a card ...
        $this->assertSame(['rpos_office_choose', ['Customer']], Giftcard_rules::parse(['person_id' => '8'] + $post, $this->ctx())['errors']['person_name']);
        $this->assertArrayHasKey('person_name', Giftcard_rules::parse(['person_id' => '1'] + $post, $this->ctx())['errors']);
        // ... but a card that already belongs to one keeps them
        $existing = ['giftcard_id' => 9, 'person_id' => 8];
        $this->assertSame(8, Giftcard_rules::parse(['person_id' => '8'] + $post, $this->ctx($existing))['card']['person_id']);

        $this->assertSame(['giftcards_value_required', []], Giftcard_rules::parse(['giftcard_amount' => ''] + $post, $this->ctx())['errors']['giftcard_amount']);
        $this->assertSame(['giftcards_value', []], Giftcard_rules::parse(['giftcard_amount' => 'abc'] + $post, $this->ctx())['errors']['giftcard_amount']);
        $this->assertSame('rpos_office_amount_decimals', Giftcard_rules::parse(['giftcard_amount' => '1.005'] + $post, $this->ctx())['errors']['giftcard_amount'][0]);
        $this->assertSame(123450, Giftcard_rules::parse(['giftcard_amount' => '1,234.50'] + $post, $this->ctx())['card']['value']);
        $this->assertSame(['Rosemarie Saba [PGT] [0917]'], array_column($this->store->customer_suggestions('saba'), 'label'));
        $this->assertSame([], $this->store->customer_suggestions('old'), 'deleted customers are not suggested');
    }

    public function test_saving_updating_and_deleting_a_card(): void
    {
        $saved = $this->store->save(null, ['giftcard_number' => '1', 'value' => 50000, 'person_id' => 7], '2026-10-22 08:00:00');
        $this->assertSame(['2026-10-22 08:00:00', 1, '1', 50000, 0, 7], array_values($this->db->row('SELECT * FROM {giftcards}')));
        $this->store->save($saved['giftcard_id'], ['giftcard_number' => '1', 'value' => 45000, 'person_id' => null], '2026-10-22 09:30:00');
        $this->assertSame(['2026-10-22 09:30:00', 1, '1', 45000, 0, null], array_values($this->db->row('SELECT * FROM {giftcards}')), 'record_time is the time of the save, as RadOSPOS sets it');
        $this->assertSame('', trim(($this->store->card(1)['first_name'] ?? '') . ' ' . ($this->store->card(1)['last_name'] ?? '')));
        $this->assertSame(1, $this->store->delete([1]));
        $this->assertSame(0, $this->store->delete([1]), 'already deleted');
        $this->assertNull($this->store->card(1));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {giftcards}'), 'the row stays for the sales paid with it');
    }

    public function test_a_card_saved_here_pays_at_the_register(): void
    {
        $this->store->save(null, ['giftcard_number' => '1001', 'value' => 50000, 'person_id' => null], '2026-10-22 08:00:00');
        $store = new \Radiance\Pos\SqliteStore($this->db);
        $register = new \Radiance\Pos\Register($store, 1, new DateTimeImmutable('2026-10-22 10:00:00'));
        $register->add('1');
        $page = $register->add_payment(\Radiance\Pos\Payment::GIFT_CARD, '1001');
        $this->assertArrayNotHasKey('error', $page);
        $this->assertNotNull($register->payments->get('Gift Card:1001'));
    }
}
