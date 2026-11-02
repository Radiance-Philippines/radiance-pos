<?php
use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\TimeClock;

/**
 * The timesheet (#173; docs/android/DESIGN.md section 6): each person's time in and out by day, as the time clock kept
 * them (core/TimeClock), the hours, and the fixes the owner made; whether every punch is as it was made (the chain);
 * the punches refused and why. A fix never changes a punch: it is a new line with its reason and who made it.
 *
 *   GET  timesheet?from=&to=&location=   the days (this week by default), every branch or one
 *   GET  timesheet/csv?from=&to=&location=  the same as CSV
 *   POST timesheet/void/<punch_id>       {reason} that punch doesn't count
 *   POST timesheet/add                   {person_id, location_id, kind, date, time, reason} a missed punch
 * For the Employees grant (the owner or an admin, who links the phones too). In the activity log.
 * The shop's time clock off (#210, Settings > Time clock): every one of these is the clock's off page (409) for
 * everyone, the owner or an admin with the button to the switch; the punches and fixes stay as they are.
 */
class Timesheet extends Trongate
{
    private ?Db $db = null;
    private int $me = 0;

    public function index(): void
    {
        $this->open();
        [$from, $to, $location] = $this->range();
        $this->templates->radiance([
            'title' => Lang::line('rpos_timesheet_title'),
            'view_module' => 'timesheet',
            'view_file' => 'page',
            'menu_module' => 'office',
            'from' => $from,
            'to' => $to,
            'location' => $location,
            'branches' => $this->branches(),
            'people' => $this->people(),
            'sheet' => TimeClock::timesheet($this->db, $from, $to, $location),
            'refusals' => $this->refusals($from, $to, $location),
            'broken' => TimeClock::broken($this->db),
            'clock_setup' => Grants::has_module($this->db, $this->me, 'config'),
            'done' => is_string($_GET['done'] ?? null) ? (string) $_GET['done'] : null,
            'done_person' => (int) ($_GET['p'] ?? 0), // the person the message is about: it shows in their card (#192)
        ]);
    }

    public function csv(): void
    {
        $this->open();
        [$from, $to, $location] = $this->range();
        $people = $this->people();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="timesheet-' . $from . '-' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, [Lang::line('rpos_timesheet_person'), Lang::line('rpos_timesheet_day'), Lang::line('rpos_timesheet_in'), Lang::line('rpos_timesheet_out'), Lang::line('rpos_timesheet_hours'), Lang::line('rpos_timesheet_proof'), Lang::line('rpos_timesheet_notes')], ',', '"', '');
        foreach (TimeClock::timesheet($this->db, $from, $to, $location) as $person_id => $days) {
            foreach ($days as $day => $d) {
                $counted = array_values(array_filter($d['punches'], static fn (array $p): bool => ($p['void'] ?? null) === null));
                $ins = array_values(array_filter($counted, static fn (array $p): bool => $p['kind'] === 'in'));
                $outs = array_values(array_filter($counted, static fn (array $p): bool => $p['kind'] === 'out'));
                $notes = array_merge(
                    array_map(static fn (array $p): string => Lang::line('rpos_timesheet_fixed', substr($p['at'], 11, 5), $p['fix']), array_filter($d['punches'], static fn (array $p): bool => isset($p['fix']))),
                    array_map(static fn (array $p): string => Lang::line('rpos_timesheet_voided', substr($p['at'], 11, 5), (string) $p['void']), array_filter($d['punches'], static fn (array $p): bool => ($p['void'] ?? null) !== null)),
                    $d['open'] ? [Lang::line('rpos_timesheet_open')] : [],
                );
                // how the day's counted punches were proven (#203): Location, Shop Wi-Fi, or both
                $proofs = array_values(array_unique(array_map(static fn (array $p): string => Lang::line($p['proof'] === 'wifi' ? 'rpos_timesheet_proof_wifi' : 'rpos_timesheet_proof_location'),
                    array_filter($d['punches'], static fn (array $p): bool => isset($p['proof']) && ($p['void'] ?? null) === null))));
                fputcsv($out, [$people[$person_id] ?? ('#' . $person_id), $day, $ins !== [] ? substr($ins[0]['at'], 11, 5) : '', $outs !== [] ? substr(end($outs)['at'], 11, 5) : '', number_format($d['minutes'] / 60, 2, '.', ''), implode(', ', $proofs), implode(' · ', $notes)], ',', '"', '');
            }
        }
        fclose($out);
    }

    public function void(): void
    {
        $this->open(true);
        $punch_id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $punch = $this->db->row('SELECT punch_id, person_id, location_id, kind, at FROM {rpos_punches} WHERE punch_id = :id', ['id' => $punch_id]);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if ($punch === null || $reason === '' || (int) $this->db->value("SELECT COUNT(*) FROM {rpos_punch_fixes} WHERE punch_id = :id AND kind = 'void'", ['id' => $punch_id]) > 0) {
            redirect(BASE_URL . 'timesheet?done=nothing' . $this->back() . $this->at($punch === null ? 0 : (int) $punch['person_id']));

            return;
        }
        TimeClock::fix($this->db, $punch_id, (int) $punch['person_id'], (int) $punch['location_id'], 'void', (string) $punch['at'], $reason, $this->me, date('Y-m-d H:i:s'));
        \Radiance\Activity::log($this->db, 'clock.fix', 'rpos_punches', (string) $punch_id, ($this->people()[(int) $punch['person_id']] ?? '') . ' · ' . $punch['kind'] . ' ' . $punch['at'] . ' · ' . $reason);
        redirect(BASE_URL . 'timesheet?done=voided' . $this->back() . $this->at((int) $punch['person_id']));
    }

    public function add(): void
    {
        $this->open(true);
        $person_id = (int) ($_POST['person_id'] ?? 0);
        $location_id = (int) ($_POST['location_id'] ?? 0);
        $kind = in_array($_POST['kind'] ?? null, ['in', 'out'], true) ? (string) $_POST['kind'] : '';
        $date = (string) ($_POST['date'] ?? '');
        $time = (string) ($_POST['time'] ?? '');
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time);
        if (!isset($this->people()[$person_id]) || !isset($this->branches()[$location_id]) || $kind === '' || $at === false || $reason === '' || $at->getTimestamp() > time()) {
            redirect(BASE_URL . 'timesheet?done=nothing' . $this->back() . $this->at($person_id));

            return;
        }
        TimeClock::fix($this->db, null, $person_id, $location_id, $kind, $at->format('Y-m-d H:i:s'), $reason, $this->me, date('Y-m-d H:i:s'));
        \Radiance\Activity::log($this->db, 'clock.fix', 'employees', (string) $person_id, $this->people()[$person_id] . ' · + ' . $kind . ' ' . $at->format('Y-m-d H:i') . ' · ' . $reason);
        redirect(BASE_URL . 'timesheet?done=added' . $this->back() . $this->at($person_id));
    }

    public static function may(object $db, int $person_id): bool
    {
        return Grants::has_module($db, $person_id, 'employees') && !\Radiance\Support::is($db, $person_id);
    }

    /** @return array{0: string, 1: string, 2: ?int} from, to (Y-m-d), the branch or null for all */
    private function range(): array
    {
        $valid = static fn (mixed $d): ?string => is_string($d) && DateTimeImmutable::createFromFormat('!Y-m-d', $d) !== false ? $d : null;
        $to = $valid($_GET['to'] ?? $_POST['to'] ?? null) ?? date('Y-m-d');
        $from = $valid($_GET['from'] ?? $_POST['from'] ?? null) ?? date('Y-m-d', strtotime($to . ' -6 days'));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $location = (int) ($_GET['location'] ?? $_POST['location'] ?? 0);

        return [$from, $to, isset($this->branches()[$location]) ? $location : null];
    }

    /** Back at the person the change was about (#192): their card, with the message in it */
    private function at(int $person_id): string
    {
        return $person_id > 0 && isset($this->people()[$person_id]) ? '&p=' . $person_id . '#rpos-timesheet-person-' . $person_id : '';
    }

    private function back(): string
    {
        [$from, $to, $location] = $this->range();

        return '&from=' . $from . '&to=' . $to . ($location !== null ? '&location=' . $location : '');
    }

    /** @return list<array<string, mixed>> */
    private function refusals(string $from, string $to, ?int $location): array
    {
        return $this->db->select('SELECT person_id, location_id, at, reason, distance FROM {rpos_punch_refusals} WHERE at >= :from AND at < :to' . ($location !== null ? ' AND location_id = :l' : '') . ' ORDER BY refusal_id DESC LIMIT 100',
            ['from' => $from . ' 00:00:00', 'to' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'] + ($location !== null ? ['l' => $location] : []));
    }

    /** @return array<int, string> the shop's people (not Radiance support): person_id => name */
    private function people(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT e.person_id, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE 1 = 1' . \Radiance\Support::not_sql($this->db, 'e.person_id') . ' ORDER BY p.first_name, p.last_name') as $r) {
            $out[(int) $r['person_id']] = trim((string) $r['first_name'] . ' ' . (string) $r['last_name']);
        }

        return $out;
    }

    private function branches(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0 ORDER BY location_id') as $r) {
            $out[(int) $r['location_id']] = (string) $r['location_name'];
        }

        return $out;
    }

    private function open(bool $write = false): void
    {
        $this->db = new Db();
        $this->me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        foreach (['rpos_timesheet', 'rpos_clock', 'rpos_api', 'common'] as $file) {
            Lang::load($file);
        }
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            exit;
        }
        if (!TimeClock::on($this->db)) {
            http_response_code(409);
            $this->templates->radiance(['title' => Lang::line('rpos_timesheet_title'), 'view_module' => 'clock', 'view_file' => 'off', 'menu_module' => 'office',
                'can_turn_on' => Grants::has_module($this->db, $this->me, 'config')]);
            exit;
        }
        if (self::may($this->db, $this->me)) {
            return;
        }
        http_response_code(403);
        $this->templates->radiance(['title' => Lang::line('rpos_timesheet_title'), 'view_module' => 'timesheet', 'view_file' => 'refused']);
        exit;
    }
}
