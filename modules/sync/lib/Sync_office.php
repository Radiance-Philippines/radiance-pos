<?php
use Radiance\Grants;
use Radiance\Lang;
use Radiance\TimeClock;

require_once dirname(__DIR__, 2) . '/devices/lib/Device_list.php';
require_once dirname(__DIR__, 2) . '/phones/lib/Phone_list.php';
require_once dirname(__DIR__, 2) . '/timesheet/lib/Timesheet_data.php';
require_once dirname(__DIR__, 2) . '/employees/lib/Employee_form.php';
require_once dirname(__DIR__, 2) . '/sales/Sales_send.php';

/**
 * Office on a paired device (#273; the owner's choice, 2026-11-08: travelling owners use the phone or tablet app): the
 * web Office's Devices, Phones, Timesheet and Training, read and acted on through the sync, for the apps' own pages.
 * Their tables never reach a device's copy (core/Sync/Tables SKIP / COPY_EMPTY): the server answers from its own.
 * Employees too (owner's dialog, 2026-11-09: "Online, like Office"): a device may not push employees or grants (the
 * sync refuses them, docs/SYNC.md §9), so it adds, changes and deletes them here, by the web's own rules
 * (modules/employees/lib/Employee_form), and gets the rows on its next pull.
 *
 * Every route is signed by the device (Devices::verify), the shop live (402 otherwise), from a person signed in online
 * on it (X-Rpos-Person, 401 person) who holds the web page's own grant (403 grant: the pages' own may(), Devices and
 * Phones an owner's or admin's, Timesheet the Employees grant but never Radiance support, Training the Settings grant or
 * Radiance support, Employees the Employees grant). Each action writes the web's own activity line, by that person.
 *
 *   GET  sync/office/devices                 {devices: [Device_list::SHARED], copies_full: [MB, MB]|null, link_minutes}
 *   POST sync/office/devices/code            {code: "XXXX-XXXX-XXXX", minutes}: a pairing code, shown once
 *   POST sync/office/devices/<id>/unpair     {devices, copies_full, link_minutes}
 *   POST sync/office/devices/<id>/unlock     {on: bool} → {devices, …}: the device's fingerprint unlock switch
 *   GET  sync/office/phones                  {people: [Phone_list::people], me: <the person's own id>}
 *   POST sync/office/phones/<id>/approve     {people, me} (a waiting phone; never one's own: 403 own_phone)
 *   POST sync/office/phones/<id>/reject      {people, me} (a waiting phone)
 *   POST sync/office/phones/<id>/unlink      {people, me}
 *   GET  sync/office/timesheet?from&to&location   {from, to, location, branches, people, sheet, refusals, broken}
 *                                         (Time clock off: 409 clock_off, here and on punches)
 *   POST sync/office/punches/<id>/void       {reason} → {person_id}
 *   POST sync/office/punches/add             {person_id, location_id, kind: in|out, date: Y-m-d, time: H:i, reason} → {person_id}
 *   GET  sync/office/training                {open, earlier, branches, ahead_days}
 *   POST sync/office/training/request        the web form's fields → {request} (422 invalid {errors: {field: words}},
 *                                         409 training_open: one is open already)
 *   POST sync/office/training/<id>/cancel    {} (409 not_cancelled)
 *   GET  sync/office/employees               {jobs: {cashier|inventory|manager|owner: [permission ids]}, branches:
 *                                         [{location_id, name}], me, system}: what a new employee may be given
 *   POST sync/office/employees               the person (People_rules::FIELDS, gender), username, password,
 *                                         repeat_password, language ("en-US:english", ":" the shop's), job, branches:
 *                                         [location ids] → {employee} (422 invalid {errors: {field: words}}); one of the
 *                                         jobs exactly, the switches the job's (owner's dialog: "Role on add only")
 *   POST sync/office/employees/<id>          the same fields but job and branches, each left out kept as it is; a
 *                                         blank or absent password kept → {employee}; their grants are never changed
 *                                         here (core/Support::SYSTEM_ONLY); 403 not_editable (Radiance support's own,
 *                                         an access key's)
 *   POST sync/office/employees/<id>/delete   {} (409 not_deleted: oneself, Radiance support, an access key's, a
 *                                         demo's shown sign-in)
 *   GET  sync/office/refer                   Refer & earn (modules/refer, core/Referrals), the person's own: {link, code,
 *                                         level, next, counted, totals, referrals, gcash: {name, number}, demo}; the link
 *                                         made the first time, as the web page does
 *   POST sync/office/refer/gcash             {gcash_name, gcash_number} → the same; 422 invalid {errors}; 409 demo
 *   POST sync/office/web-pass {page}         → {url, expires_at}: a page the app doesn't draw, opened in the browser
 *                                         already signed in (core/WebPass: once, within 60 seconds, a path in this shop
 *                                         only; 422 page otherwise)
 *   POST sync/office/settings {tab, fields}  a Settings tab the shop saves (#320; owner, 2026-11-11: "Ilang tab lang",
 *                                         "Anyone with Settings"; core/SettingsTabs::SHOP: info, general, locale,
 *                                         barcode, receipt, invoice, reward, table, clock, ewallets), fields what the
 *                                         web tab's form posts (a JSON object: text, numbers read as the form's text,
 *                                         true as "1", false as "" (an unticked box), null left out; lists and rows as
 *                                         the form's name[] and name[id]), saved by the web's own save
 *                                         (RposConfig\Saves: the same rules, writes and activity lines, by the person)
 *                                         → {tab, values: {key: text}, warnings, editable} (Reward and Table also
 *                                         rows: the table's rows as the pull carries them); 422 invalid {errors: {field:
 *                                         words}} (nothing saved); 403 system_only (Tax, Stock, Setup: Radiance
 *                                         support's, on the web); 422 tab (no such tab); 403 grant (no Settings);
 *                                         403 feature_off {feature} (a tab of a feature the admin has off, #326)
 *   POST sync/office/sales/<sale_id>/email  {type: receipt|invoice|quote|work_order} → {sent_to, type} (apps#54): the sale's
 *                                         printout emailed to its customer by the shop's own mail, as the web's Send by
 *                                         email does it (modules/sales/Sales_send: the same rules and mail; the id is the
 *                                         same on the device and here); the Sales grant. 404 not_found (not pushed yet,
 *                                         not the person's own sale without all-sales access #425), 409 held (another
 *                                         cashier's held sale #219), 409 voided (#97), 422 type, 422 no_email (the
 *                                         customer has no address that works), 409 mail_not_set_up, 502 unsent. Logged
 *                                         "sale.emailed", by that person
 * A feature the admin has off for the shop (#326, core/Features): the timesheet and punches (time_clock) and Refer &
 * earn (refer) answer 403 feature_off {feature}, before the grant is asked.
 * A page or an action not here: 404 unknown; an id not found (or nothing to change): 404 not_found / 422 not_fixed.
 * The tabs a person may save from a device are in the pull's answer (sync/pull: settings.editable, Sync::pull) and in
 * each settings answer (editable).
 */
trait Sync_office
{
    public function office(): void
    {
        $method = $this->method() === 'POST' ? 'POST' : 'GET';
        $this->verified($method);
        $this->live();
        $me = $this->person();
        foreach (['rpos_devices', 'rpos_phones', 'rpos_timesheet', 'rpos_training', 'common', 'employees', 'rpos_people', 'error', 'rpos_refer', 'sales', 'rpos_sales', 'customers', 'giftcards'] as $file) {
            Lang::load($file);
        }
        $part = static fn (int $i): string => explode('?', (string) (SEGMENTS[$i] ?? ''))[0];
        [$page, $a, $b] = [$part(3), $part(4), $part(5)];
        if (!in_array($page, ['devices', 'phones', 'timesheet', 'punches', 'training', 'employees', 'refer', 'web-pass', 'settings', 'sales'], true)) {
            $this->refuse(404, 'unknown');
        }
        // a page of a feature the admin has off for the shop (#326, core/Features): it isn't the shop's at all
        $feature = ['timesheet' => 'time_clock', 'punches' => 'time_clock', 'refer' => 'refer'][$page] ?? null;
        if ($feature !== null && !\Radiance\Features::on($feature)) {
            $this->feature_off($feature);
        }
        if (!$this->office_may($page, $me)) {
            $this->refuse(403, 'grant');
        }
        if (in_array($page, ['timesheet', 'punches'], true) && !TimeClock::on($this->db)) {
            $this->refuse(409, 'clock_off');
        }
        $now = new DateTimeImmutable('now');
        match (true) {
            $method === 'GET' && $page === 'devices' && $a === '' => $this->answer($this->office_devices()),
            $method === 'POST' && $page === 'devices' && $a === 'code' => $this->office_device_code($me, $now),
            $method === 'POST' && $page === 'devices' && ctype_digit($a) && $b === 'unpair' => $this->office_device_unpair((int) $a, $me, $now),
            $method === 'POST' && $page === 'devices' && ctype_digit($a) && $b === 'unlock' => $this->office_device_unlock((int) $a, $me),
            $method === 'GET' && $page === 'phones' && $a === '' => $this->answer(['people' => Phone_list::people($this->db), 'me' => $me]),
            $method === 'POST' && $page === 'phones' && ctype_digit($a) && in_array($b, ['approve', 'reject', 'unlink'], true) => $this->office_phone((int) $a, $b, $me, $now),
            $method === 'GET' && $page === 'timesheet' && $a === '' => $this->answer($this->office_timesheet()),
            $method === 'POST' && $page === 'punches' && ctype_digit($a) && $b === 'void' => $this->office_punch_void((int) $a, $me),
            $method === 'POST' && $page === 'punches' && $a === 'add' => $this->office_punch_add($me),
            $method === 'GET' && $page === 'training' && $a === '' => $this->answer($this->office_training()),
            $method === 'POST' && $page === 'training' && $a === 'request' => $this->office_training_request($me, $now),
            $method === 'POST' && $page === 'training' && $a !== '' && $b === 'cancel' => $this->office_training_cancel($a, $me, $now),
            $method === 'GET' && $page === 'employees' && $a === '' => $this->answer($this->office_jobs($me)),
            $method === 'POST' && $page === 'employees' && $a === '' => $this->office_employee_save(null, $me),
            $method === 'POST' && $page === 'employees' && ctype_digit($a) && $b === '' => $this->office_employee_save((int) $a, $me),
            $method === 'POST' && $page === 'employees' && ctype_digit($a) && $b === 'delete' => $this->office_employee_delete((int) $a, $me),
            $method === 'GET' && $page === 'refer' && $a === '' => $this->answer($this->office_refer($me)),
            $method === 'POST' && $page === 'refer' && $a === 'gcash' => $this->office_refer_gcash($me),
            $method === 'POST' && $page === 'web-pass' && $a === '' => $this->office_web_pass($me, $now),
            $method === 'POST' && $page === 'settings' && $a === '' => $this->office_settings_save($me),
            $method === 'POST' && $page === 'sales' && ctype_digit($a) && $b === 'email' => $this->office_sale_email((int) $a, $me),
            default => $this->refuse(404, 'unknown'),
        };
    }

    /** The web page's own grant (#273) */
    private function office_may(string $page, int $me): bool
    {
        return match ($page) {
            'devices' => \Radiance\Sync\Devices::may($this->db, $me),
            'phones' => \Radiance\Phones::may_approve($this->db, $me),
            'timesheet', 'punches' => Grants::has_module($this->db, $me, 'employees') && !\Radiance\Support::is($this->db, $me),
            'training' => defined('RPOS_TENANT') && defined('RPOS_TENANT_DIR') && (Grants::has_module($this->db, $me, 'config') || \Radiance\Support::is($this->db, $me)),
            'employees' => Grants::has_module($this->db, $me, 'employees'),
            'sales' => Grants::has_module($this->db, $me, 'sales'),
            // Refer & earn: any of the shop's people (as modules/refer); a web pass: someone who signs in by themselves
            'refer' => defined('RPOS_TENANT') && defined('RPOS_TENANT_DIR') && !\Radiance\Support::is($this->db, $me) && !\Radiance\AccessKey::is($this->db, $me),
            'web-pass' => \Radiance\Auth::person($this->db, (string) ($this->db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $me]) ?? '')) === $me,
            // Settings: its page's own grant (Config::allow), or Radiance support; which tab, office_settings_save
            'settings' => Grants::has_module($this->db, $me, 'config') || \Radiance\Support::is($this->db, $me),
            default => false,
        };
    }

    /** @return array<string, mixed> */
    private function office_devices(): array
    {
        return ['devices' => Device_list::shared(Device_list::rows($this->db, time())), 'copies_full' => Device_list::copies_full(), 'link_minutes' => \Radiance\Sync\Devices::LINK_MINUTES];
    }

    private function office_device_code(int $me, DateTimeImmutable $now): void
    {
        $code = \Radiance\Sync\Devices::make_code($this->db, $me, $now);
        \Radiance\Activity::log($this->db, 'device.code_made', 'rpos_device_links', '', Lang::line('rpos_devices_code_log', \Radiance\Sync\Devices::LINK_MINUTES), null, null, $me);
        $this->answer(['code' => \Radiance\Sync\Devices::grouped($code), 'minutes' => \Radiance\Sync\Devices::LINK_MINUTES]);
    }

    private function office_device_unpair(int $device_id, int $me, DateTimeImmutable $now): void
    {
        $device = $this->db->row('SELECT device_id, name FROM {rpos_devices} WHERE device_id = :id', ['id' => $device_id]);
        if ($device === null || !\Radiance\Sync\Devices::revoke($this->db, $device_id, $me, $now)) {
            $this->refuse(404, 'not_found');
        }
        \Radiance\Activity::log($this->db, 'device.revoked', 'rpos_devices', (string) $device_id, (string) $device['name'], null, null, $me);
        $this->answer($this->office_devices());
    }

    /** POST devices/<id>/unlock {on: bool}: the device's fingerprint unlock switch, as Office > Devices does it */
    private function office_device_unlock(int $device_id, int $me): void
    {
        $body = $this->json();
        if (Device_list::set_unlock($this->db, $device_id, ($body['on'] ?? null) === true || ($body['on'] ?? null) === 1 || ($body['on'] ?? null) === '1', $me) === null) {
            $this->refuse(404, 'not_found');
        }
        $this->answer($this->office_devices());
    }

    /** A phone approved, turned down or unlinked, as Office > Phones does it (modules/phones) */
    private function office_phone(int $phone_id, string $action, int $me, DateTimeImmutable $now): void
    {
        $phone = $this->db->row('SELECT phone_id, person_id, model, waiting, revoked_at FROM {rpos_phones} WHERE phone_id = :id', ['id' => $phone_id]);
        $person = $phone !== null ? Phone_list::person($this->db, (int) $phone['person_id']) : null;
        $waiting = $phone !== null && (int) $phone['waiting'] === 1 && $phone['revoked_at'] === null;
        if ($person === null || ($action !== 'unlink' && !$waiting)) {
            $this->refuse(404, 'not_found');
        }
        if ($action === 'approve' && (int) $phone['person_id'] === $me) {
            $this->refuse(403, 'own_phone');
        }
        $done = match ($action) {
            'approve' => \Radiance\Phones::approve($this->db, $phone_id, $me, $now),
            'reject' => \Radiance\Phones::reject($this->db, $phone_id, $me, $now),
            default => \Radiance\Phones::revoke($this->db, $phone_id, $me, $now),
        };
        if (!$done) {
            $this->refuse(404, 'not_found');
        }
        $log = ['approve' => 'phone.approved', 'reject' => 'phone.rejected', 'unlink' => 'phone.unlinked'][$action];
        \Radiance\Activity::log($this->db, $log, 'rpos_phones', (string) $phone_id, $person['name'] . ' · ' . (string) $phone['model'], null, null, $me);
        if ($action !== 'reject') {
            \Radiance\Push::soon($this->db);
        }
        $this->answer(['people' => Phone_list::people($this->db), 'me' => $me]);
    }

    /** @return array<string, mixed> */
    private function office_timesheet(): array
    {
        $branches = Timesheet_data::branches($this->db);
        [$from, $to, $location] = Timesheet_data::range($_GET, date('Y-m-d'), $branches);
        $list = static fn (array $map, string $key): array => array_map(static fn (int $id, string $name): array => [$key => $id, 'name' => $name], array_keys($map), array_values($map));

        return [
            'from' => $from, 'to' => $to, 'location' => $location,
            'branches' => $list($branches, 'location_id'),
            'people' => $list(Timesheet_data::people($this->db), 'person_id'),
            'sheet' => TimeClock::timesheet($this->db, $from, $to, $location),
            'refusals' => Timesheet_data::refusals($this->db, $from, $to, $location),
            'broken' => TimeClock::broken($this->db),
        ];
    }

    private function office_punch_void(int $punch_id, int $me): void
    {
        $body = $this->json();
        $person = Timesheet_data::void($this->db, $punch_id, is_string($body['reason'] ?? null) ? $body['reason'] : '', $me, date('Y-m-d H:i:s'));
        if ($person === null) {
            $this->refuse(422, 'not_fixed');
        }
        $this->answer(['person_id' => $person]);
    }

    private function office_punch_add(int $me): void
    {
        $body = $this->json();
        $text = static fn (string $k): string => is_scalar($body[$k] ?? null) ? (string) $body[$k] : '';
        if (!Timesheet_data::add($this->db, (int) $text('person_id'), (int) $text('location_id'), $text('kind'), $text('date'), $text('time'), $text('reason'), $me, date('Y-m-d H:i:s'))) {
            $this->refuse(422, 'not_fixed');
        }
        $this->answer(['person_id' => (int) $text('person_id')]);
    }

    /** @return array<string, mixed> the requests (the open one apart), the branches a request may be for */
    private function office_training(): array
    {
        $all = \Radiance\Training::all(\Radiance\ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT);
        $open = null;
        foreach ($all as $request) {
            if ($open === null && in_array($request['status'], ['new', 'scheduled'], true)) {
                $open = $request;
            }
        }
        $branches = Timesheet_data::branches($this->db);

        return [
            'open' => $open,
            'earlier' => array_values(array_filter($all, static fn (array $r): bool => $r !== $open)),
            'branches' => array_map(static fn (int $id, string $name): array => ['location_id' => $id, 'name' => $name], array_keys($branches), array_values($branches)),
            'ahead_days' => \Radiance\Training::AHEAD_DAYS,
        ];
    }

    private function office_training_request(int $me, DateTimeImmutable $now): void
    {
        $home = \Radiance\ShopMode::home(RPOS_TENANT_DIR);
        [$fields, $errors] = \Radiance\Training::check(self::office_text($this->json()), Timesheet_data::branches($this->db), date('Y-m-d'));
        if ($fields === null) {
            $this->refuse(422, 'invalid', [], ['errors' => array_map(static fn ($e): string => is_string($e) ? Lang::line($e) : '', $errors)]);
        }
        if (\Radiance\Training::open($home, RPOS_TENANT) !== null) {
            $this->refuse(409, 'training_open');
        }
        $row = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $me]);
        $saved = \Radiance\Training::save($home, RPOS_TENANT, \Radiance\AppConfig::get('company'), $fields, ['person_id' => $me, 'name' => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''))], $now);
        if ($saved === null) {
            $this->refuse(500, 'other');
        }
        \Radiance\Activity::log($this->db, 'shop.training_requested', 'rpos_training', $saved['id'],
            $saved['branch'] . ' · ' . $saved['participants'] . ' · ' . implode(', ', $saved['tracks']) . ' · ' . implode(', ', array_map(static fn (array $d): string => $d['date'] . ' ' . $d['time'], $saved['dates'])), null, null, $me);
        $this->answer(['request' => $saved]);
    }

    private function office_training_cancel(string $id, int $me, DateTimeImmutable $now): void
    {
        if (!\Radiance\Training::cancel(\Radiance\ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT, $id, $me, $now)) {
            $this->refuse(409, 'not_cancelled');
        }
        \Radiance\Activity::log($this->db, 'shop.training_cancelled', 'rpos_training', $id, '', null, null, $me);
        $this->answer([]);
    }

    /** A web form's fields are text: a JSON number (participants: 4, location_id: 1) read as the form sends it */
    private static function office_text(mixed $v): mixed
    {
        return is_array($v) ? array_map(self::office_text(...), $v) : (is_int($v) || is_float($v) ? (string) $v : $v);
    }

    /** @return array<string, mixed> what a new employee may be given: the jobs' switches and the branches (Employee_form) */
    private function office_jobs(int $me): array
    {
        $form = new Employee_form($this->db, $me);
        $layout = $form->new_layout();

        return [
            'jobs' => $layout['roles'],
            'branches' => array_values(array_map(static fn (array $b): array => ['location_id' => (int) $b['location_id'], 'name' => (string) $b['name']], array_filter($layout['branches'], static fn (array $b): bool => (bool) $b['can_grant']))),
            'me' => $me,
            'system' => $form->system(),
        ];
    }

    /** An employee added ($id null: with a job) or changed (never their grants), by the web's rules (Employee_form) */
    private function office_employee_save(?int $id, int $me): void
    {
        $form = new Employee_form($this->db, $me);
        $store = $form->store();
        $existing = null;
        if ($id !== null) {
            if (\Radiance\Support::is($this->db, $id) && !\Radiance\Support::is($this->db, $me)) {
                $this->refuse(403, 'not_editable', [], [], 'rpos_people_no_edit_super');
            }
            if (\Radiance\AccessKey::is($this->db, $id)) {
                Lang::load('rpos_access_key');
                $this->refuse(403, 'not_editable', [], [], 'rpos_access_key_no_employee');
            }
            $existing = $store->employee($id);
            if ($existing === null || (int) $existing['deleted'] !== 0) {
                $this->refuse(404, 'not_found');
            }
        }
        $body = self::office_text($this->json());
        // what the form would post: an employee's fields as they are, the body's over them
        $post = [];
        if ($existing !== null) {
            foreach (array_merge(array_keys(People_rules::FIELDS), ['gender', 'username']) as $field) {
                $post[$field] = $existing[$field] === null ? '' : (string) $existing[$field];
            }
            $language = (string) $existing['language_code'] . ':' . (string) $existing['language'];
            $post['language'] = (string) $existing['language_code'] !== '' && isset(Employee_rules::LANGUAGES[$language]) ? $language : ':';
        }
        foreach (array_merge(array_keys(People_rules::FIELDS), ['gender', 'username', 'password', 'repeat_password', 'language']) as $field) {
            if (array_key_exists($field, $body) && (is_string($body[$field]) || $body[$field] === null)) {
                $post[$field] = (string) $body[$field];
            }
        }
        $post += ['language' => ':'];
        if ($id === null) {
            // a new one: the job's switches, the branches picked once (as the wizard's Job and branch step sends them)
            $job = is_string($body['job'] ?? null) ? $body['job'] : '';
            $post['perm_role'] = $job;
            $post['grants'] = $form->new_layout()['roles'][$job] ?? [];
            $post['branches_mode'] = 'all';
            $post['branches'] = array_values(array_filter(is_array($body['branches'] ?? null) ? $body['branches'] : [], 'is_string'));
        }
        $checked = $form->checked($id, $existing, $post);
        if ($checked['errors'] !== []) {
            $this->refuse(422, 'invalid', [], ['errors' => array_map(static fn (array $e): string => People_rules::message($e), $checked['errors'])]);
        }
        try {
            $saved = $store->save($id, $checked['person']['person'], $checked['login']['employee'], $checked['grants']['grants'], $me, (string) ($this->device['platform'] ?? 'web'));
        } catch (\Radiance\RadianceIdAccountRefused $e) {
            // IAM P3a (#366), a Retired shop: Radiance ID didn't take it: 409 account_later (the shop's words in `message`), or the username's own words
            Lang::load('rpos_iam');
            if ($e->reason === 'username_taken') {
                $this->refuse(422, 'invalid', [], ['errors' => [Lang::line('employees_username_duplicate')]]);
            }
            $this->refuse(409, 'account_later', [], [], 'rpos_iam_account_later');
        }
        $this->answer(['employee' => $this->office_employee($store, $saved)]);
    }

    /** An employee deleted, as Employees > Delete does (Employee_form::undeletable) */
    private function office_employee_delete(int $id, int $me): void
    {
        $form = new Employee_form($this->db, $me);
        $existing = $form->store()->employee($id);
        if ($existing === null || (int) $existing['deleted'] !== 0) {
            $this->refuse(404, 'not_found');
        }
        if ($form->undeletable([$id])) {
            $this->refuse(409, 'not_deleted', [], [], 'employees_cannot_be_deleted');
        }
        try {
            $form->store()->delete([$id], $me, (string) ($this->device['platform'] ?? 'web'));
        } catch (\Radiance\RadianceIdAccountRefused) {
            Lang::load('rpos_iam');
            $this->refuse(409, 'account_later', [], [], 'rpos_iam_account_later');
        }
        $this->answer([]);
    }

    /** @return array<string, mixed> the employee as saved: the person, the sign-in (never a password), the grants held */
    private function office_employee(Employee_store $store, int $id): array
    {
        $row = (array) $store->employee($id);
        unset($row['hash_version']);
        foreach (['person_id', 'deleted'] as $field) {
            $row[$field] = (int) $row[$field];
        }

        return $row + ['grants' => array_map('strval', array_keys($store->grants($id)))];
    }

    /** @return array<string, mixed> Refer & earn, the person's own (as modules/refer's page; the demo a sample, nothing kept) */
    private function office_refer(int $me): array
    {
        $home = \Radiance\ShopMode::home(RPOS_TENANT_DIR);
        $demo = \Radiance\Demo::on();
        $person = $demo ? ['code' => \Radiance\Referrals::DEMO_CODE, 'gcash_name' => '', 'gcash_number' => '']
            : \Radiance\Referrals::ensure($home, RPOS_TENANT, $me, $this->office_name($me), (string) \Radiance\AppConfig::get('company'), new DateTimeImmutable('now'));
        $referrals = $demo ? [] : \Radiance\Referrals::referrals($home, RPOS_TENANT, $me);
        $counted = \Radiance\Referrals::counted($referrals);

        return [
            'link' => $person !== null ? \Radiance\Referrals::link((string) $person['code']) : null,
            'code' => $person !== null ? (string) $person['code'] : null,
            'level' => \Radiance\Referrals::level($counted),
            'next' => \Radiance\Referrals::next_level($counted),
            'counted' => $counted,
            'totals' => \Radiance\Referrals::totals($referrals),
            'referrals' => $referrals,
            'gcash' => ['name' => (string) ($person['gcash_name'] ?? ''), 'number' => (string) ($person['gcash_number'] ?? '')],
            'demo' => $demo,
        ];
    }

    /** POST refer/gcash: where the ₱500 goes, as modules/refer keeps it (the log keeps the number's last 4 digits only) */
    private function office_refer_gcash(int $me): void
    {
        if (\Radiance\Demo::on()) {
            $this->refuse(409, 'demo', [], [], 'rpos_refer_demo_no_save');
        }
        [$fields, $errors] = \Radiance\Referrals::check_gcash(self::office_text($this->json()));
        if ($fields === null) {
            $this->refuse(422, 'invalid', [], ['errors' => array_map(static fn ($e): string => is_string($e) ? Lang::line($e) : '', $errors)]);
        }
        $home = \Radiance\ShopMode::home(RPOS_TENANT_DIR);
        $now = new DateTimeImmutable('now');
        if (\Radiance\Referrals::ensure($home, RPOS_TENANT, $me, $this->office_name($me), (string) \Radiance\AppConfig::get('company'), $now) === null
            || !\Radiance\Referrals::save_gcash($home, RPOS_TENANT, $me, $fields, $now)) {
            $this->refuse(500, 'other');
        }
        \Radiance\Activity::log($this->db, 'person.referral_gcash', 'employees', (string) $me, $fields['gcash_name'] . ' · …' . substr($fields['gcash_number'], -4), null, null, $me);
        $this->answer($this->office_refer($me));
    }

    /** POST web-pass {page}: a one-time link that opens that page of this shop already signed in (core/WebPass) */
    /**
     * POST sales/<id>/email {type} (apps#54): a sale's printout emailed to its customer, by the web's own rules and mail
     * (Sales_send, as Sales::send_receipt / send_pdf): another cashier's held sale (409 held, #219), a sale not the
     * person's own (404 not_found, #425), a voided one (409 voided, #97), a customer with no address (422 no_email)
     */
    private function office_sale_email(int $sale_id, int $me): void
    {
        $body = $this->json();
        $type = is_string($body['type'] ?? null) ? $body['type'] : '';
        if (!in_array($type, Sales_send::TYPES, true)) {
            $this->refuse(422, 'type');
        }
        $store = new \Radiance\Pos\SqliteStore($this->db);
        $sale = $sale_id > 0 ? ($store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;
        if ($sale === null || !Sales_send::may_open_sale($this->db, $me, $sale_id)) {
            $this->refuse(404, 'not_found');
        }
        if (Sales_send::held_by_another($this->db, $me, $sale)) {
            \Radiance\Activity::log($this->db, 'sale.refused', 'sales', $sale_id, 'POS ' . $sale_id . ' · held by another cashier · email', null, null, $me);
            $this->refuse(409, 'held');
        }
        if (Sales_send::voided($sale)) {
            $this->refuse(409, 'voided');
        }
        $register = new \Radiance\Pos\Register($store, $me, new DateTimeImmutable('now'));
        [$outcome, $to] = Sales_send::deliver(new \Sales_receipt($this->db, $store, $register, $me), $this->db, $me, $sale_id, $type) + [1 => ''];
        match ($outcome) {
            'sent' => $this->answer(['sent_to' => $to, 'type' => $type]),
            'no_email' => $this->refuse(422, 'no_email'),
            'not_set_up' => $this->refuse(409, 'mail_not_set_up'),
            'unsent' => $this->refuse(502, 'unsent'),
            default => $this->refuse(404, 'not_found'),
        };
    }

    private function office_web_pass(int $me, DateTimeImmutable $now): void
    {
        $body = $this->json();
        $page = \Radiance\WebPass::page(is_string($body['page'] ?? null) ? $body['page'] : '');
        if ($page === null) {
            $this->refuse(422, 'page');
        }
        $at = $now->getTimestamp();
        $token = \Radiance\WebPass::make($this->db, $me, (int) $this->device['device_id'], $page, $at);
        $this->answer(['url' => BASE_URL . 'login/pass?t=' . $token, 'expires_at' => $at + \Radiance\WebPass::SECONDS]);
    }

    /**
     * POST settings {tab, fields}: a tab the shop saves (core/SettingsTabs::SHOP), as the web's Settings saves it
     * (RposConfig\Saves: the same rules, writes and activity lines, by the person); never a tab that stays Radiance
     * support's (403 system_only), a tab not there (422 tab), nor by someone who may not save it (403 grant)
     */
    private function office_settings_save(int $me): void
    {
        require_once dirname(__DIR__, 2) . '/config/lib/Saves.php';
        foreach (\RposConfig\Saves::LANG as $file) {
            Lang::load($file);
        }
        $body = $this->json();
        $tab = is_string($body['tab'] ?? null) ? $body['tab'] : '';
        if (in_array($tab, \Radiance\SettingsTabs::SUPPORT, true)) {
            $this->refuse(403, 'system_only');
        }
        if (!in_array($tab, \Radiance\SettingsTabs::SHOP, true)) {
            $this->refuse(422, 'tab');
        }
        // the tab of a feature the admin has off for the shop (#326: Time clock, E-wallets, Invoice): not the shop's
        if (!\Radiance\Features::tab_on($tab)) {
            $this->feature_off(\Radiance\Features::TABS[$tab]);
        }
        if (!\Radiance\SettingsTabs::may_edit($this->db, $me, $tab)) {
            $this->refuse(403, 'grant');
        }
        $fields = $body['fields'] ?? [];
        if (!is_array($fields) || ($fields !== [] && array_is_list($fields))) {
            $this->refuse(400, 'body');
        }
        $result = \RposConfig\Saves::save($this->db, $tab, self::office_fields($fields), $me);
        if (!$result['saved']) {
            $this->refuse(422, 'invalid', [], ['errors' => array_map('strval', $result['errors'])]);
        }
        // what was saved, read back as the pull carries it: app_config's key and value (never a secret, as the pull),
        // and a tab of rows its table's rows
        $stored = \RposConfig\Store::config($this->db);
        $values = [];
        foreach (array_keys($result['values']) as $key) {
            if (!in_array((string) $key, \Radiance\Sync\Tables::SECRET_CONFIG_KEYS, true)) {
                $values[(string) $key] = $stored[(string) $key] ?? '';
            }
        }
        $answer = ['tab' => $tab, 'values' => $values, 'warnings' => array_values(array_map('strval', $result['warnings']))];
        if ($tab === 'reward' || $tab === 'table') {
            $answer['rows'] = $tab === 'reward'
                ? array_map(static fn (array $r): array => ['package_id' => (int) $r['package_id'], 'package_name' => (string) $r['package_name'], 'points_percent' => (float) $r['points_percent'], 'deleted' => (int) $r['deleted']],
                    $this->db->select('SELECT package_id, package_name, points_percent, deleted FROM {customers_packages} WHERE deleted = 0 ORDER BY package_id'))
                : array_map(static fn (array $r): array => ['dinner_table_id' => (int) $r['dinner_table_id'], 'name' => (string) $r['name'], 'status' => (int) $r['status'], 'deleted' => (int) $r['deleted']],
                    $this->db->select('SELECT dinner_table_id, name, status, deleted FROM {dinner_tables} WHERE deleted = 0 ORDER BY dinner_table_id'));
        }
        $this->answer($answer + ['editable' => \Radiance\SettingsTabs::editable($this->db, $me, true)]);
    }

    /**
     * A tab's fields as its web form posts them: text as it is, a number as its text, true "1" and false "" (a box left
     * unticked posts its hidden ""), null not posted at all; lists and rows (name[], name[id]) the same, inside
     */
    private static function office_fields(array $fields): array
    {
        $post = [];
        foreach ($fields as $key => $value) {
            if ($value === null) {
                continue;
            }
            $post[$key] = match (true) {
                is_array($value) => self::office_fields($value),
                is_bool($value) => $value ? '1' : '',
                is_int($value), is_float($value) => (string) $value,
                default => $value,
            };
        }

        return $post;
    }

    private function office_name(int $me): string
    {
        $row = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $me]);

        return trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
    }
}
