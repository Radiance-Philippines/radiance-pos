<?php
use PHPUnit\Framework\TestCase;
use Radiance\RadianceIdBans;
use Radiance\RadianceIdDecide;

/**
 * Aikido (Improper Access Control): RadianceIdDecide::judge's fallback after an unexpected error (the shop's own password
 * decides) never lets in a person the shop's ban list names, read before the error or again after it. Its own small
 * shop file, no Radiance ID: the error comes from the check's own throttle table.
 */
final class RadianceIdDecideBanTest extends TestCase
{
    private string $file = '';
    private ?Db $db = null;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-decide-ban-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('decideban', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $pdo = $this->db->pdo();
        $pdo->exec('CREATE TABLE shop_rpos_iam_banned (person_id INTEGER PRIMARY KEY, since INTEGER NOT NULL, how TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE shop_rpos_iam_decide (id INTEGER PRIMARY KEY)');
        // the throttle's table without its columns: reading it fails after the ban list was read
        $pdo->exec('CREATE TABLE shop_rpos_iam_mismatch (id INTEGER PRIMARY KEY)');
        RadianceIdBans::forget();
        RadianceIdDecide::use_mode(RadianceIdDecide::DECIDE);
    }

    protected function tearDown(): void
    {
        RadianceIdDecide::use_mode(null);
        RadianceIdBans::forget();
        $this->db = null;
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $f) {
            @unlink($f);
        }
    }

    public function test_an_error_after_the_ban_list_was_read_still_refuses_a_banned_person(): void
    {
        $this->db->pdo()->exec("INSERT INTO shop_rpos_iam_banned VALUES (3, 1, 'list')");
        $this->assertSame([false, RadianceIdDecide::HOW_BANNED], RadianceIdDecide::judge($this->db, 'carla', 'right-password', true, 3, 2, 'web', 1793430000));
    }

    public function test_an_error_lets_the_shops_own_password_decide_for_anyone_else(): void
    {
        $this->assertSame([true, 'local fallback (unreachable)'], RadianceIdDecide::judge($this->db, 'carla', 'right-password', true, 3, 2, 'web', 1793430000));
        $this->assertSame([false, 'local fallback (unreachable)'], RadianceIdDecide::judge($this->db, 'carla', 'wrong-password', false, 3, 2, 'web', 1793430000));
    }
}
