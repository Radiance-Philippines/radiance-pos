<?php
use PHPUnit\Framework\TestCase;

/*
 * Certified Radiance (#162, core/Certification): the roles a person is offered (their screens), the tutorials watched
 * to the end, the exam's draw (10 of the role's questions, choices in a new order), its score (8 to pass), the hour
 * before another try, the certificate; and the question bank itself (15 a role, 21 for the manager, 4 choices, both
 * languages, the shop's Taglish words). The manager's course and exam have the shop's Settings tabs again, never Tax,
 * Stock or Setup (#329; owner, 2026-11-12: "Yes, put them back"), and a badge earned before keeps.
 */
require_once __DIR__ . '/PeopleShopTest.php';

final class CertificationTest extends TestCase
{
    private const BANNED = ['/\binventor(y|ies)\b/iu', '/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\brows?\b/iu', '/kustomer/iu', '/\bkawani\b/iu'];

    protected function setUp(): void
    {
        Radiance\AppConfig::set_all([]);
    }

    public function test_the_bank_has_its_questions_a_role_in_both_languages(): void
    {
        $bank = Radiance\Certification::bank();
        $this->assertSame(array_keys(Radiance\Certification::ROLES), array_keys($bank));
        foreach ($bank as $role => $questions) {
            // 15 a role; the manager's 15 and one for each of the shop's Settings tutorials (#329)
            $this->assertCount($role === 'manager' ? 21 : 15, $questions, $role);
            $this->assertGreaterThan(Radiance\Certification::ASKED, count($questions), $role . ': more than an exam asks');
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

    /** The Settings tutorials of the shop's tabs (Tutorials::SETTINGS_TABS on SettingsTabs::SHOP) and of Radiance support's */
    private static function settings_tutorials(): array
    {
        $shop = array_keys(array_filter(Radiance\Tutorials::SETTINGS_TABS, static fn (string $tab): bool => in_array($tab, Radiance\SettingsTabs::SHOP, true)));
        $support = array_keys(array_filter(Radiance\Tutorials::SETTINGS_TABS, static fn (string $tab): bool => in_array($tab, Radiance\SettingsTabs::SUPPORT, true)));

        return [$shop, $support];
    }

    public function test_the_manager_course_and_exam_have_the_shops_settings_tabs_and_never_tax_stock_or_setup(): void
    {
        [$shop, $support] = self::settings_tutorials();
        // the shop's tabs that have a tutorial: Information, General, Language and region, Receipt, Invoice, Reward
        // (Barcode, Table, Time clock and E-wallets have none); Radiance support's: Tax (BIR setup) and Setup (Email)
        $this->assertEqualsCanonicalizing(['settings-info', 'settings-cash', 'settings-payments', 'settings-receipt', 'settings-invoice', 'settings-reward'], $shop);
        $this->assertEqualsCanonicalizing(['bir-setup', 'settings-email'], $support);
        $course = Radiance\Certification::ROLES['manager'];
        $this->assertSame(['settings-info', 'settings-cash', 'settings-payments', 'settings-receipt', 'settings-invoice', 'settings-reward'],
            array_values(array_intersect($course, $shop)), 'in the course, in Settings\' order');
        $this->assertSame([], array_values(array_intersect($course, $support)), 'never Tax or Setup');
        $this->assertSame([], array_values(array_intersect($course, Radiance\Tutorials::SYSTEM_ONLY)), 'never what only Radiance support changes');
        foreach ($course as $id) {
            $tab = Radiance\Tutorials::SETTINGS_TABS[$id] ?? null;
            if ($tab !== null) {
                $this->assertContains($tab, Radiance\SettingsTabs::SHOP, $id . ': a shop\'s tab');
                $this->assertNotContains($tab, ['tax', 'stock', 'system', 'system_info', 'email', 'integrations', 'license'], $id);
            }
        }
        // the course's earlier tutorials as they were
        $this->assertSame(['reports', 'heatmap', 'cash-check', 'bir-z', 'bir-books', 'employees', 'expenses', 'activity-log', 'nte', 'backup', 'customers', 'home-cards'],
            array_values(array_diff($course, $shop)));

        // the exam: a question on each of them, none on Tax, Stock or Setup
        $sources = array_column(Radiance\Certification::bank()['manager'], 'source');
        foreach ($shop as $id) {
            $this->assertContains($id, $sources, $id . ': asked in the exam');
        }
        foreach ($sources as $source) {
            $tab = Radiance\Tutorials::SETTINGS_TABS[$source] ?? null;
            $this->assertTrue($tab === null || in_array($tab, Radiance\SettingsTabs::SHOP, true), $source);
        }
        // the words of today's screens, in both languages; never the old names (Configuration, Localization)
        foreach (Radiance\Certification::bank()['manager'] as $q) {
            if (in_array($q['source'], $shop, true)) {
                foreach (array_merge([$q['en']['q']], $q['en']['choices'], [$q['tl']['q']], $q['tl']['choices']) as $text) {
                    $this->assertDoesNotMatchRegularExpression('/Configuration|Localization|Permissions tab/i', $text, $q['id']);
                }
            }
        }
        // the tutorials' own words in both languages, the same keys in the same order
        $keys = static function (string $code): array {
            preg_match_all('/^\$lang\["([^"]+)"\]/m', (string) file_get_contents(__DIR__ . '/../language/' . $code . '/rpos_tutorials_lang.php'), $m);

            return $m[1];
        };
        $this->assertSame($keys('en-US'), $keys('tl-PH'));
        foreach ($shop as $id) {
            foreach (['_title', '_lead', '_steps'] as $part) {
                $this->assertContains(Radiance\Tutorials::key($id) . $part, $keys('en-US'), $id . $part);
            }
        }
    }

    public function test_a_badge_earned_before_the_settings_tutorials_came_back_stays(): void
    {
        [$db, $file] = rpos_people_test_shop('certification-329');
        try {
            Radiance\Support::forget();
            [$shop] = self::settings_tutorials();
            $now = '2026-11-12 09:00:00';
            // the admin (2): Settings, so the shop's Settings tutorials are in their manager course now
            $required = Radiance\Certification::roles($db, 2)['manager'];
            foreach ($shop as $id) {
                $this->assertContains($id, $required, $id . ': in the training');
            }
            $before = array_values(array_diff($required, $shop));
            // certified on the course as it was (its tutorials watched, the exam passed), before #329
            foreach ($before as $id) {
                Radiance\Certification::mark_watched($db, 2, $id, $now);
            }
            $keep = static fn (array $list): array => $list;
            $attempt = Radiance\Certification::start($db, 2, 'manager', $now, $keep);
            [, $paper] = Radiance\Certification::attempt($db, $attempt);
            $answers = [];
            foreach ($paper as [$q, $order]) {
                $answers[$q['id']] = (string) array_search((int) $q['answer'], $order, true);
            }
            $this->assertSame([10, 10, true], Radiance\Certification::finish($db, 2, $attempt, $answers, '2026-11-12 09:10:00'));
            $status = Radiance\Certification::status($db, 2, 'manager', '2026-11-12 10:00:00');
            $this->assertSame('2026-11-12 09:10:00', $status['certified']['earned_at'] ?? null, 'the badge stays');
            $this->assertSame([count($before), count($required)], [$status['done'], $status['total']], 'the new tutorials to watch, the badge kept');
            $this->assertFalse($status['can_take'], 'no exam again');
            $this->assertSame(['manager'], array_keys(Radiance\Certification::certificates($db, 2)));
            $this->assertSame([2 => ['manager']], Radiance\Certification::all_certificates($db));

            // someone not yet certified: the exam opens once the Settings tutorials are watched too
            $db->exec('DELETE FROM {rpos_certificates}');
            $db->exec('DELETE FROM {rpos_cert_attempts}');
            $this->assertFalse(Radiance\Certification::status($db, 2, 'manager', $now)['can_take'], 'not before the Settings tutorials');
            foreach ($shop as $id) {
                Radiance\Certification::mark_watched($db, 2, $id, $now);
            }
            $this->assertTrue(Radiance\Certification::status($db, 2, 'manager', $now)['can_take']);
            // a draw can ask about them (here the last ten: the six Settings questions among them)
            $reverse = static fn (array $list): array => array_reverse($list);
            [, $paper] = Radiance\Certification::attempt($db, Radiance\Certification::start($db, 2, 'manager', $now, $reverse));
            $asked = array_map(static fn (array $item): string => (string) $item[0]['source'], $paper);
            $this->assertCount(10, $asked);
            $this->assertSame([], array_values(array_diff($shop, $asked)), 'each Settings tutorial asked about');
        } finally {
            Radiance\Support::forget();
            rpos_people_test_drop($file);
        }
    }
}
