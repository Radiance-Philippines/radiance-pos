<?php
use PHPUnit\Framework\TestCase;
use Radiance\RegisterView;

/*
 * The Sales register's view (#188, core/RegisterView): a person's own choice in their Profile wins, then the shop's
 * default in Configuration, then List; and what reads it from a shop file (the column of migrations/0030).
 */
final class RegisterViewTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        \Radiance\AppConfig::set_all([]);
        if ($this->file !== null) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($this->file . $suffix);
            }
        }
    }

    public function testThePersonsOwnChoiceWinsThenTheShopsDefaultThenList(): void
    {
        $this->assertSame('tiles', RegisterView::resolve('tiles', 'list'), 'their own Tiles over the shop\'s List');
        $this->assertSame('list', RegisterView::resolve('list', 'tiles'), 'their own List over the shop\'s Tiles');
        $this->assertSame('tiles', RegisterView::resolve('', 'tiles'), 'the shop\'s default');
        $this->assertSame('list', RegisterView::resolve('', 'list'));
        $this->assertSame('list', RegisterView::resolve('', ''), 'no default saved: List');
        $this->assertSame('list', RegisterView::resolve('', 'grid'), 'a default that is no view: List');
        $this->assertSame('tiles', RegisterView::resolve('Tiles', 'tiles'), 'a choice that is no view: the shop\'s default');
        $this->assertSame('list', RegisterView::resolve('grid', ''));
    }

    public function testOnlyTheThreeChoicesArePostedForAPerson(): void
    {
        $this->assertSame('', RegisterView::person_choice(''), 'the shop\'s default');
        $this->assertSame('list', RegisterView::person_choice('list'));
        $this->assertSame('tiles', RegisterView::person_choice('tiles'));
        foreach (['Tiles', 'grid', ' tiles', null, ['tiles'], 1] as $bad) {
            $this->assertNull(RegisterView::person_choice($bad), var_export($bad, true));
        }
        $this->assertSame('', RegisterView::own('grid'));
        $this->assertSame('tiles', RegisterView::own('tiles'));
    }

    public function testItIsReadFromThePersonsRowAndTheShopsSettings(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-register-view-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('register_view' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_merge(array_keys(require __DIR__ . '/../core/schema_map.php'), ['rpos_migrations']);
        $db->pdo()->exec((string) preg_replace_callback('/"([a-z0-9_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"ospos_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql')));
        foreach ([1 => 'kim', 2 => 'ivan'] as $id => $name) {
            $db->insert('people', ['person_id' => $id, 'first_name' => $name, 'last_name' => 'Test', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('employees', ['username' => $name, 'password' => 'x', 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2]);
        }
        // before migrations/0030 (an OSPOS-shaped file): no column, so every person follows the shop
        \Radiance\AppConfig::set_all(['rpos_register_view' => 'tiles']);
        $this->assertSame('', RegisterView::stored($db, 1));
        $this->assertSame('tiles', RegisterView::of($db, 1));

        rpos_test_live_tables($db);
        $this->assertSame('', (string) $db->value('SELECT register_view FROM {employees} WHERE person_id = 1'), 'the column starts as the shop\'s default');
        // (raw SQL: this Db read the table's columns before the migration added one)
        $db->exec("UPDATE {employees} SET register_view = 'list' WHERE person_id = 1");
        $this->assertSame('list', RegisterView::stored($db, 1));
        $this->assertSame('list', RegisterView::of($db, 1), 'kim\'s own List over the shop\'s Tiles');
        $this->assertSame('tiles', RegisterView::of($db, 2), 'ivan follows the shop');
        \Radiance\AppConfig::set_all([]);
        $this->assertSame('list', RegisterView::of($db, 2), 'no default saved: List');
        $db->exec("UPDATE {employees} SET register_view = 'tiles' WHERE person_id = 2");
        $this->assertSame('tiles', RegisterView::of($db, 2));
        $this->assertSame('', RegisterView::stored($db, 0), 'nobody signed in');
    }

    public function testTheShopsDefaultIsSavedWithConfigurationsGeneralTab(): void
    {
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('config');
        \Radiance\Lang::load('rpos_config');
        require_once __DIR__ . '/../modules/config/lib/Options.php';
        require_once __DIR__ . '/../modules/config/lib/Rules.php';
        $saved = \RposConfig\Rules::general(['rpos_register_view' => 'tiles'], false);
        $this->assertSame([], $saved['errors']);
        $this->assertSame('tiles', $saved['values']['rpos_register_view']);
        $refused = \RposConfig\Rules::general(['rpos_register_view' => 'grid'], false);
        $this->assertArrayHasKey('rpos_register_view', $refused['errors']);
        $this->assertStringContainsString('Register view', $refused['errors']['rpos_register_view']);
        $this->assertArrayNotHasKey('rpos_register_view', \RposConfig\Rules::general([], false)['values'], 'not posted: the stored value stays');
    }
}
