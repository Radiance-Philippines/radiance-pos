<?php
use PHPUnit\Framework\TestCase;
use Radiance\KitchenRouting;
use RposConfig\Kitchen_store;
use RposConfig\Saves;

/*
 * Settings > Kitchen (#392, tables and kitchen T9; docs/KITCHEN.md 4.1), the rules under the tab:
 * - routing: an item's category goes to its station; a category with no route goes to the default station, and to nowhere
 *   (null) while there is none; the category is compared without case; a station archived counts for nothing (its
 *   categories go to the default), and brought back it counts again;
 * - the stations: a name of 1 to 30 letters, not another active station's, copies 1 to 5, at most 20 active, an order that
 *   moves one place, archived (and the default cleared) rather than deleted, restored only when its name is free;
 * - a route is set only to an active station and for a category the items use; "no station" removes it;
 * - the shared save a paired device uses (Saves::save 'kitchen') sets the default station by the same rules.
 * The tab and its addresses over HTTP (feature off, grant, pagination, the states): tests/KitchenSettingsHttpTest.php.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/config/lib/Saves.php';

final class KitchenSettingsTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        Radiance\AppConfig::set_all([]);
        [$this->db, $this->file] = rpos_people_test_shop('kitchen_settings_' . bin2hex(random_bytes(3)));
        foreach ([['Burger', 'Food'], ['Fries', 'food'], ['Cola', 'Drinks'], ['Iced tea', 'Drinks'], ['Cake', 'Dessert'], ['Gone', 'Retired']] as $i => [$name, $category]) {
            $this->db->insert('items', ['name' => $name, 'category' => $category, 'description' => '', 'cost_price' => 100, 'unit_price' => 200, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => $name === 'Gone' ? 1 : 0]);
        }
    }

    protected function tearDown(): void
    {
        Radiance\AppConfig::set_all([]);
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    private function station(string $name, int $copies = 1): int
    {
        $saved = Kitchen_store::save_station($this->db, null, $name, $copies, 2);
        $this->assertNull($saved['error']);

        return (int) $saved['id'];
    }

    public function test_a_category_goes_to_its_station_and_an_unrouted_one_to_the_default(): void
    {
        $kitchen = $this->station('Kitchen');
        $bar = $this->station('Bar');
        $this->assertNull(Kitchen_store::set_route($this->db, 'Food', $kitchen, 2));
        $this->assertNull(Kitchen_store::set_route($this->db, 'Drinks', $bar, 2));
        $this->assertSame($kitchen, KitchenRouting::station_for($this->db, 'Food'));
        $this->assertSame($kitchen, KitchenRouting::station_for($this->db, 'FOOD'), 'without case');
        $this->assertSame($bar, KitchenRouting::station_for($this->db, 'drinks'));
        // Dessert has no route and there is no default: not sent anywhere
        $this->assertNull(KitchenRouting::station_for($this->db, 'Dessert'));
        $this->assertNull(KitchenRouting::station_for($this->db, ''), 'an item with no category');
        $this->assertNull(KitchenRouting::default_station($this->db));
        // the default station takes every category with no route
        $this->assertNull(Kitchen_store::set_default($this->db, $kitchen, 2));
        $this->assertSame($kitchen, KitchenRouting::default_station($this->db));
        $this->assertSame($kitchen, KitchenRouting::station_for($this->db, 'Dessert'));
        $this->assertSame($kitchen, KitchenRouting::station_for($this->db, 'a category nobody mapped'));
        $this->assertSame($bar, KitchenRouting::station_for($this->db, 'Drinks'), 'a route still wins');
        // "no station" removes the route: Drinks goes to the default now
        $this->assertNull(Kitchen_store::set_route($this->db, 'Drinks', null, 2));
        $this->assertSame($kitchen, KitchenRouting::station_for($this->db, 'Drinks'));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_kitchen_routes}'));
    }

    public function test_a_route_is_set_only_for_a_category_the_items_use_and_an_active_station(): void
    {
        $kitchen = $this->station('Kitchen');
        $this->assertSame('rpos_kitchen_err_category', Kitchen_store::set_route($this->db, 'Nothing like it', $kitchen, 2));
        $this->assertSame('rpos_kitchen_err_category', Kitchen_store::set_route($this->db, 'Retired', $kitchen, 2), 'an archived item\'s category is not one in use');
        $this->assertSame('rpos_kitchen_err_category', Kitchen_store::set_route($this->db, '  ', $kitchen, 2));
        $this->assertSame('rpos_kitchen_err_missing', Kitchen_store::set_route($this->db, 'Food', 999, 2));
        $this->assertNull(Kitchen_store::archive_station($this->db, $kitchen, true, 2));
        $this->assertSame('rpos_kitchen_err_missing', Kitchen_store::set_route($this->db, 'Food', $kitchen, 2), 'not to an archived station');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_kitchen_routes}'));
        // choosing the same station twice changes nothing and logs nothing more
        $bar = $this->station('Bar');
        Kitchen_store::set_route($this->db, 'Drinks', $bar, 2);
        $logged = (int) $this->db->value("SELECT COUNT(*) FROM {rpos_activity} WHERE action = 'kitchen.route_set'");
        Kitchen_store::set_route($this->db, 'Drinks', $bar, 2);
        $this->assertSame($logged, (int) $this->db->value("SELECT COUNT(*) FROM {rpos_activity} WHERE action = 'kitchen.route_set'"));
    }

    public function test_an_archived_station_counts_for_nothing_and_is_never_deleted(): void
    {
        $kitchen = $this->station('Kitchen');
        $bar = $this->station('Bar');
        Kitchen_store::set_route($this->db, 'Food', $kitchen, 2);
        Kitchen_store::set_route($this->db, 'Drinks', $bar, 2);
        Kitchen_store::set_default($this->db, $bar, 2);
        $this->assertSame($bar, KitchenRouting::station_for($this->db, 'Dessert'));

        // archiving the default clears it; Food's route is kept and falls to nowhere (no default now)
        $this->assertNull(Kitchen_store::archive_station($this->db, $bar, true, 2));
        $this->assertNull(KitchenRouting::default_station($this->db), 'the default is cleared');
        $this->assertSame('', (string) $this->db->value("SELECT `value` FROM {app_config} WHERE `key` = 'kitchen_default_station'"));
        $this->assertNull(KitchenRouting::station_for($this->db, 'Drinks'), 'its route is kept but counts for nothing');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM {rpos_kitchen_routes} WHERE category = 'Drinks'"), 'the route row is still there');
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {rpos_kitchen_stations} WHERE station_id = :id', ['id' => $bar]), 'archived, not deleted');
        $this->assertSame(['Kitchen'], array_column(KitchenRouting::stations($this->db), 'name'), 'out of the active list');
        $this->assertSame(['Kitchen', 'Bar'], array_column(KitchenRouting::stations($this->db, true), 'name'), 'in the whole list, archived last');
        // with another default, Drinks goes there
        Kitchen_store::set_default($this->db, $kitchen, 2);
        $this->assertSame($kitchen, KitchenRouting::station_for($this->db, 'Drinks'));
        // it cannot be the default, and brought back its route counts again
        $this->assertSame('rpos_kitchen_err_missing', Kitchen_store::set_default($this->db, $bar, 2));
        $this->assertNull(Kitchen_store::archive_station($this->db, $bar, false, 2));
        $this->assertSame($bar, KitchenRouting::station_for($this->db, 'Drinks'));
        // archiving twice is not an error and not a second line in the log
        Kitchen_store::archive_station($this->db, $bar, true, 2);
        $lines = (int) $this->db->value("SELECT COUNT(*) FROM {rpos_activity} WHERE action = 'kitchen.station_archived'");
        $this->assertNull(Kitchen_store::archive_station($this->db, $bar, true, 2));
        $this->assertSame($lines, (int) $this->db->value("SELECT COUNT(*) FROM {rpos_activity} WHERE action = 'kitchen.station_archived'"));
        $this->assertSame('rpos_kitchen_err_missing', Kitchen_store::archive_station($this->db, 4242, true, 2));
    }

    public function test_a_station_cannot_come_back_under_a_name_another_one_took(): void
    {
        $bar = $this->station('Bar');
        Kitchen_store::archive_station($this->db, $bar, true, 2);
        $this->station('bar');
        $this->assertSame('rpos_kitchen_err_name_taken', Kitchen_store::archive_station($this->db, $bar, false, 2));
    }

    public function test_the_station_rules(): void
    {
        $taken = static fn (string $name): bool => strcasecmp($name, 'Kitchen') === 0;
        $ok = Kitchen_store::parse(['name' => '  Grill   Station ', 'copies' => '3'], $taken);
        $this->assertSame(['errors' => [], 'name' => 'Grill Station', 'copies' => 3], $ok, 'spaces tidied');
        $this->assertSame(['name' => 'rpos_kitchen_err_name_required'], Kitchen_store::parse(['name' => '   ', 'copies' => '1'], $taken)['errors']);
        $this->assertSame(['name' => 'rpos_kitchen_err_name_long'], Kitchen_store::parse(['name' => str_repeat('a', 31), 'copies' => '1'], $taken)['errors']);
        $this->assertSame([], Kitchen_store::parse(['name' => str_repeat('a', 30), 'copies' => '1'], $taken)['errors'], '30 letters is fine');
        $this->assertSame([], Kitchen_store::parse(['name' => str_repeat('ñ', 30), 'copies' => '1'], $taken)['errors'], 'letters, not bytes');
        $this->assertSame(['name' => 'rpos_kitchen_err_name_taken'], Kitchen_store::parse(['name' => 'kitchen', 'copies' => '1'], $taken)['errors']);
        foreach (['0', '6', '-1', 'x', '', '1.5'] as $copies) {
            $this->assertSame(['copies' => 'rpos_kitchen_err_copies'], Kitchen_store::parse(['name' => 'Bar', 'copies' => $copies], $taken)['errors'], 'copies "' . $copies . '"');
        }
        foreach (['1', '5'] as $copies) {
            $this->assertSame([], Kitchen_store::parse(['name' => 'Bar', 'copies' => $copies], $taken)['errors']);
        }
    }

    public function test_stations_are_added_at_the_end_renamed_and_moved(): void
    {
        $kitchen = $this->station('Kitchen');
        $bar = $this->station('Bar');
        $grill = $this->station('Grill', 2);
        $names = static fn (Db $db): array => array_column(KitchenRouting::stations($db), 'name');
        $this->assertSame(['Kitchen', 'Bar', 'Grill'], $names($this->db));
        $this->assertTrue(Kitchen_store::move_station($this->db, $grill, 'up'));
        $this->assertSame(['Kitchen', 'Grill', 'Bar'], $names($this->db));
        $this->assertTrue(Kitchen_store::move_station($this->db, $kitchen, 'down'));
        $this->assertSame(['Grill', 'Kitchen', 'Bar'], $names($this->db));
        $this->assertFalse(Kitchen_store::move_station($this->db, $grill, 'up'), 'already first');
        $this->assertFalse(Kitchen_store::move_station($this->db, $bar, 'down'), 'already last');
        $this->assertFalse(Kitchen_store::move_station($this->db, 999, 'up'), 'no such station');
        // renamed, with its copies, in place
        $this->assertSame(['id' => $bar, 'error' => null], Kitchen_store::save_station($this->db, $bar, 'Drinks bar', 4, 2));
        $this->assertSame(['Grill', 'Kitchen', 'Drinks bar'], $names($this->db));
        $this->assertSame(4, (int) $this->db->value('SELECT copies FROM {rpos_kitchen_stations} WHERE station_id = :id', ['id' => $bar]));
        // an archived one is out of the order, and comes back at the end
        Kitchen_store::archive_station($this->db, $grill, true, 2);
        $this->assertSame(['Kitchen', 'Drinks bar'], $names($this->db));
        Kitchen_store::archive_station($this->db, $grill, false, 2);
        $this->assertSame(['Kitchen', 'Drinks bar', 'Grill'], $names($this->db));
    }

    public function test_a_shop_has_twenty_stations_at_most(): void
    {
        for ($i = 1; $i <= KitchenRouting::MAX_STATIONS; $i++) {
            $this->station('Station ' . $i);
        }
        $this->assertSame(['id' => null, 'error' => 'rpos_kitchen_err_too_many'], Kitchen_store::save_station($this->db, null, 'One too many', 1, 2));
        // archiving one makes room; bringing it back is then refused while the room is taken
        $first = (int) $this->db->value("SELECT station_id FROM {rpos_kitchen_stations} WHERE name = 'Station 1'");
        Kitchen_store::archive_station($this->db, $first, true, 2);
        $this->station('Took the room');
        $this->assertSame('rpos_kitchen_err_too_many', Kitchen_store::archive_station($this->db, $first, false, 2));
    }

    public function test_the_shared_save_a_device_uses_sets_the_default_station(): void
    {
        $kitchen = $this->station('Kitchen');
        Radiance\AppConfig::set_all([]);
        $key = KitchenRouting::DEFAULT_KEY;
        $saved = Saves::save($this->db, 'kitchen', [$key => (string) $kitchen], 2);
        $this->assertTrue($saved['saved']);
        $this->assertSame([$key => (string) $kitchen], $saved['values']);
        $this->assertSame($kitchen, KitchenRouting::default_station($this->db));
        $bad = Saves::save($this->db, 'kitchen', [$key => '999'], 2);
        $this->assertFalse($bad['saved']);
        $this->assertArrayHasKey($key, $bad['errors']);
        $this->assertFalse(Saves::save($this->db, 'kitchen', [$key => 'abc'], 2)['saved']);
        $this->assertSame($kitchen, KitchenRouting::default_station($this->db), 'a refused save changes nothing');
        $this->assertTrue(Saves::save($this->db, 'kitchen', [$key => ''], 2)['saved']);
        $this->assertNull(KitchenRouting::default_station($this->db), 'empty clears it');
        $this->assertContains('kitchen', Saves::TABS);
    }

    public function test_changes_are_in_the_activity_log_with_words_in_both_languages(): void
    {
        $kitchen = $this->station('Kitchen');
        Kitchen_store::set_route($this->db, 'Food', $kitchen, 2);
        Kitchen_store::archive_station($this->db, $kitchen, true, 2);
        $actions = array_column($this->db->select("SELECT action FROM {rpos_activity} WHERE action LIKE 'kitchen.%' ORDER BY activity_id"), 'action');
        $this->assertSame(['kitchen.station_saved', 'kitchen.route_set', 'kitchen.station_archived'], $actions);
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include dirname(__DIR__) . '/language/' . $code . '/rpos_activity_lang.php';
            foreach (['station_saved', 'station_archived', 'route_set'] as $action) {
                $this->assertArrayHasKey('rpos_activity_action_kitchen_' . $action, $lang, $code);
            }
        }
    }
}
