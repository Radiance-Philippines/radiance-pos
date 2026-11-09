<?php
use PHPUnit\Framework\TestCase;

/*
 * Certified Radiance (#162, core/Certification): the roles a person is offered (their screens), the tutorials watched
 * to the end, the exam's draw (10 of the role's questions, choices in a new order), its score (8 to pass), the hour
 * before another try, the certificate; and the question bank itself (15 a role, 4 choices, both languages, the shop's
 * Taglish words).
 */
require_once __DIR__ . '/PeopleShopTest.php';

final class CertificationTest extends TestCase
{
    private const BANNED = ['/\binventor(y|ies)\b/iu', '/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\brows?\b/iu', '/kustomer/iu', '/\bkawani\b/iu'];

    protected function setUp(): void
    {
        Radiance\AppConfig::set_all([]);
    }

    public function test_the_bank_has_fifteen_questions_a_role_in_both_languages(): void
    {
        $bank = Radiance\Certification::bank();
        $this->assertSame(array_keys(Radiance\Certification::ROLES), array_keys($bank));
        foreach ($bank as $role => $questions) {
            $this->assertCount(15, $questions, $role);
            $ids = [];
            foreach ($questions as $q) {
                $ids[] = $q['id'];
                $this->assertContains($q['source'], Radiance\Certification::ROLES[$role], $q['id'] . ': from the role\'s own tutorials');
                $this->assertNotContains($q['source'], Radiance\Tutorials::SYSTEM_ONLY, $q['id'] . ': never about what only Radiance support changes (#275)');
                foreach (['en', 'tl'] as $lang) {
                    $this->assertNotSame('', trim($q[$lang]['q']), $q['id']);
                    $this->assertCount(4, $q[$lang]['choices'], $q['id'] . ' ' . $lang);
                }
                $this->assertArrayHasKey((int) $q['answer'], $q['en']['choices']);
                foreach (array_merge([$q['tl']['q']], $q['tl']['choices']) as $text) {
                    foreach (self::BANNED as $re) {
                        $this->assertDoesNotMatchRegularExpression($re, $text, $q['id']);
                    }
                }
            }
            $this->assertSame(count($ids), count(array_unique($ids)), $role . ': each id once');
        }
    }

    public function test_watched_to_the_end_then_ten_questions_eight_to_pass_and_an_hour_before_another_try(): void
    {
        [$db, $file] = rpos_people_test_shop('certification');
        try {
            // the admin (2) has Sales and Settings: cashier and manager; the shop has no Receivings screen: no inventory
            $roles = Radiance\Certification::roles($db, 2);
            $this->assertSame(['cashier', 'manager'], array_keys($roles));
            $required = $roles['cashier'];
            $this->assertNotContains('transfer', $required, 'one branch: no transfer tutorial');
            $now = '2026-10-29 09:00:00';
            $status = Radiance\Certification::status($db, 2, 'cashier', $now);
            $this->assertFalse($status['can_take'], 'nothing watched yet');
            foreach ($required as $id) {
                Radiance\Certification::mark_watched($db, 2, $id, $now);
            }
            Radiance\Certification::mark_watched($db, 2, $required[0], '2026-10-29 10:00:00');
            $this->assertSame($now, Radiance\Certification::watched($db, 2)[$required[0]], 'kept once, the first time');
            $status = Radiance\Certification::status($db, 2, 'cashier', $now);
            $this->assertSame([count($required), count($required)], [$status['done'], $status['total']]);
            $this->assertTrue($status['can_take']);

            // a draw: the identity shuffle takes the first ten, choices in their stored order
            $keep = static fn (array $list): array => $list;
            $attempt = Radiance\Certification::start($db, 2, 'cashier', $now, $keep);
            [, $paper] = Radiance\Certification::attempt($db, $attempt);
            $this->assertCount(10, $paper);
            $this->assertSame(Radiance\Certification::status($db, 2, 'cashier', $now)['open_attempt'], $attempt, 'an open exam is shown again, never redrawn');
            // 7 right: not yet, and the next try an hour later
            $answers = [];
            foreach ($paper as $n => [$q, $order]) {
                $right = array_search((int) $q['answer'], $order, true);
                $answers[$q['id']] = (string) ($n < 7 ? $right : ($right + 1) % 4);
            }
            $this->assertSame([7, 10, false], Radiance\Certification::finish($db, 2, $attempt, $answers, '2026-10-29 09:10:00'));
            $this->assertNull(Radiance\Certification::finish($db, 2, $attempt, $answers, '2026-10-29 09:11:00'), 'scored once');
            $later = Radiance\Certification::status($db, 2, 'cashier', '2026-10-29 09:40:00');
            $this->assertFalse($later['can_take']);
            $this->assertSame('2026-10-29 10:10:00', $later['next_try']);
            $this->assertTrue(Radiance\Certification::status($db, 2, 'cashier', '2026-10-29 10:10:01')['can_take']);

            // choices in a new order (reversed): 8 right is the badge
            $reverse = static fn (array $list): array => array_reverse($list);
            $attempt = Radiance\Certification::start($db, 2, 'cashier', '2026-10-29 10:20:00', $reverse);
            [, $paper] = Radiance\Certification::attempt($db, $attempt);
            $answers = [];
            foreach ($paper as $n => [$q, $order]) {
                $this->assertSame([3, 2, 1, 0], $order);
                $right = array_search((int) $q['answer'], $order, true);
                $answers[$q['id']] = (string) ($n < 8 ? $right : ($right + 1) % 4);
            }
            $this->assertNull(Radiance\Certification::finish($db, 3, $attempt, $answers, '2026-10-29 10:30:00'), "not someone else's exam");
            $this->assertSame([8, 10, true], Radiance\Certification::finish($db, 2, $attempt, $answers, '2026-10-29 10:30:00'));
            $this->assertSame(['cashier'], array_keys(Radiance\Certification::certificates($db, 2)));
            $this->assertSame([2 => ['cashier']], Radiance\Certification::all_certificates($db));
            $done = Radiance\Certification::status($db, 2, 'cashier', '2026-10-29 10:31:00');
            $this->assertFalse($done['can_take'], 'certified: no exam again');
            $this->assertSame('2026-10-29 10:30:00', $done['certified']['earned_at']);
        } finally {
            rpos_people_test_drop($file);
        }
    }
}
