<?php
namespace Radiance;

/**
 * Certified Radiance Cashier / Inventory / Manager (#162; owner, 2026-10-29: "mas ok per user sa profile meron be a
 * certified radiance cashier / inventory / manager", "para makuha yung badge kelangan matapos nila yung tutorial /
 * training vids. na curated per role", "then may exam"). The owner's dialog: a tutorial counts once it is watched to
 * its end (the player tells, skipping to the end does not count); the exam is 10 questions, 8 to pass, in the person's
 * language, a new draw and order each time, again an hour after a fail; the badge shows on the profile, the people
 * card and the chat, in Employees, and as a certificate to print.
 * A role's training is its curated tutorials (ROLES) the person may watch (Tutorials::for_person: their screens, the
 * shop's), and a role is offered only to someone with its screen (KEY). Nobody needs a badge to work.
 * The questions: certification_questions.json beside this file (role => its questions, 15 a role and 21 for the manager
 * since #329, each with its English and Taglish words, the right choice's index); the tables: migrations/0023.
 * A certificate is kept as earned (rpos_certificates): a course that gains tutorials later never takes a badge back,
 * it only asks more of whoever has not passed yet.
 */
final class Certification
{
    /**
     * The manager's training leaves out what only Radiance support changes (posting a notice, the Tax and Email tabs:
     * Tutorials::SYSTEM_ONLY; owner, 2026-11-09) and checks the cash counts too (cash-check). The shop's own Settings
     * tabs are anyone's with Settings again (core/SettingsTabs, #320), so their tutorials are back in this training and
     * their questions in its exam (#329; owner, 2026-11-12: "Yes, put them back"), in Settings' order: Information,
     * General (the opening cash), Language and region (the payment buttons), Receipt, Invoice, Reward
     * (Tutorials::SETTINGS_TABS on core/SettingsTabs::SHOP; Barcode, Table, Time clock and E-wallets have no tutorial).
     * Tax, Stock and Setup stay out
     */
    public const ROLES = [
        'cashier' => ['benta', 'sc-pwd', 'return', 'cash-count', 'suspend', 'void', 'reprint', 'giftcard', 'shortcuts', 'sale-note', 'quote-invoice', 'email-receipt', 'remittance'],
        'inventory' => ['receiving', 'supplier-order', 'receive-order', 'return-to-supplier', 'receiving-fix', 'transfer', 'update-stock', 'new-item', 'barcodes', 'stock-card', 'special-discounts', 'supplier-papers', 'items-import', 'bulk-edit', 'item-kits', 'new-supplier', 'acknowledge'],
        'manager' => ['reports', 'heatmap', 'cash-check', 'bir-z', 'bir-books', 'employees', 'expenses', 'activity-log', 'nte',
            'settings-info', 'settings-cash', 'settings-payments', 'settings-receipt', 'settings-invoice', 'settings-reward', 'backup', 'customers', 'home-cards'],
    ];
    /** the screen a role is about: offered only to someone who has it */
    public const KEY = ['cashier' => 'sales', 'inventory' => 'receivings', 'manager' => 'config'];
    public const ASKED = 10;
    public const PASS = 8;
    /** after a failed exam, the next one this many seconds later */
    public const RETAKE = 3600;
    /** a video counts as watched when this much of it was played (the rest: its first moments, a pause) */
    public const PLAYED = 0.95;

    public static function ready(object $db): bool
    {
        try {
            $db->value('SELECT COUNT(*) FROM {rpos_certificates}');

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The roles offered to the person: role => the tutorials of its training they may watch */
    public static function roles(object $db, int $person_id): array
    {
        $mine = Tutorials::for_person($db, $person_id);
        $out = [];
        foreach (self::ROLES as $role => $ids) {
            if (!Grants::has_module($db, $person_id, self::KEY[$role])) {
                continue;
            }
            $required = array_values(array_intersect($ids, $mine));
            if ($required !== []) {
                $out[$role] = $required;
            }
        }

        return $out;
    }

    /** The tutorials the person watched to the end: id => when */
    public static function watched(object $db, int $person_id): array
    {
        if (!self::ready($db)) {
            return [];
        }
        $out = [];
        foreach ($db->select('SELECT tutorial, watched_at FROM {rpos_tutorial_watched} WHERE person_id = :p', ['p' => $person_id]) as $row) {
            $out[(string) $row['tutorial']] = (string) $row['watched_at'];
        }

        return $out;
    }

    /** A tutorial watched to its end: kept once, the first time */
    public static function mark_watched(object $db, int $person_id, string $tutorial, string $now): void
    {
        $db->exec('INSERT INTO {rpos_tutorial_watched} (person_id, tutorial, watched_at) VALUES (:p, :t, :at) ON CONFLICT (person_id, tutorial) DO NOTHING',
            ['p' => $person_id, 't' => $tutorial, 'at' => $now]);
    }

    /** The person's certificates: role => [earned_at, attempt_id] */
    public static function certificates(object $db, int $person_id): array
    {
        if (!self::ready($db)) {
            return [];
        }
        $out = [];
        foreach ($db->select('SELECT role, earned_at, attempt_id FROM {rpos_certificates} WHERE person_id = :p', ['p' => $person_id]) as $row) {
            if (isset(self::ROLES[(string) $row['role']])) {
                $out[(string) $row['role']] = ['earned_at' => (string) $row['earned_at'], 'attempt_id' => (int) $row['attempt_id']];
            }
        }

        // in ROLES order
        return array_intersect_key(array_merge(array_fill_keys(array_keys(self::ROLES), null), $out), $out);
    }

    /** Everyone's certificates at once (Employees, the chat's people): person_id => list of roles, in ROLES order */
    public static function all_certificates(object $db): array
    {
        if (!self::ready($db)) {
            return [];
        }
        $out = [];
        foreach ($db->select('SELECT person_id, role FROM {rpos_certificates}') as $row) {
            $out[(int) $row['person_id']][] = (string) $row['role'];
        }
        $order = array_flip(array_keys(self::ROLES));
        foreach ($out as &$roles) {
            $roles = array_values(array_filter($roles, static fn (string $r): bool => isset($order[$r])));
            usort($roles, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
        }

        return $out;
    }

    /**
     * Where the person is with a role: its tutorials, how many watched, whether the exam may be taken now (all watched,
     * not certified, no failed exam within the hour), when the next try opens, the certificate
     * @return array{required: list<string>, watched: list<string>, done: int, total: int, certified: ?array, can_take: bool, next_try: ?string, open_attempt: ?int}
     */
    public static function status(object $db, int $person_id, string $role, string $now): array
    {
        $roles = self::roles($db, $person_id);
        $required = $roles[$role] ?? [];
        $watched = array_values(array_intersect($required, array_keys(self::watched($db, $person_id))));
        $certified = self::certificates($db, $person_id)[$role] ?? null;
        $next_try = null;
        $open = null;
        if (self::ready($db)) {
            $last = $db->row('SELECT attempt_id, finished_at, passed FROM {rpos_cert_attempts} WHERE person_id = :p AND role = :r ORDER BY attempt_id DESC LIMIT 1', ['p' => $person_id, 'r' => $role]);
            if ($last !== null && $last['finished_at'] === null) {
                $open = (int) $last['attempt_id'];
            } elseif ($last !== null && (int) $last['passed'] === 0) {
                $at = strtotime((string) $last['finished_at']) + self::RETAKE;
                if ($at > strtotime($now)) {
                    $next_try = date('Y-m-d H:i:s', $at);
                }
            }
        }

        return [
            'required' => $required,
            'watched' => $watched,
            'done' => count($watched),
            'total' => count($required),
            'certified' => $certified,
            'can_take' => $required !== [] && count($watched) === count($required) && $certified === null && $next_try === null,
            'next_try' => $next_try,
            'open_attempt' => $open,
        ];
    }

    /** The question bank: role => list of {id, source, answer, en: {q, choices}, tl: {q, choices}} */
    public static function bank(): array
    {
        static $bank = null;
        if ($bank === null) {
            $data = json_decode((string) @file_get_contents(__DIR__ . '/certification_questions.json'), true);
            $bank = is_array($data) ? $data : [];
        }

        return $bank;
    }

    /**
     * A new exam: ASKED questions of the role drawn at random, each with its choices in a random order; kept as an
     * attempt (an unfinished one is the one shown again, so reloading never draws a kinder set). Returns its id.
     */
    public static function start(object $db, int $person_id, string $role, string $now, ?callable $shuffle = null): int
    {
        $shuffle ??= static function (array $list): array {
            shuffle($list);

            return $list;
        };
        $questions = self::bank()[$role] ?? [];
        $drawn = array_slice($shuffle($questions), 0, self::ASKED);
        $paper = array_map(static fn (array $q): array => ['id' => (string) $q['id'], 'order' => $shuffle(array_keys($q['en']['choices']))], $drawn);

        return (int) $db->insert('rpos_cert_attempts', ['person_id' => $person_id, 'role' => $role, 'questions' => json_encode($paper), 'started_at' => $now]);
    }

    /** An attempt with its questions as drawn: [attempt row, list of [question, order]] or null */
    public static function attempt(object $db, int $attempt_id): ?array
    {
        $row = self::ready($db) ? $db->row('SELECT * FROM {rpos_cert_attempts} WHERE attempt_id = :a', ['a' => $attempt_id]) : null;
        if ($row === null) {
            return null;
        }
        $byid = [];
        foreach (self::bank()[(string) $row['role']] ?? [] as $q) {
            $byid[(string) $q['id']] = $q;
        }
        $paper = [];
        foreach (json_decode((string) $row['questions'], true) ?: [] as $item) {
            if (isset($byid[$item['id']])) {
                $paper[] = [$byid[$item['id']], array_map('intval', (array) $item['order'])];
            }
        }

        return [$row, $paper];
    }

    /**
     * An exam answered: $answers question id => the shown position chosen (0..3). Scored once; PASS or more right is the
     * certificate. Returns [score, asked, passed] or null when it is not this person's open attempt.
     */
    public static function finish(object $db, int $person_id, int $attempt_id, array $answers, string $now): ?array
    {
        $attempt = self::attempt($db, $attempt_id);
        if ($attempt === null || (int) $attempt[0]['person_id'] !== $person_id || $attempt[0]['finished_at'] !== null) {
            return null;
        }
        [$row, $paper] = $attempt;
        $score = 0;
        foreach ($paper as [$q, $order]) {
            $shown = $answers[(string) $q['id']] ?? null;
            if (is_scalar($shown) && ctype_digit((string) $shown) && isset($order[(int) $shown]) && $order[(int) $shown] === (int) $q['answer']) {
                $score++;
            }
        }
        $passed = $score >= self::PASS;
        $db->transaction(static function (object $db) use ($attempt_id, $person_id, $row, $score, $passed, $now): void {
            $db->update('rpos_cert_attempts', ['finished_at' => $now, 'score' => $score, 'passed' => $passed ? 1 : 0], 'attempt_id = :a', ['a' => $attempt_id]);
            if ($passed) {
                $db->exec('INSERT INTO {rpos_certificates} (person_id, role, earned_at, attempt_id) VALUES (:p, :r, :at, :a) ON CONFLICT (person_id, role) DO NOTHING',
                    ['p' => $person_id, 'r' => (string) $row['role'], 'at' => $now, 'a' => $attempt_id]);
            }
        });

        return [$score, count($paper), $passed];
    }
}
