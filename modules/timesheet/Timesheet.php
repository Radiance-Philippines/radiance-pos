<?php
use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\TimeClock;

require_once __DIR__ . '/lib/Timesheet_data.php';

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
        $person = Timesheet_data::void($this->db, $punch_id, (string) ($_POST['reason'] ?? ''), $this->me, date('Y-m-d H:i:s'));
        if ($person === null) {
            $about = (int) ($this->db->value('SELECT person_id FROM {rpos_punches} WHERE punch_id = :id', ['id' => $punch_id]) ?? 0);
            redirect(BASE_URL . 'timesheet?done=nothing' . $this->back() . $this->at($about));

            return;
        }
        redirect(BASE_URL . 'timesheet?done=voided' . $this->back() . $this->at($person));
    }

    public function add(): void
    {
        $this->open(true);
        $person_id = (int) ($_POST['person_id'] ?? 0);
        $added = Timesheet_data::add($this->db, $person_id, (int) ($_POST['location_id'] ?? 0), (string) ($_POST['kind'] ?? ''), (string) ($_POST['date'] ?? ''),
            (string) ($_POST['time'] ?? ''), (string) ($_POST['reason'] ?? ''), $this->me, date('Y-m-d H:i:s'));
        redirect(BASE_URL . 'timesheet?done=' . ($added ? 'added' : 'nothing') . $this->back() . $this->at($person_id));
    }

    public static function may(object $db, int $person_id): bool
    {
        return Grants::has_module($db, $person_id, 'employees') && !\Radiance\Support::is($db, $person_id);
    }

    /** @return array{0: string, 1: string, 2: ?int} from, to (Y-m-d), the branch or null for all (Timesheet_data::range) */
    private function range(): array
    {
        return Timesheet_data::range(['from' => $_GET['from'] ?? $_POST['from'] ?? null, 'to' => $_GET['to'] ?? $_POST['to'] ?? null, 'location' => $_GET['location'] ?? $_POST['location'] ?? 0],
            date('Y-m-d'), $this->branches());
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
        return Timesheet_data::refusals($this->db, $from, $to, $location);
    }

    /** @return array<int, string> the shop's people (not Radiance support): person_id => name */
    private function people(): array
    {
        return Timesheet_data::people($this->db);
    }

    private function branches(): array
    {
        return Timesheet_data::branches($this->db);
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
                // the switch is Settings: the system user's (core/Support::SYSTEM_ONLY)
                'can_turn_on' => Grants::has_module($this->db, $this->me, 'config') && \Radiance\Support::edits_modules($this->db, $this->me)]);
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
