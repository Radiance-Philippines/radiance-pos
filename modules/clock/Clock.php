<?php
use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\TimeClock;

/**
 * The time clock on a branch's PC (#173; docs/android/DESIGN.md section 6): a full-screen page with the branch's QR,
 * new every 30 seconds, that each person scans with their own linked phone (Radiance Kasama, retired #344) to time in and
 * out. The QR shows on the PC the owner set as that branch's time clock (a cookie, HttpOnly, 400 days; its token kept
 * hashed), and on a PC where the register was opened at a branch (#202: core/TimeClock::remember_pc, a signed cookie;
 * its sign-in page and its top bar show the same QR); that PC needs no one signed in.
 *
 *   GET  clock          on the time-clock PC: the QR page; else, for the owner or an admin: which branch this PC
 *                       is for, and Use this PC; else: what this page is, and who sets it up
 *   GET  clock/qr       the QR now and the seconds it has left (JSON), for the time-clock PC only
 *   POST clock/use      this PC becomes the branch's time clock (the one before it stops)
 *   POST clock/stop     this PC (or the branch's) stops being the time clock
 * Setting up is for the Settings grant (the shop's owner or admin); it's in the activity log.
 * The shop's time clock off (#210, Settings > Time clock): every one of these says so instead (views/off.php, with the
 * button to the switch for the owner or an admin); clock/qr answers 403 {"ok": false, "error": "clock_off"}, so a QR
 * card already on a screen goes away and the kiosk reloads into its off page (ts/rpos-clock.ts).
 * While phones can't time in (#344, core/TimeClock::PHONES_PAUSED; Radiance Kasama is retired): no QR anywhere. The
 * kiosk and the top bar's dialog say it's paused (views/paused.php), the setup page says so in place of its steps, and
 * clock/qr answers 403 {"ok": false, "error": "phones_paused"} (a card already on a screen goes away, a kiosk reloads
 * into its paused page). Setting a PC up still works; nothing kept is touched.
 */
class Clock extends Trongate
{
    public const DAYS = 400;

    private ?Db $db = null;

    public function index(): void
    {
        $this->open();
        if (!TimeClock::on($this->db)) {
            $this->off();

            return;
        }
        $device = $this->device();
        $me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($device !== null && !isset($_GET['setup'])) {
            header('Cache-Control: no-store');
            require __DIR__ . '/views/kiosk.php';

            return;
        }
        if ($me <= 0) {
            // no one signed in on a PC that isn't a time clock: a short page of its own (the layout is for the signed in)
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><meta name="robots" content="noindex"><title>' . rpos_t('rpos_clock_title') . '</title>'
                . '<body style="font: 17px/1.5 system-ui, sans-serif; max-width: 32em; margin: 3em auto; padding: 0 1em; color: #1c1917">'
                . '<h1 style="font-size: 22px">' . rpos_t('rpos_clock_title') . '</h1><p data-rpos-clock-not-here>' . rpos_t('rpos_clock_not_here') . '</p>'
                . '<p><a href="' . rpos_e(rpos_url('login')) . '">' . rpos_t('rpos_clock_sign_in') . '</a></p></body>';

            return;
        }
        if (!self::may($this->db, $me)) {
            http_response_code(403);
            $this->templates->radiance(['title' => Lang::line('rpos_clock_title'), 'view_module' => 'clock', 'view_file' => 'not_here', 'signed_in' => true]);

            return;
        }
        $this->templates->radiance([
            'title' => Lang::line('rpos_clock_title'),
            'view_module' => 'clock',
            'view_file' => 'setup',
            'menu_module' => 'office',
            'branches' => $this->branches(),
            // the PC the owner set (a register opened here doesn't make it one to stop: #202)
            'device' => $device !== null && $device['device_id'] > 0 ? $device : null,
            'key_ok' => TimeClock::key() !== '',
        ]);
    }

    public function qr(): void
    {
        $this->open();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (!TimeClock::on($this->db)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'clock_off']);

            return;
        }
        // phones can't time in (#344): no QR is made
        if (\Radiance\TimeClock::PHONES_PAUSED) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'phones_paused']);

            return;
        }
        $device = $this->device();
        $key = TimeClock::key();
        if ($device === null || $key === '') {
            http_response_code(403);
            echo json_encode(['ok' => false]);

            return;
        }
        $now = time();
        // where this PC asks from: a phone on the same network may time in without its location (#203)
        TimeClock::seen($this->db, (int) $device['location_id'], (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $now);
        echo json_encode([
            'ok' => true,
            'qr' => TimeClock::qr(RPOS_TENANT, $device['location_id'], TimeClock::window($now), $key),
            'left' => TimeClock::WINDOW - $now % TimeClock::WINDOW,
            'time' => date(str_replace(':s', '', AppConfig::get('timeformat', 'h:i A')), $now),
        ]);
    }

    public function use(): void
    {
        $this->open();
        $me = $this->setup_person();
        if (!TimeClock::on($this->db)) {
            $this->off();

            return;
        }
        $location_id = (int) ($_POST['location_id'] ?? 0);
        $branches = $this->branches();
        if (!isset($branches[$location_id]) || TimeClock::key() === '') {
            http_response_code(422);
            redirect(BASE_URL . 'clock?setup=1');

            return;
        }
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 80);
        $value = TimeClock::set_device($this->db, $location_id, $name, $me, date('Y-m-d H:i:s'));
        setcookie(self::cookie_name(), $value, self::options(time() + self::DAYS * 86400));
        \Radiance\Activity::log($this->db, 'clock.device_set', 'stock_locations', (string) $location_id, $branches[$location_id] . ($name !== '' ? ' · ' . $name : ''));
        redirect(BASE_URL . 'clock');
    }

    public function stop(): void
    {
        $this->open();
        $this->setup_person();
        if (!TimeClock::on($this->db)) {
            $this->off();

            return;
        }
        $location_id = (int) ($_POST['location_id'] ?? 0);
        if (isset($this->branches()[$location_id])) {
            TimeClock::end_device($this->db, $location_id, date('Y-m-d H:i:s'));
            \Radiance\Activity::log($this->db, 'clock.device_ended', 'stock_locations', (string) $location_id, $this->branches()[$location_id]);
        }
        setcookie(self::cookie_name(), '', self::options(time() - 86400));
        redirect(BASE_URL . 'clock?setup=1');
    }

    /**
     * The shop's time clock is off (#210): a page that says so, 409. Signed in, in the layout (views/off.php): the owner
     * or an admin get the button to the switch, anyone else is told to ask them. No one signed in (a branch PC): a short
     * page of its own, which looks again every minute on a PC that was a time clock, so it comes back by itself once
     * the time clock is turned on.
     */
    private function off(): void
    {
        http_response_code(409);
        header('Cache-Control: no-store');
        $me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($me > 0) {
            $this->templates->radiance(['title' => Lang::line('rpos_clock_title'), 'view_module' => 'clock', 'view_file' => 'off', 'menu_module' => 'office',
                // the switch is Settings > Time clock: whoever may save that tab (core/SettingsTabs, #320)
                'can_turn_on' => self::may($this->db, $me) && \Radiance\SettingsTabs::may_edit($this->db, $me, 'clock')]);

            return;
        }
        $was_clock = isset($_COOKIE[TimeClock::cookie_name()]) || isset($_COOKIE[TimeClock::cookie_name('pc')]);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><meta name="robots" content="noindex">'
            . ($was_clock ? '<meta http-equiv="refresh" content="60">' : '') . '<title>' . rpos_t('rpos_clock_title') . '</title>'
            . '<body style="font: 17px/1.5 system-ui, sans-serif; max-width: 32em; margin: 3em auto; padding: 0 1em; color: #1c1917">'
            . '<h1 style="font-size: 22px">' . rpos_t('rpos_clock_title') . '</h1><p data-rpos-clock-off-page>' . rpos_t('rpos_clock_off_lead') . ' ' . rpos_t('rpos_clock_off_ask') . '</p>'
            . '<p><a href="' . rpos_e(rpos_url('login')) . '">' . rpos_t('rpos_clock_off_sign_in') . '</a></p></body>';
    }

    /** Who sets a PC up: the Settings grant, not Radiance support's own person */
    public static function may(object $db, int $person_id): bool
    {
        return Grants::has_module($db, $person_id, 'config');
    }

    public static function cookie_name(): string
    {
        return TimeClock::cookie_name();
    }

    /**
     * This PC, if it is a branch's time clock: the one the owner set (device_id > 0), else the branch the register was
     * opened at here (#202, device_id 0)
     * @return array{device_id: int, location_id: int, name: string, branch: string}|null
     */
    private function device(): ?array
    {
        return TimeClock::this_pc($this->db, $_COOKIE);
    }

    private function setup_person(): int
    {
        $me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || $me <= 0 || !self::may($this->db, $me) || \Radiance\Support::viewing() > 0) {
            http_response_code(403);
            exit;
        }

        return $me;
    }

    /** The branches, not archived: location_id => name */
    private function branches(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0 ORDER BY location_id') as $r) {
            $out[(int) $r['location_id']] = (string) $r['location_name'];
        }

        return $out;
    }

    private static function options(int $expires): array
    {
        $session = session_get_cookie_params();

        return ['expires' => $expires, 'path' => (string) ($session['path'] ?: '/'), 'secure' => (bool) $session['secure'], 'httponly' => true, 'samesite' => 'Lax'];
    }

    private function open(): void
    {
        $this->db = new Db();
        foreach (['rpos_clock', 'common'] as $file) {
            Lang::load($file);
        }
    }
}
