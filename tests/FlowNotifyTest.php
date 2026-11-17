<?php
use PHPUnit\Framework\TestCase;
use Radiance\Flow\Client;
use Radiance\Flow\Config;
use Radiance\Flow\Notify;
use RposConfig\Store;

/*
 * POS tells Flow when it changes what the admin mirrors (radiance-flow#15, core/Flow/Notify): the employee and settings
 * writes ask for a dispatch of posv3.admin.shop-access-emails / posv3.shop.apply-settings for this shop, sent once per
 * request after the response, with the coalescing JobSpec; a failure never throws; the switch is run/flow.json's
 * "dispatch_on_write" (off by default).
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_rules.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_store.php';
require_once __DIR__ . '/../modules/config/lib/Options.php';
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/config/lib/Crypt.php';
require_once __DIR__ . '/../modules/config/lib/Rules.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';

final class FlowNotifyTest extends TestCase
{
    private Db $db;
    private string $file;
    /** @var list<array<string, mixed>> the Jobs/Dispatch bodies Flow was sent */
    private array $calls = [];
    private int $status = 200;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('flow_notify');
        $this->calls = [];
        $this->status = 200;
        Notify::use_for_tests('demo', new Client('https://flow.test', 'tok', function (string $url, string $body): array {
            $this->calls[] = ['url' => $url] + json_decode($body, true);

            return [$this->status, $this->status === 200 ? '{"job":{"id":"j1"}}' : '{"code":"unavailable","message":"down"}'];
        }));
    }

    protected function tearDown(): void
    {
        Notify::use_for_tests(null);
        Db::disconnect('flow_notify');
        rpos_people_test_drop($this->file);
    }

    private function person(): array
    {
        return People_rules::parse(['first_name' => 'Ana', 'last_name' => 'Cruz'], true)['person'];
    }

    /** @return list<string> the job names sent, in order */
    private function names(): array
    {
        return array_column(array_column($this->calls, 'spec'), 'name');
    }

    public function testSavingAnEmployeeDispatchesTheAccessRefreshOnce(): void
    {
        $store = new Employee_store($this->db);
        $store->save(3, $this->person(), ['username' => 'rosvil21'], ['home' => 'both']);
        $store->save(4, $this->person(), ['username' => 'johanna'], ['home' => 'both']);
        $this->assertSame([], $this->calls, 'nothing in the request itself');
        $this->assertSame(1, Notify::flush(), 'two saves, one job');
        $this->assertSame('https://flow.test/radiance.flow.v1.Jobs/Dispatch', $this->calls[0]['url']);
        $this->assertSame(['posv3.admin.shop-access-emails'], $this->names());
        $this->assertSame('posv3.admin.shop-access-emails:demo', $this->calls[0]['spec']['uniqueKey']);
        $this->assertSame(['shop' => 'demo'], $this->calls[0]['spec']['params']);
        $this->assertSame(0, Notify::flush(), 'sent once');
    }

    public function testDeletingEmployeesAndChangingLocationsAskForTheSameRefresh(): void
    {
        (new Employee_store($this->db))->delete([4]);
        $this->assertSame(1, Notify::flush());
        // the fixture has no receivings module (a location's permissions are made for it)
        $this->db->pdo()->exec("INSERT INTO shop_modules (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_receivings', 'module_receivings_desc', 30, 'receivings')");
        Store::save_locations($this->db, [['id' => 1, 'name' => 'stock'], ['id' => null, 'name' => 'shelf']]);
        $this->assertSame(1, Notify::flush());
        $this->assertSame(['posv3.admin.shop-access-emails', 'posv3.admin.shop-access-emails'], $this->names());
    }

    public function testSavingSettingsDispatchesTheSettingsRefreshForThisShop(): void
    {
        Store::save_config($this->db, ['company' => 'Pharmacy A']);
        Store::save_config($this->db, ['company' => 'Pharmacy B']);
        $this->assertSame(1, Notify::flush());
        $spec = $this->calls[0]['spec'];
        $this->assertSame('posv3.shop.apply-settings', $spec['name']);
        $this->assertSame('posv3.shop.apply-settings:demo', $spec['uniqueKey']);
        $this->assertSame(['shop' => 'demo'], $spec['params']);
        $this->assertTrue($spec['coalesce']);
        $this->assertSame(3, $spec['maxAttempts']);
        $this->assertSame(120, $spec['timeoutS']);
        $this->assertSame('posv3', $spec['queue']);
    }

    public function testBothKindsInOneRequestAreTwoJobs(): void
    {
        Store::save_config($this->db, ['company' => 'X']);
        (new Employee_store($this->db))->save(3, $this->person(), ['username' => 'rosvil21'], ['home' => 'both']);
        $this->assertSame(2, Notify::flush());
        $this->assertEqualsCanonicalizing(['posv3.shop.apply-settings', 'posv3.admin.shop-access-emails'], $this->names());
    }

    public function testAFailedDispatchNeverThrowsIntoTheRequest(): void
    {
        $this->status = 503;
        Store::save_config($this->db, ['company' => 'X']);
        $this->assertSame(0, Notify::flush());
        $this->assertCount(1, $this->calls);
        $this->assertSame('X', (string) $this->db->value("SELECT value FROM {app_config} WHERE `key` = 'company'"), 'the save itself stands');
    }

    public function testSwitchedOffMeansNoDispatch(): void
    {
        Notify::use_for_tests('demo', null);
        Store::save_config($this->db, ['company' => 'X']);
        (new Employee_store($this->db))->save(3, $this->person(), ['username' => 'rosvil21'], ['home' => 'both']);
        $this->assertSame(0, Notify::flush());
        $this->assertSame([], $this->calls);
    }

    public function testTheSwitchIsFlowJsonsDispatchOnWriteAndOffByDefault(): void
    {
        $base = ['url' => 'https://live.example.com:8443', 'token' => 't', 'runner_secret' => 'runner-secret-0123456789abcdef'];
        $this->assertFalse(Config::fromArray($base)->dispatch_on_write);
        $this->assertFalse(Config::fromArray($base + ['dispatch_on_write' => 'yes'])->dispatch_on_write);
        $this->assertFalse(Config::fromArray($base + ['dispatch_on_write' => false])->dispatch_on_write);
        $this->assertTrue(Config::fromArray($base + ['dispatch_on_write' => true])->dispatch_on_write);
        $this->assertNull(Config::fromArray(['dispatch_on_write' => true]), 'no valid flow.json, no Flow');
    }
}
