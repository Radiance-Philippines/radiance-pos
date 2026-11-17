<?php
use Radiance\Auth;
use Radiance\RadianceIdCache;
use Radiance\RadianceIdDecide;
use Radiance\RadianceIdOutbox;

require_once __DIR__ . '/IamP3Case.php';
require_once dirname(__DIR__) . '/tools/staging-sanitize.php';

/*
 * A staging copy of a retired shop (radiance-flow#16; owner/PM, 2026-11-17): the copied .env says RADIANCE_ID=retired and the
 * file says retired_at, with the markers in employees. After tools/staging-sanitize.php and with RPOS_STAGING=1 the shop
 * makes NO call to Radiance ID and signs in with the staging password (the stand-in of IamP3Case logs every call it gets).
 */
final class StagingIamTest extends IamP3Case
{
    private mixed $env;

    protected function setUp(): void
    {
        parent::setUp();
        $this->env = $GLOBALS['rpos_env'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->env === null) {
            unset($GLOBALS['rpos_env']);
        } else {
            $GLOBALS['rpos_env'] = $this->env;
        }
        parent::tearDown();
    }

    public function test_a_retired_shops_copy_signs_in_with_the_staging_password_and_asks_nobody(): void
    {
        $db = $this->retired_db();
        // as copied: retired, markers, Radiance ID asked for everything
        $this->assertTrue(RadianceIdCache::is_retired($db));
        $hash = password_hash('staging-pw', PASSWORD_BCRYPT, ['cost' => 4]);
        $done = rpos_staging_sanitize($db->pdo(), $hash, 'shop_');
        $this->assertGreaterThan(0, $done['iam']);
        $this->assertNull(RadianceIdCache::state($db)['retired_at']);
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_cache}'), 'the sealed hashes are gone');
        $this->assertSame(0, (int) $db->value("SELECT COUNT(*) FROM {employees} WHERE password = :m", ['m' => RadianceIdCache::MARKER]));

        // JVM's .env: RADIANCE_ID=retired (not forced by the test hooks: the real env path), plus the staging marker
        RadianceIdDecide::use_mode(null);
        RadianceIdOutbox::use_switch(null);
        $GLOBALS['rpos_env'] = ['RADIANCE_ID' => 'retired', 'RPOS_STAGING' => '1', 'BASE_URL' => 'https://x.example/s/'];
        $calls = count($this->calls());
        $checks = (int) $this->state()->query('SELECT COUNT(*) FROM checks')->fetchColumn();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

        $this->assertSame('off', RadianceIdDecide::effective($db));
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, 'olivia', 'staging-pw'));
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'staging-pw'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'olivia', 'olivia-pw'), 'the production password no longer works');
        $this->assertNull(Auth::how(), 'Radiance ID had nothing to do with it');
        $this->assertSame($calls, count($this->calls()), 'no call reached Radiance ID');
        $this->assertSame($checks, (int) $this->state()->query('SELECT COUNT(*) FROM checks')->fetchColumn(), 'no check either');
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_outbox}'));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_compare}'));
    }
}
