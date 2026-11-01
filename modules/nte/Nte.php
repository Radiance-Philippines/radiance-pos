<?php
require_once __DIR__ . '/lib/Nte_document.php';
require_once dirname(__DIR__) . '/investigation/lib/Investigation_checks.php';
require_once dirname(__DIR__) . '/activity_log/lib/Activity_list.php';

use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Money;

/**
 * The NTE generator (#132; owner, 2026-10-27: "add a NTE generator."; dialog: Radiance support and the shop's own
 * owner/admin; print/PDF and Word; the language per NTE; preventive suspension optional, with its rules):
 *
 *   GET  nte/person/<id>    the form: this person's records from the Investigation checks (the range: 90 days by
 *                           default), each a box to tick; the notice's language, date, rule or ground, days to answer
 *                           (5 or more), the hearing, the optional preventive suspension (30 days at most), the signer
 *   POST nte/make/<id>      the NTE (as=print: the page to print or save as PDF; as=word: the .docx), from the ticked
 *                           records read again from the shop file (never from what the browser sent), logged as nte.made
 *
 * Who: Radiance support's own session, or someone with the Employees permission (the shop's owner/admin), never while
 * Radiance support views the shop as an employee (#130); the person: an employee of the shop, never super. Anyone
 * else: 404. Nothing but the activity row is written.
 */
class Nte extends Trongate
{
    public const RANGES = ['d90', 'd30', 'year', 'all', 'custom'];
    private const MONTHS = [
        'tl' => ['Enero', 'Pebrero', 'Marso', 'Abril', 'Mayo', 'Hunyo', 'Hulyo', 'Agosto', 'Setyembre', 'Oktubre', 'Nobyembre', 'Disyembre'],
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    ];

    private ?Db $db = null;
    private int $me = 0;

    public function person(): void
    {
        $this->open();
        $person = $this->target();
        $this->form($person, $this->defaults($person), []);
    }

    public function make(): void
    {
        $this->open();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(404);
            exit;
        }
        $person = $this->target();
        $in = $this->posted();
        $findings = $this->findings((int) $person['person_id'], $in['range'], $in['from'], $in['to']);
        $picked = [];
        foreach ($findings as $check => $rows) {
            foreach ($rows as $row) {
                if (in_array(Nte_document::key($check, $row), $in['facts'], true)) {
                    $picked[] = [$check, $row];
                }
            }
        }
        $errors = $this->errors($in, $picked);
        if ($errors !== []) {
            http_response_code(422);
            $this->form($person, $in, $errors);

            return;
        }
        $doc = $this->document($person, $in, $picked);
        \Radiance\Activity::log($this->db, 'nte.made', 'employees', (string) $person['person_id'], $person['name'] . ' · ' . strtoupper($in['lang']) . ' · ' . count($doc['facts']), null,
            ['lang' => $in['lang'], 'facts' => count($doc['facts']), 'as' => $in['as'], 'suspension_days' => $in['suspend'] ? $in['suspend_days'] : 0], $this->me);
        if ($in['as'] === 'word') {
            $name = 'NTE ' . preg_replace('/[^A-Za-z0-9 ._-]/', '', $person['name']) . ' ' . $in['notice_date'] . '.docx';
            header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Cache-Control: private, no-store');
            echo Nte_document::docx($doc);
            exit;
        }
        header('Cache-Control: private, no-store');
        $this->view('print', ['doc' => $doc]);
    }

    // ================================================================================================ the form

    private function form(array $person, array $in, array $errors): void
    {
        $findings = $this->findings((int) $person['person_id'], $in['range'], $in['from'], $in['to']);
        $lang = Lang::code() === 'tl-PH' ? 'tl' : 'en';
        $lines = [];
        foreach ($findings as $check => $rows) {
            foreach ($rows as $row) {
                $lines[$check][] = ['key' => Nte_document::key($check, $row), 'text' => $this->fact($lang, $check, $row)];
            }
        }
        $this->templates->radiance([
            'title' => Lang::line('rpos_nte_title'),
            'view_module' => 'nte',
            'view_file' => 'form',
            'menu_module' => \Radiance\Support::signed_in($this->db) ? 'investigation' : 'employees',
            'person' => $person,
            'in' => $in,
            'errors' => $errors,
            'lines' => $lines,
        ]);
    }

    /** the form's first values: the shop's, today, 5 days, 90 days of records */
    private function defaults(array $person): array
    {
        $range = in_array($_GET['range'] ?? '', self::RANGES, true) ? (string) $_GET['range'] : 'd90';
        $me = $this->me;
        $signer = \Radiance\Support::signed_in($this->db) ? '' : (string) ($this->db->value("SELECT TRIM(first_name || ' ' || last_name) FROM {people} WHERE person_id = :id", ['id' => $me]) ?? '');

        return ['range' => $range, 'from' => self::day($_GET['from'] ?? null) ?? '', 'to' => self::day($_GET['to'] ?? null) ?? '',
            'lang' => Lang::code() === 'en-US' ? 'en' : 'tl', 'notice_date' => date('Y-m-d'), 'to_name' => $person['name'], 'position' => '', 'signer' => $signer, 'signer_position' => '',
            'subject' => Lang::line('rpos_nte_subject_default'), 'ground' => '', 'extra' => '', 'days' => Nte_document::MIN_DAYS,
            'hearing_at' => '', 'hearing_place' => '', 'suspend' => false, 'suspend_start' => date('Y-m-d'), 'suspend_days' => 15, 'facts' => [], 'as' => 'print'];
    }

    private function posted(): array
    {
        $text = static fn (string $key, int $max): string => mb_substr(trim((string) ($_POST[$key] ?? '')), 0, $max);
        $range = in_array($_POST['range'] ?? '', self::RANGES, true) ? (string) $_POST['range'] : 'd90';

        return [
            'range' => $range, 'from' => self::day($_POST['from'] ?? null) ?? '', 'to' => self::day($_POST['to'] ?? null) ?? '',
            'lang' => in_array($_POST['lang'] ?? '', Nte_document::LANGS, true) ? (string) $_POST['lang'] : 'tl',
            'notice_date' => self::day($_POST['notice_date'] ?? null) ?? date('Y-m-d'),
            'to_name' => $text('to_name', 100), 'position' => $text('position', 100), 'signer' => $text('signer', 100), 'signer_position' => $text('signer_position', 100),
            'subject' => $text('subject', 200), 'ground' => $text('ground', 1000), 'extra' => $text('extra', 4000),
            'days' => (int) ($_POST['days'] ?? 0),
            'hearing_at' => is_string($_POST['hearing_at'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $_POST['hearing_at']) === 1 ? (string) $_POST['hearing_at'] : '',
            'hearing_place' => $text('hearing_place', 200),
            'suspend' => !empty($_POST['suspend']), 'suspend_start' => self::day($_POST['suspend_start'] ?? null) ?? '', 'suspend_days' => (int) ($_POST['suspend_days'] ?? 0),
            'facts' => array_values(array_filter(array_map('strval', is_array($_POST['facts'] ?? null) ? $_POST['facts'] : []), static fn (string $k): bool => strlen($k) <= 120)),
            'as' => ($_POST['as'] ?? '') === 'word' ? 'word' : 'print',
        ];
    }

    /** @return array<string, string> field => language key */
    private function errors(array $in, array $picked): array
    {
        $errors = [];
        if ($picked === [] && trim($in['extra']) === '') {
            $errors['facts'] = 'rpos_nte_need_fact';
        }
        if ($in['ground'] === '') {
            $errors['ground'] = 'rpos_nte_need_ground';
        }
        if ($in['signer'] === '') {
            $errors['signer'] = 'rpos_nte_need_signer';
        }
        if ($in['days'] < Nte_document::MIN_DAYS || $in['days'] > 30) {
            $errors['days'] = 'rpos_nte_days_min';
        }
        if (($in['hearing_at'] === '') !== ($in['hearing_place'] === '')) {
            $errors['hearing'] = 'rpos_nte_hearing_bad';
        }
        if ($in['suspend'] && ($in['suspend_start'] === '' || $in['suspend_days'] < 1 || $in['suspend_days'] > Nte_document::MAX_SUSPENSION_DAYS)) {
            $errors['suspend'] = 'rpos_nte_suspend_bad';
        }

        return $errors;
    }

    // ================================================================================================ the NTE

    /** The notice, in its own language: what the print page and the Word file draw */
    private function document(array $person, array $in, array $picked): array
    {
        $lang = $in['lang'];
        $t = static fn (string $key, string ...$args): string => Nte_document::text($lang, $key, ...$args);
        $company = AppConfig::get('company');
        $facts = array_map(fn (array $p): string => $this->fact($lang, $p[0], $p[1]), $picked);
        foreach (preg_split('/\R/', $in['extra']) ?: [] as $line) {
            if (trim($line) !== '') {
                $facts[] = trim($line);
            }
        }
        $paragraphs = [$t('ground', $in['ground']), $t('directive', Nte_document::number_words($lang, $in['days']), (string) $in['days']), $t('hearing')];
        if ($in['hearing_at'] !== '') {
            $paragraphs[] = $t('hearing_set', $this->when($lang, str_replace('T', ' ', $in['hearing_at']) . ':00'), $in['hearing_place']);
        }
        if ($in['suspend']) {
            $end = date('Y-m-d', strtotime($in['suspend_start'] . ' +' . ($in['suspend_days'] - 1) . ' days'));
            $paragraphs[] = $t('suspension', $this->day_words($lang, $in['suspend_start']), $this->day_words($lang, $end), (string) $in['suspend_days'], $company);
        }
        $paragraphs[] = $t('no_reply');
        $paragraphs[] = $t('not_verdict');

        return [
            'lang' => $lang,
            'company' => $company,
            'address' => trim(AppConfig::get('address')),
            'title' => $t('title'),
            'heads' => [
                [$t('date'), $this->day_words($lang, $in['notice_date'])],
                // the person who used the account (a shared one, e.g. INVENTORY, is no one's name), the account's by default
                [$t('to'), ($in['to_name'] !== '' ? $in['to_name'] : $person['name']) . ($in['position'] !== '' ? ', ' . $in['position'] : '')],
                [$t('from'), $in['signer'] . ($in['signer_position'] !== '' ? ', ' . $in['signer_position'] : '')],
                [$t('re'), $in['subject']],
            ],
            'intro' => $t('intro', $company),
            'facts' => $facts,
            'paragraphs' => $paragraphs,
            'signer' => $in['signer'],
            'signer_position' => $in['signer_position'],
            'received_label' => $t('received'),
            'received_lines' => [$t('signature'), $t('name'), $t('received_at')],
        ];
    }

    /** One record as a sentence of the notice */
    private function fact(string $lang, string $check, array $row): string
    {
        return Nte_document::fact($lang, $check, $row,
            fn (string $at): string => $this->when($lang, $at),
            fn (string $d): string => $this->day_words($lang, $d),
            static fn (int $c): string => Money::format($c),
            static fn (int $q): string => Money::format_quantity($q),
            static fn (string $action): string => Lang::line(\Activity_list::label_key($action))
        );
    }

    /** "Oktubre 12, 2026" / "October 12, 2026" */
    private function day_words(string $lang, string $day): string
    {
        $at = strtotime($day);

        return $at === false ? $day : self::MONTHS[$lang][(int) date('n', $at) - 1] . ' ' . date('j, Y', $at);
    }

    /** "Oktubre 12, 2026, 3:15 PM" */
    private function when(string $lang, string $moment): string
    {
        $at = strtotime($moment);

        return $at === false ? $moment : $this->day_words($lang, date('Y-m-d', $at)) . ', ' . date('g:i A', $at);
    }

    /**
     * This person's records from the Investigation checks, by check (the NTE's order)
     * @return array<string, list<array>>
     */
    private function findings(int $person_id, string $range, string $from, string $to): array
    {
        $today = date('Y-m-d');
        [$from_day, $to_day] = match ($range) {
            'd30' => [date('Y-m-d', strtotime('-29 days')), $today],
            'year' => [date('Y') . '-01-01', $today],
            'all' => ['1970-01-01', '9999-12-30'],
            'custom' => [$from !== '' ? $from : date('Y-m-d', strtotime('-89 days')), $to !== '' ? $to : $today],
            default => [date('Y-m-d', strtotime('-89 days')), $today],
        };
        @set_time_limit(120);
        $checks = new Investigation_checks($this->db, $from_day . ' 00:00:00', date('Y-m-d', strtotime($to_day . ' +1 day')) . ' 00:00:00', null, $person_id);
        $out = [];
        foreach (Nte_document::CHECKS as $check) {
            $rows = Nte_document::rows($check, $checks->$check());
            if ($rows !== []) {
                $out[$check] = $rows;
            }
        }

        return $out;
    }

    // ================================================================================================ who

    /** the person of the address: an employee of the shop, not super; else 404 */
    private function target(): array
    {
        $id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $row = $id > 0 ? $this->db->row("SELECT e.person_id, TRIM(p.first_name || ' ' || p.last_name) AS name, e.username FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.person_id = :id AND e.deleted = 0", ['id' => $id]) : null;
        if ($row === null || \Radiance\Support::is($this->db, $id)) {
            http_response_code(404);
            exit;
        }
        $row['name'] = $row['name'] !== '' ? $row['name'] : (string) $row['username'];

        return $row;
    }

    private static function day(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false ? $v : null;
    }

    private function open(): void
    {
        $this->db = new Db();
        $this->me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $support = \Radiance\Support::signed_in($this->db);
        if ($this->me <= 0 || \Radiance\Support::viewing() > 0 || (!$support && !\Radiance\Grants::has_module($this->db, $this->me, 'employees'))) {
            http_response_code(404);
            exit;
        }
        foreach (['rpos_nte', 'rpos_investigation', 'rpos_activity'] as $file) {
            Lang::load($file);
        }
    }
}
