<?php
use PHPUnit\Framework\TestCase;
use Radiance\Training;

/*
 * The free training's request and Radiance's answer (#104, core/Training): what the form must say, the files each side
 * writes (the POS the request, the admin the answer), one open request at a time, and taking one back while it waits.
 */
final class TrainingTest extends TestCase
{
    private string $home;
    private const BRANCHES = [1 => 'stock', 3 => 'Lipa'];

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-training-' . bin2hex(random_bytes(4));
        mkdir($this->home, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    private static function form(array $over = []): array
    {
        return $over + [
            'dates' => [['date' => '2026-10-30', 'time' => 'afternoon'], ['date' => '', 'time' => 'any'], ['date' => '2026-11-03', 'time' => 'morning']],
            'location_id' => '3',
            'address' => "Unit 1 MRA Bldg.\nLipa City",
            'participants' => '6',
            'tracks' => ['', 'owner', 'cashier'],
            'contact_name' => '  Ana   Reyes ',
            'contact_phone' => '0917 123 4567',
            'notes' => "May parking sa likod.\r\nSalamat po",
        ];
    }

    public function test_a_good_request(): void
    {
        [$fields, $errors] = Training::check(self::form(), self::BRANCHES, '2026-10-27');
        $this->assertSame([], $errors);
        $this->assertSame([['date' => '2026-10-30', 'time' => 'afternoon'], ['date' => '2026-11-03', 'time' => 'morning']], $fields['dates'], 'the empty second date is left out');
        $this->assertSame([3, 'Lipa', 6], [$fields['location_id'], $fields['branch'], $fields['participants']]);
        $this->assertSame(['cashier', 'owner'], $fields['tracks'], 'in the lessons\' own order, the unticked box\'s "" dropped');
        $this->assertSame('Ana Reyes', $fields['contact_name']);
        $this->assertSame("May parking sa likod.\nSalamat po", $fields['notes']);
        $this->assertSame('Unit 1 MRA Bldg. Lipa City', $fields['address'], 'one line, as the admin lists it');
    }

    public function test_what_the_form_must_say(): void
    {
        $error = static fn (array $over): array => Training::check(self::form($over), self::BRANCHES, '2026-10-27')[1];
        $this->assertSame(['dates_0' => 'rpos_training_date_required'], $error(['dates' => [['date' => '', 'time' => 'any']]]));
        $this->assertSame(['dates_0' => 'rpos_training_date_range'], $error(['dates' => [['date' => '2026-10-27', 'time' => 'any']]]), 'today is too soon');
        $this->assertSame(['dates_0' => 'rpos_training_date_range'], $error(['dates' => [['date' => '2027-01-26', 'time' => 'any']]]), 'more than 90 days ahead');
        $this->assertSame([], $error(['dates' => [['date' => '2027-01-25', 'time' => 'any']]]), 'the 90th day');
        $this->assertSame(['dates_1' => 'rpos_training_date_invalid'], $error(['dates' => [['date' => '2026-10-30', 'time' => 'any'], ['date' => '2026-02-30', 'time' => 'any']]]));
        $this->assertSame(['location_id' => 'rpos_training_branch_required'], $error(['location_id' => '2']), 'an archived or unknown branch');
        $this->assertSame(['address' => 'rpos_training_address_required'], $error(['address' => "  \n "]));
        foreach (['0', '51', 'six', '-1', '2.5'] as $n) {
            $this->assertSame(['participants' => 'rpos_training_participants_range'], $error(['participants' => $n]), $n);
        }
        $this->assertSame(['tracks' => 'rpos_training_tracks_required'], $error(['tracks' => ['', 'everything']]));
        $this->assertSame(['contact_name' => 'rpos_training_contact_required'], $error(['contact_name' => ' ']));
        $this->assertSame(['contact_phone' => 'rpos_training_phone_invalid'], $error(['contact_phone' => 'ewrwerew']), 'strict, as the setup\'s');
        $this->assertSame(['notes' => 'rpos_training_too_long'], $error(['notes' => str_repeat('a', 1001)]));
        $this->assertSame('morning', Training::check(self::form(['dates' => [['date' => '2026-10-30', 'time' => 'morning'], ['date' => '2026-10-30', 'time' => 'morning']]]), self::BRANCHES, '2026-10-27')[0]['dates'][0]['time']);
        $this->assertCount(1, Training::check(self::form(['dates' => [['date' => '2026-10-30', 'time' => 'morning'], ['date' => '2026-10-30', 'time' => 'morning']]]), self::BRANCHES, '2026-10-27')[0]['dates'], 'the same slot twice is once');
        $this->assertSame('any', Training::check(self::form(['dates' => [['date' => '2026-10-30', 'time' => 'midnight']]]), self::BRANCHES, '2026-10-27')[0]['dates'][0]['time']);
        $this->assertSame([null, ['dates_0' => 'rpos_training_date_required', 'location_id' => 'rpos_training_branch_required', 'address' => 'rpos_training_address_required', 'participants' => 'rpos_training_participants_range', 'tracks' => 'rpos_training_tracks_required', 'contact_name' => 'rpos_training_contact_required', 'contact_phone' => 'rpos_training_phone_required']],
            Training::check(['dates' => 'x', 'tracks' => 'cashier', 'participants' => ['6']], self::BRANCHES, '2026-10-27'), 'nothing usable posted');
    }

    public function test_the_shop_asks_radiance_answers(): void
    {
        $fields = Training::check(self::form(), self::BRANCHES, '2026-10-27')[0];
        $now = new DateTimeImmutable('2026-10-27 14:05:01', new DateTimeZone('Asia/Manila'));
        $saved = Training::save($this->home, 'lr', 'LR Pharmacy', $fields, ['person_id' => 2, 'name' => 'Ana Reyes'], $now);
        $this->assertMatchesRegularExpression(Training::ID, $saved['id']);
        $this->assertStringStartsWith('20261027T140501-', $saved['id']);
        $file = $this->home . '/run/training/lr/' . $saved['id'] . '.json';
        $this->assertFileExists($file);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname($file))), -4));
        $kept = json_decode((string) file_get_contents($file), true);
        $this->assertSame(['lr', 'LR Pharmacy', 'Lipa', '2026-10-27T14:05:01+08:00', 2, null], [$kept['slug'], $kept['company'], $kept['branch'], $kept['requested_at'], $kept['requested_by']['person_id'], $kept['cancelled_at']]);
        $this->assertSame([], glob(dirname($file) . '/*.tmp') ?: [], 'written whole, then moved in');

        $this->assertSame('new', Training::open($this->home, 'lr')['status']);
        $this->assertNull(Training::save($this->home, 'lr', 'LR Pharmacy', $fields, ['person_id' => 2, 'name' => 'Ana Reyes'], $now), 'one open request at a time');

        // Radiance's answer (the admin's file)
        $answer = dirname($file) . '/' . $saved['id'] . '.status.json';
        file_put_contents($answer, json_encode(['status' => 'scheduled', 'at' => '2026-10-30 14:00', 'note' => 'Si Bassi ang darating.', 'set_at' => '2026-10-27T15:00:00+08:00']));
        $open = Training::open($this->home, 'lr');
        $this->assertSame(['scheduled', '2026-10-30 14:00', 'Si Bassi ang darating.'], [$open['status'], $open['at'], $open['note']]);
        $this->assertFalse(Training::cancel($this->home, 'lr', $saved['id'], 2, $now), 'answered: taken back with Radiance only');
        file_put_contents($answer, json_encode(['status' => 'scheduled', 'at' => 'next week']));
        $this->assertSame('new', Training::open($this->home, 'lr')['status'], 'a schedule without a proper time is not one');
        file_put_contents($answer, json_encode(['status' => 'done', 'at' => '2026-10-30 14:00']));
        $this->assertNull(Training::open($this->home, 'lr'));
        $this->assertSame('done', Training::all($this->home, 'lr')[0]['status']);

        // done: a new one may be asked for, and is listed first
        $second = Training::save($this->home, 'lr', 'LR Pharmacy', $fields, ['person_id' => 2, 'name' => 'Ana Reyes'], $now->modify('+1 day'));
        $this->assertSame([$second['id'], $saved['id']], array_column(Training::all($this->home, 'lr'), 'id'));
        $this->assertTrue(Training::cancel($this->home, 'lr', $second['id'], 4, $now->modify('+1 day')), 'still waiting: taken back');
        $this->assertSame('cancelled', Training::all($this->home, 'lr')[0]['status']);
        $this->assertSame(4, Training::all($this->home, 'lr')[0]['cancelled_by']);
        $this->assertFalse(Training::cancel($this->home, 'lr', $second['id'], 4, $now), 'once');
        $this->assertNull(Training::open($this->home, 'lr'));
    }

    public function test_nothing_outside_the_shops_own_folder(): void
    {
        foreach (['../lr', 'LR', 'lr/x', '', 'l r'] as $slug) {
            $this->assertNull(Training::dir($this->home, $slug), $slug);
            $this->assertSame([], Training::all($this->home, $slug));
            $this->assertNull(Training::save($this->home, $slug, 'X', [], ['person_id' => 1, 'name' => 'X'], new DateTimeImmutable()), $slug);
        }
        $this->assertFalse(Training::cancel($this->home, 'lr', '../../tenants/lr/pos', 1, new DateTimeImmutable()));
        mkdir($this->home . '/run/training/lr', 0700, true);
        file_put_contents($this->home . '/run/training/lr/notes.json', '{"id":"x"}');
        file_put_contents($this->home . '/run/training/lr/20261027T140501-abcdef.json', '{not json');
        $this->assertSame([], Training::all($this->home, 'lr'), 'a file that is not a request, or not one at all, is skipped');
        $this->assertSame(['new', null, ''], array_values(array_intersect_key(Training::with_answer(['id' => 'x'], ['status' => 'deleted', 'at' => '2026-10-30 14:00']), array_flip(['status', 'at', 'note']))), 'an answer that is not one');
    }
}
