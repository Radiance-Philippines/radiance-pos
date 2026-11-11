<?php
use PHPUnit\Framework\TestCase;
use Radiance\Grants;
use Radiance\Pos\SqliteStore;
use Radiance\TimeClock;
use Radiance\Wallets;

/*
 * Reads kept for one request (#330 LOW-7; Db::memo): a person's grants (Grants::has, has_module), the wallets and their
 * tables (Wallet_store), the shop's switches and settings in app_config (TimeClock::on, Wallets::on, SqliteStore::config)
 * are read once a request, and read again after anything is written through the connection (an insert, an update, a
 * delete, a transaction), so a write in the same request is always seen. Inside a transaction they are read every time.
 * A write made on the PDO itself is seen after forget().
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/cashups/lib/Wallet_store.php';

final class DbMemoTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('memo');
        rpos_test_live_tables($this->db);
        $this->db->forget(); // the tables above were made on the PDO itself
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    public function test_a_read_is_kept_until_anything_is_written(): void
    {
        $reads = 0;
        $count = function (Db $db) use (&$reads): int {
            $reads++;

            return (int) $db->value('SELECT COUNT(*) FROM {stock_locations}');
        };
        $this->assertSame(1, $this->db->memo('locations', $count));
        $this->assertSame(1, $this->db->memo('locations', $count));
        $this->assertSame(1, $reads, 'asked twice, read once');
        $this->db->value('SELECT COUNT(*) FROM {items}');
        $this->assertSame(1, $this->db->memo('locations', $count));
        $this->assertSame(1, $reads, 'another read changes nothing');

        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'Lacson', 'deleted' => 0]);
        $this->assertSame(2, $this->db->memo('locations', $count), 'an insert: read again');
        $this->db->update('stock_locations', ['location_name' => 'Lacson St.'], 'location_id = :id', ['id' => 2]);
        $this->db->memo('locations', $count);
        $this->db->exec('DELETE FROM {stock_locations} WHERE location_id = :id', ['id' => 2]);
        $this->assertSame(1, $this->db->memo('locations', $count), 'a delete: read again');
        $this->assertSame(4, $reads);

        // inside a transaction: every time
        $this->db->transaction(function (Db $db) use ($count): void {
            $db->memo('locations', $count);
            $db->memo('locations', $count);
        });
        $this->assertSame(6, $reads);
        $this->db->memo('locations', $count);
        $this->assertSame(7, $reads, 'and once more after it');

        // a write on the PDO itself is not seen until forget()
        $this->db->pdo()->exec("INSERT INTO shop_stock_locations (location_id, location_name, deleted) VALUES (3, 'Annex', 0)");
        $this->assertSame(1, $this->db->memo('locations', $count));
        $this->db->forget();
        $this->assertSame(2, $this->db->memo('locations', $count));
        // another object than a Db: read as it is, every time
        $this->assertSame(2, Db::kept(new stdClass(), 'x', static fn (): int => 2));
    }

    public function test_grants_are_seen_as_soon_as_they_are_given_or_taken(): void
    {
        $db = $this->db;
        $db->insert('modules', ['module_id' => 'items', 'name_lang_key' => 'module_items', 'desc_lang_key' => 'module_items_desc', 'sort' => 20]);
        $db->insert('permissions', ['permission_id' => 'items', 'module_id' => 'items']);
        $db->insert('permissions', ['permission_id' => 'items_stock', 'module_id' => 'items', 'location_id' => 1]);
        $this->assertFalse(Grants::has($db, 1, 'items'));
        $this->assertFalse(Grants::has_module($db, 1, 'items'));
        $db->insert('grants', ['permission_id' => 'items_stock', 'person_id' => 1, 'menu_group' => 'home']);
        $this->assertFalse(Grants::has($db, 1, 'items'));
        $this->assertTrue(Grants::has_module($db, 1, 'items'), 'given: seen at once');
        $this->assertTrue(Grants::has($db, 1, 'items_stock'));

        // kept: a change made around Db is not read again ...
        $db->pdo()->exec("DELETE FROM shop_grants WHERE person_id = 1");
        $this->assertTrue(Grants::has_module($db, 1, 'items'), 'kept for the request');
        $db->forget();
        $this->assertFalse(Grants::has_module($db, 1, 'items'));
        // ... while one through Db is: the stock location archived (#123) takes the module away
        $db->insert('grants', ['permission_id' => 'items_stock', 'person_id' => 1, 'menu_group' => 'home']);
        $this->assertTrue(Grants::has_module($db, 1, 'items'));
        $db->update('stock_locations', ['deleted' => 1], 'location_id = :id', ['id' => 1]);
        $this->assertFalse(Grants::has_module($db, 1, 'items'), 'archived: seen at once');
        $this->assertFalse(Grants::has_module($db, 2, 'items'), 'each person its own');
    }

    public function test_the_switches_and_the_wallets_after_a_write(): void
    {
        $db = $this->db;
        $this->assertFalse(Wallets::on($db));
        $this->assertFalse(TimeClock::on($db));
        $this->assertTrue(Wallets::turn($db, true, 1));
        $this->assertTrue(TimeClock::turn($db, true, 1));
        $this->assertTrue(Wallets::on($db), 'turned on in the same request: on');
        $this->assertTrue(TimeClock::on($db));

        $store = new Wallet_store($db);
        $this->assertTrue($store->ready());
        $this->assertSame([], $store->wallets(1));
        $id = $store->save_wallet(null, ['name' => 'Lacson GCash', 'provider' => 'gcash', 'payment_type' => 'GCash', 'takes_sales' => 1, 'location_id' => 1, 'number_last4' => '4821',
            'partner_outlet' => 0, 'services' => Wallet_store::default_services(), 'fee_editable' => 1, 'service_slip' => 1], 100000, 1, '2026-11-12 07:00:00');
        $this->assertSame([$id], array_column((new Wallet_store($db))->wallets(1), 'wallet_id'), 'a new store in the same request sees it');
        $this->assertSame([$id], array_column($store->wallets(), 'wallet_id'));
        $this->assertTrue($store->archive($id, true, 1));
        $this->assertSame([], $store->wallets(1), 'archived: gone at once');
        $this->assertSame([$id], array_column($store->wallets(null, true), 'wallet_id'));

        // the register's settings: kept outside a transaction, read every time inside one
        $engine = new SqliteStore($db);
        $this->assertSame('0', $engine->config()['last_used_invoice_number']);
        $db->update('app_config', ['value' => '7'], '`key` = :k', ['k' => 'last_used_invoice_number']);
        $this->assertSame('7', $engine->config()['last_used_invoice_number'], 'updated: seen at once');
        $db->pdo()->exec("UPDATE shop_app_config SET value = '8' WHERE key = 'last_used_invoice_number'");
        $this->assertSame('7', $engine->config()['last_used_invoice_number'], 'kept outside a transaction');
        $this->assertSame('8', $db->transaction(static fn (): string => $engine->config()['last_used_invoice_number']), 'inside one: the number as it is now');
        $this->assertSame('8', $engine->config()['last_used_invoice_number'], 'and after it');
    }
}
