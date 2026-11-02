<?php
require_once __DIR__ . '/Office_rules.php';
require_once __DIR__ . '/Expense_rules.php';

/**
 * Recurring expenses as due reminders (#167; owner, 2026-10-29: "can we add recurring expenses???"; dialog: "Due
 * reminders to confirm (Recommended)"), on the shop's file (migrations/0026). An expense paid again and again (rent,
 * salaries on the 15th and the last day, bills) is set up once; each of its days it is due (due()) until someone
 * records it, with the real amount (the expense form, filled in from it: an ordinary expense), or skips it (mark()).
 * Nothing is ever written as an expense by itself. Due days are shown up to SHOWN_DAYS back; older ones are let go.
 */
final class Expense_schedules
{
    /** how far back a due day not dealt with is still shown */
    public const SHOWN_DAYS = 62;
    public const DESCRIPTION_MAX = 255;

    public function __construct(private object $db)
    {
    }

    /** Whether the shop file has the tables yet (a release ahead of its migrations shows nothing) */
    public function ready(): bool
    {
        try {
            $this->db->value('SELECT COUNT(*) FROM {rpos_expense_schedules}');

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The recurring expenses with their category's name, the active first */
    public function all(): array
    {
        if (!$this->ready()) {
            return [];
        }

        return $this->db->select('SELECT s.*, c.category_name, l.location_name FROM {rpos_expense_schedules} s LEFT JOIN {expense_categories} c ON c.expense_category_id = s.expense_category_id'
            . ' LEFT JOIN {stock_locations} l ON l.location_id = s.location_id ORDER BY s.active DESC, s.description, s.schedule_id');
    }

    public function get(int $schedule_id): ?array
    {
        return $this->ready() ? $this->db->row('SELECT s.*, c.category_name, l.location_name FROM {rpos_expense_schedules} s LEFT JOIN {expense_categories} c ON c.expense_category_id = s.expense_category_id'
            . ' LEFT JOIN {stock_locations} l ON l.location_id = s.location_id WHERE s.schedule_id = :id', ['id' => $schedule_id]) : null;
    }

    /**
     * The form posted: category, description, the amount to suggest (blank or 0: typed each time), payment, its branch
     * (#211: blank the whole shop, a branch not archived, or the one it already has; none posted: kept as it is),
     * days of the month (day[] ticked: 1..31, "last"), the first day
     * @param array{category: callable(int): ?array, payment_options: array<string, string>, today: string, location?: callable(int): bool, kept_location?: ?int, saved?: bool} $ctx
     * @return array{schedule: array<string, mixed>, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse(array $post, array $ctx): array
    {
        $errors = [];
        $category = (int) Office_rules::text($post, 'expense_category_id');
        if ($category <= 0 || ($ctx['category'])($category) === null) {
            $errors['expense_category_id'] = ['rpos_office_choose', [\Radiance\Lang::line('expenses_categories_name')]];
        }
        $description = trim(Office_rules::text($post, 'description'));
        if ($description === '') {
            $errors['description'] = ['rpos_expenses_recurring_what_required', []];
        } elseif (mb_strlen($description) > self::DESCRIPTION_MAX) {
            $errors['description'] = Office_rules::too_long_error('expenses_description');
        }
        $amount = 0;
        $amount_text = trim(Office_rules::text($post, 'amount'));
        if ($amount_text !== '') {
            $parsed = Office_rules::amount($amount_text, false);
            if (!is_int($parsed) || $parsed < 0) {
                $errors['amount'] = ['expenses_amount_number', []];
            } else {
                $amount = $parsed;
            }
        }
        $payment = Office_rules::text($post, 'payment_type');
        if (!isset($ctx['payment_options'][$payment])) {
            $errors['payment_type'] = ['rpos_office_payment_invalid', []];
        }
        $days = [];
        foreach (is_array($post['day'] ?? null) ? $post['day'] : [] as $day) {
            $day = is_string($day) ? trim($day) : '';
            if ($day === 'last' || (ctype_digit($day) && (int) $day >= 1 && (int) $day <= 31)) {
                $days[$day === 'last' ? 'last' : (string) (int) $day] = true;
            }
        }
        if ($days === []) {
            $errors['day'] = ['rpos_expenses_recurring_day_required', []];
        }
        $starts = trim(Office_rules::text($post, 'starts'));
        if ($starts === '') {
            $starts = $ctx['today'];
        } elseif (\DateTimeImmutable::createFromFormat('!Y-m-d', $starts) === false) {
            $errors['starts'] = ['rpos_expenses_recurring_starts_invalid', []];
        }
        $order = array_keys($days);
        usort($order, static fn (string $a, string $b): int => ($a === 'last' ? 32 : (int) $a) <=> ($b === 'last' ? 32 : (int) $b));

        [$location, $location_error] = Expense_rules::location($post, $ctx['kept_location'] ?? null, array_key_exists('kept_location', $ctx), $ctx['location'] ?? null);
        if ($location_error !== null) {
            $errors['location_id'] = $location_error;
        }

        return ['schedule' => ['expense_category_id' => $category, 'description' => $description, 'amount' => $amount, 'payment_type' => $payment,
            'days' => implode(',', $order), 'starts' => $starts, 'location_id' => $location], 'errors' => $errors];
    }

    /** Save a recurring expense ($schedule_id null: a new one); returns its id */
    public function save(?int $schedule_id, array $schedule, int $person_id, string $now): int
    {
        return (int) $this->db->transaction(function (object $db) use ($schedule_id, $schedule, $person_id, $now): int {
            $before = $schedule_id !== null ? $this->get($schedule_id) : null;
            if ($before === null) {
                $id = $db->insert('rpos_expense_schedules', $schedule + ['active' => 1, 'created_by' => $person_id, 'created_at' => $now]);
            } else {
                $id = $schedule_id;
                $db->update('rpos_expense_schedules', $schedule, 'schedule_id = :id', ['id' => $id]);
            }
            \Radiance\Activity::log($db, 'expense.recurring', 'rpos_expense_schedules', $id, $schedule['description'] . ' · ' . $schedule['days'] . ($before === null ? ' (new)' : ''),
                $before !== null ? array_intersect_key($before, $schedule) : null, $schedule, $person_id);

            return $id;
        });
    }

    /** Stop reminding (kept: the expenses it made point to it) */
    public function stop(int $schedule_id, int $person_id): bool
    {
        $row = $this->get($schedule_id);
        if ($row === null || (int) $row['active'] === 0) {
            return false;
        }

        return (bool) $this->db->transaction(function (object $db) use ($schedule_id, $row, $person_id): bool {
            $db->exec('UPDATE {rpos_expense_schedules} SET active = 0 WHERE schedule_id = :id', ['id' => $schedule_id]);
            \Radiance\Activity::log($db, 'expense.recurring_stopped', 'rpos_expense_schedules', $schedule_id, (string) $row['description'], ['active' => 1], ['active' => 0], $person_id);

            return true;
        });
    }

    /**
     * The days from $from to $to (Y-m-d, both included) a schedule's days fall on: "15" on the 15th; "last", and a day
     * the month does not have (the 31st in September), on the month's last day
     * @return list<string>
     */
    public static function due_days(string $days, string $from, string $to): array
    {
        $want = array_filter(array_map('trim', explode(',', $days)), static fn (string $d): bool => $d !== '');
        $out = [];
        $day = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);
        while ($day <= $end) {
            $dom = (int) $day->format('j');
            $last = (int) $day->format('t');
            foreach ($want as $d) {
                $n = $d === 'last' ? $last : min((int) $d, $last);
                if ($n === $dom) {
                    $out[] = $day->format('Y-m-d');
                    break;
                }
            }
            $day = $day->modify('+1 day');
        }

        return $out;
    }

    /**
     * What is due on or before $today and not dealt with (recorded or skipped), oldest first: [schedule row, due day]
     * @return list<array{schedule: array, due_date: string}>
     */
    public function due(string $today): array
    {
        if (!$this->ready()) {
            return [];
        }
        $done = [];
        foreach ($this->db->select('SELECT schedule_id, due_date FROM {rpos_expense_schedule_done} WHERE due_date >= :from', ['from' => (new \DateTimeImmutable($today))->modify('-' . self::SHOWN_DAYS . ' days')->format('Y-m-d')]) as $row) {
            $done[(int) $row['schedule_id'] . '|' . $row['due_date']] = true;
        }
        $out = [];
        foreach ($this->all() as $schedule) {
            if ((int) $schedule['active'] !== 1) {
                continue;
            }
            $from = max((string) $schedule['starts'], (new \DateTimeImmutable($today))->modify('-' . self::SHOWN_DAYS . ' days')->format('Y-m-d'));
            foreach (self::due_days((string) $schedule['days'], $from, $today) as $day) {
                if (!isset($done[(int) $schedule['schedule_id'] . '|' . $day])) {
                    $out[] = ['schedule' => $schedule, 'due_date' => $day];
                }
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['due_date'], (int) $a['schedule']['schedule_id']] <=> [$b['due_date'], (int) $b['schedule']['schedule_id']]);

        return $out;
    }

    /** Whether $due_date is one of the schedule's due days not dealt with yet (a record or a skip is taken once) */
    public function is_due(int $schedule_id, string $due_date, string $today): bool
    {
        foreach ($this->due($today) as $due) {
            if ((int) $due['schedule']['schedule_id'] === $schedule_id && $due['due_date'] === $due_date) {
                return true;
            }
        }

        return false;
    }

    /** A due day dealt with: the expense made ($expense_id), or skipped (null); false when it was dealt with already */
    public function mark(int $schedule_id, string $due_date, ?int $expense_id, int $person_id, string $now): bool
    {
        return $this->db->exec('INSERT INTO {rpos_expense_schedule_done} (schedule_id, due_date, expense_id, done_by, done_at) VALUES (:s, :d, :e, :p, :at) ON CONFLICT (schedule_id, due_date) DO NOTHING',
            ['s' => $schedule_id, 'd' => $due_date, 'e' => $expense_id, 'p' => $person_id, 'at' => $now]) > 0;
    }

    /** The description of the expense a due day makes: the schedule's, with the day (or the month, for a monthly one) */
    public static function expense_description(array $schedule, string $due_date): string
    {
        $monthly = !str_contains((string) $schedule['days'], ',');
        $when = $monthly ? date('F Y', strtotime($due_date) ?: 0) : date('M j, Y', strtotime($due_date) ?: 0);

        return mb_substr(trim((string) $schedule['description']) . ' · ' . $when, 0, self::DESCRIPTION_MAX);
    }
}
