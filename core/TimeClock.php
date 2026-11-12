<?php
namespace Radiance;

/**
 * The time clock that can't be cheated (#173; owner, 2026-10-31: "hindi ako maduduya ng mga empleyado"; dialog: the QR
 * on the shop PC, the phone locked to one person, GPS at the shop; docs/android/DESIGN.md section 6; migration 0028).
 * A punch is true when all of these hold:
 *   1. the QR on the branch's time-clock PC, which changes every WINDOW seconds: HMAC of the shop, the branch and the
 *      window, with a key derived from the shop's ENCRYPTION_KEY (as Bir_device's); the PC asks the server for each
 *      one, so its own clock doesn't matter, and a photo of it is good for at most two windows;
 *   2. the phone linked to that person, whose key proved it lives in the phone's hardware (core/Phones "attested"),
 *      signing the request (modules/api);
 *   3. the phone at the branch: its GPS at the branch's spot (within its radius, plus the fix's accuracy, at most
 *      MAX_ACCURACY; the fix fresh, MAX_FIX_AGE; never a mock location), or, when the phone has no usable location
 *      (off, refused, old or too rough), the phone on the same network as the branch's time-clock PC: the same public
 *      address the PC asked for its QR from within SEEN seconds (#203; owner, 2026-11-01: "Location O shop Wi-Fi").
 *      A location that says far still refuses, whatever the network. Each punch keeps which proof it was;
 *   4. the time is the server's.
 * The PC is the one the owner set (a signed cookie, its token kept hashed), so the QR can't be opened at home. Punches
 * and fixes are chained (each holds the previous one's hash) and never changed or deleted (triggers); a refusal is
 * kept with its reason. Unit-tested: tests/TimeClockTest.php.
 *
 * The shop's switch (#210; owner, 2026-11-02: "only show if the time clock feature is enabled"; his dialog: a switch in
 * Settings for the owner or an admin, every shop starting off, the demo on): app_config SWITCH, '1' on, anything else
 * (no value: every shop until its owner turns it on) off. Off, no PC is a time clock (this_pc), so the sign-in page
 * and the top bar are as in a shop without one, and no punch is taken; the punches, fixes, refusals, phones, PCs and
 * spots stay as they are, and show again when it is turned back on.
 */
final class TimeClock
{
    /**
     * Phones can't time in for now (#344; owner, 2026-11-12: Radiance Kasama decommissioned, "Ngayon na", so phone
     * clock-in pauses until the Radiance POS app for Android has it). Its own switch, apart from Kasama's
     * (core/Phones::RETIRED): the time clock moves into the Radiance POS app (its own sync route, next), and turning
     * this off brings the QR back for it without touching Kasama's refusal. While true: no QR anywhere (the sign-in
     * page's card is gone, clock/qr refuses 403 kasama_retired); the PC's Time clock button, its kiosk, its setup, the
     * timesheet and Settings > Time clock say it's paused (modules/clock, modules/login, modules/timesheet,
     * modules/config); Help and the tutorials swap their time clock pages for that (core/Help, core/Tutorials). The
     * hours, fixes, refusals, spots and PCs stay as they are. Before turning it off, word the QR's "how" lines
     * (rpos_clock_kiosk_how, Help's and the tutorial's time-clock) for the Radiance POS app.
     */
    public const PHONES_PAUSED = true;
    /** app_config: the shop's Time clock switch (#210, Settings > Time clock) */
    public const SWITCH = 'rpos_time_clock';
    public const WINDOW = 30;
    public const RADIUS = 100;
    public const MAX_ACCURACY = 100;
    public const MAX_FIX_AGE = 60;
    /** How long a branch PC's address counts for the Wi-Fi proof after its last QR (#203) */
    public const SEEN = 300;
    private const LABEL = 'radiance-pos time clock';
    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /** The QR key from the shop's ENCRYPTION_KEY ('' when the shop has none: no time clock then) */
    public static function key(?string $encryption_key = null): string
    {
        if ($encryption_key === null) {
            require_once dirname(__DIR__) . '/modules/config/lib/Crypt.php';
            $encryption_key = \RposConfig\Crypt::key();
        }

        return $encryption_key === '' ? '' : hash_hkdf('sha256', $encryption_key, 32, self::LABEL);
    }

    /**
     * Whether the shop uses the time clock (#210): the feature in the shop (core/Features, #326: the admin's switch wins)
     * and its switch on in Settings > Time clock; no value is off. Read once a request (#330: \Db::memo(), until anything
     * is written, so turn() in the same request is seen)
     */
    public static function on(object $db): bool
    {
        return Features::on('time_clock') && self::switched_on($db);
    }

    /**
     * The shop's own switch (Settings > Time clock), whatever the admin says: kept while the feature is off, and what
     * comes back when it's on again
     */
    public static function switched_on(object $db): bool
    {
        return \Db::kept($db, 'app_config:' . self::SWITCH, static fn (object $db): bool
            => (string) ($db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => self::SWITCH]) ?? '') === '1');
    }

    /**
     * The shop's time clock turned on or off (#210: Settings > Time clock, by the owner or an admin; the demo's seed):
     * the switch and its line in the activity log (clock.turned_on / clock.turned_off, the value before and after), in
     * one transaction; nothing else is touched. false when it already was so (nothing written).
     */
    public static function turn(object $db, bool $on, ?int $by = null): bool
    {
        return (bool) $db->transaction(static function (object $db) use ($on, $by): bool {
            $was = $db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => self::SWITCH]);
            if (((string) ($was ?? '') === '1') === $on) {
                return false;
            }
            $value = $on ? '1' : '0';
            if ($was === null) {
                $db->insert('app_config', ['key' => self::SWITCH, 'value' => $value]);
            } else {
                $db->update('app_config', ['value' => $value], '`key` = :k', ['k' => self::SWITCH]);
            }
            Activity::log($db, $on ? 'clock.turned_on' : 'clock.turned_off', 'app_config', self::SWITCH, ($on ? 'off' : 'on') . ' → ' . ($on ? 'on' : 'off'),
                [self::SWITCH => $was], [self::SWITCH => $value], $by);

            return true;
        });
    }

    public static function window(int $now): int
    {
        return intdiv($now, self::WINDOW);
    }

    /** What the branch's QR holds in a window: "rposclock:1:<shop>:<branch>:<window>:<mac>" */
    public static function qr(string $slug, int $location_id, int $window, string $key): string
    {
        return 'rposclock:1:' . $slug . ':' . $location_id . ':' . $window . ':' . self::mac($slug, $location_id, $window, $key);
    }

    private static function mac(string $slug, int $location_id, int $window, string $key): string
    {
        return rtrim(strtr(base64_encode(substr(hash_hmac('sha256', $slug . '|' . $location_id . '|' . $window, $key, true), 0, 16)), '+/', '-_'), '=');
    }

    /**
     * A scanned QR: the branch, if it is this shop's and of this window or the one before
     * @return array{ok: bool, error?: string, location_id?: int, window?: int}
     */
    public static function check_qr(string $text, string $slug, int $now, string $key): array
    {
        if ($key === '' || preg_match('/^rposclock:1:([a-z0-9_-]+):(\d{1,9}):(\d{1,12}):([A-Za-z0-9_-]{22})$/D', $text, $m) !== 1 || $m[1] !== $slug) {
            return ['ok' => false, 'error' => 'qr'];
        }
        $location_id = (int) $m[2];
        $window = (int) $m[3];
        $current = self::window($now);
        if (!hash_equals(self::mac($slug, $location_id, $window, $key), $m[4])) {
            return ['ok' => false, 'error' => 'qr'];
        }
        if ($window !== $current && $window !== $current - 1) {
            return ['ok' => false, 'error' => 'qr_expired'];
        }

        return ['ok' => true, 'location_id' => $location_id, 'window' => $window];
    }

    // ---- the PC that shows a branch's QR ----

    /** @return string the cookie's value for the PC set as the branch's time clock: "<device_id>.<token>" */
    public static function set_device(object $db, int $location_id, string $name, int $by, string $at): string
    {
        $token = bin2hex(random_bytes(24));
        $db->transaction(static function (object $db) use ($location_id, $name, $by, $at, $token, &$id): void {
            $db->exec('UPDATE {rpos_clock_devices} SET revoked_at = :at WHERE location_id = :l AND revoked_at IS NULL', ['at' => $at, 'l' => $location_id]);
            $db->exec('INSERT INTO {rpos_clock_devices} (location_id, token_hash, name, set_by, set_at) VALUES (:l, :h, :n, :by, :at)', ['l' => $location_id, 'h' => hash('sha256', $token), 'n' => mb_substr($name, 0, 80), 'by' => $by, 'at' => $at]);
            $id = (int) $db->value('SELECT MAX(device_id) FROM {rpos_clock_devices} WHERE location_id = :l', ['l' => $location_id]);
        });

        return $id . '.' . $token;
    }

    /**
     * The PC a cookie names, if it is still the branch's time clock
     * @return array{device_id: int, location_id: int, name: string}|null
     */
    public static function device(object $db, string $cookie): ?array
    {
        if (preg_match('/^(\d{1,9})\.([0-9a-f]{48})$/D', $cookie, $m) !== 1) {
            return null;
        }
        $row = $db->row('SELECT device_id, location_id, name, token_hash FROM {rpos_clock_devices} WHERE device_id = :id AND revoked_at IS NULL', ['id' => (int) $m[1]]);
        if ($row === null || !hash_equals((string) $row['token_hash'], hash('sha256', $m[2]))) {
            return null;
        }

        return ['device_id' => (int) $row['device_id'], 'location_id' => (int) $row['location_id'], 'name' => (string) $row['name']];
    }

    public static function end_device(object $db, int $location_id, string $at): void
    {
        $db->exec('UPDATE {rpos_clock_devices} SET revoked_at = :at WHERE location_id = :l AND revoked_at IS NULL', ['at' => $at, 'l' => $location_id]);
    }

    // ---- the branch a PC is at, from the register opened on it (#202) ----
    // Owner, 2026-11-01: "an owner / admin is not on the branch all the time ... only one pc on the branch ... the time
    // clock should be un-attended and not be separate on the pos"; his dialog: "From who signs in there". The PC that
    // opens the register at a branch keeps that branch in a signed cookie (no row, nothing to set up): its sign-in page
    // and its top bar then show that branch's QR. What still stops a time in from elsewhere: the phone's GPS at the
    // branch, the person's own proven phone, and a QR that changes every 30 seconds.

    private const PC_VERSION = '1';

    /** The PC cookie's name and the owner-set time-clock PC's (modules/clock), for this shop */
    public static function cookie_name(string $kind = 'device'): string
    {
        return ($kind === 'pc' ? 'rpos_clockpc_' : 'rpos_clock_') . preg_replace('/[^a-z0-9]/', '', defined('RPOS_TENANT') ? (string) RPOS_TENANT : '');
    }

    /** The PC cookie's value for a branch: "1.<branch>.<mac>", the mac over the shop, the branch and the version */
    public static function pc_value(string $slug, int $location_id, string $key): string
    {
        return self::PC_VERSION . '.' . $location_id . '.' . self::pc_mac($slug, $location_id, $key);
    }

    /** The branch a PC cookie names, if this shop's key signed it for this shop; else null */
    public static function pc_location(string $cookie, string $slug, string $key): ?int
    {
        if ($key === '' || preg_match('/^' . self::PC_VERSION . '\.(\d{1,9})\.([A-Za-z0-9_-]{22})$/D', $cookie, $m) !== 1) {
            return null;
        }

        return hash_equals(self::pc_mac($slug, (int) $m[1], $key), $m[2]) ? (int) $m[1] : null;
    }

    private static function pc_mac(string $slug, int $location_id, string $key): string
    {
        return rtrim(strtr(base64_encode(substr(hash_hmac('sha256', 'pc|' . self::PC_VERSION . '|' . $slug . '|' . $location_id, $key, true), 0, 16)), '+/', '-_'), '=');
    }

    /**
     * The register opened at a branch on this PC (Sales::open): the PC keeps that branch, a cookie set only when it
     * changes (HttpOnly, the shop's path, 400 days); nothing without the shop's key or the shop's name. Kept while the
     * shop's time clock is off too (#210: a cookie, nothing on screen), so its QR is there as soon as it is turned on.
     */
    public static function remember_pc(int $location_id): void
    {
        $key = self::key();
        $slug = defined('RPOS_TENANT') ? (string) RPOS_TENANT : '';
        if ($key === '' || $slug === '' || $location_id <= 0 || headers_sent()) {
            return;
        }
        $value = self::pc_value($slug, $location_id, $key);
        if (($_COOKIE[self::cookie_name('pc')] ?? null) === $value) {
            return;
        }
        $session = session_get_cookie_params();
        setcookie(self::cookie_name('pc'), $value, ['expires' => time() + 400 * 86400, 'path' => (string) ($session['path'] ?: '/'), 'secure' => (bool) $session['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE[self::cookie_name('pc')] = $value;
    }

    /**
     * This PC's time clock, if it is one: the PC the owner set for a branch (its device cookie, modules/clock), else the
     * branch the register was opened at here; the branch must still be open (not archived). None while the shop's
     * time clock is off (#210), whatever the cookies.
     * @param array<string, mixed> $cookies the request's cookies
     * @return array{device_id: int, location_id: int, name: string, branch: string}|null
     */
    public static function this_pc(object $db, array $cookies): ?array
    {
        $key = self::key();
        if ($key === '' || !self::on($db)) {
            return null;
        }
        $device = is_string($cookies[self::cookie_name()] ?? null) ? self::device($db, (string) $cookies[self::cookie_name()]) : null;
        if ($device === null && is_string($cookies[self::cookie_name('pc')] ?? null)) {
            $location_id = self::pc_location((string) $cookies[self::cookie_name('pc')], defined('RPOS_TENANT') ? (string) RPOS_TENANT : '', $key);
            $device = $location_id !== null ? ['device_id' => 0, 'location_id' => $location_id, 'name' => ''] : null;
        }
        if ($device === null) {
            return null;
        }
        $branch = $db->value('SELECT location_name FROM {stock_locations} WHERE location_id = :l AND deleted = 0', ['l' => $device['location_id']]);

        return $branch === null ? null : $device + ['branch' => (string) $branch];
    }

    // ---- the branch PC's network (#203) ----

    /**
     * The network an address is on, as the Wi-Fi proof compares it: an IPv4 address itself (the shop's one shared
     * address behind its router), an IPv4-mapped IPv6 one as that IPv4; an IPv6 address by its /64 (each device on the
     * same Wi-Fi has its own address, sharing the network's /64; the coordinator, 2026-11-01). '' when not an address
     */
    public static function network(string $address): string
    {
        $bytes = @inet_pton(trim($address));
        if (!is_string($bytes)) {
            return '';
        }
        if (strlen($bytes) === 16 && substr($bytes, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $bytes = substr($bytes, 12);
        }
        if (strlen($bytes) === 4) {
            return (string) inet_ntop($bytes);
        }

        return inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * The branch's time-clock PC asked for a QR from this public address: its network kept (one row for each network
     * the PC is seen on, so a PC on both IPv4 and IPv6 is matched on either), at most once a minute
     */
    public static function seen(object $db, int $location_id, string $address, int $now): void
    {
        $network = self::network($address);
        if ($location_id <= 0 || $network === '') {
            return;
        }
        $db->exec('INSERT INTO {rpos_clock_seen} (location_id, address, seen_at) VALUES (:l, :a, :t)'
            . ' ON CONFLICT (location_id, address) DO UPDATE SET seen_at = excluded.seen_at WHERE excluded.seen_at - seen_at >= 60',
            ['l' => $location_id, 'a' => $network, 't' => $now]);
    }

    /**
     * Whether the phone's address is on a network the branch's time-clock PC asked for a QR from within SEEN seconds:
     * the same IPv4, or the same IPv6 /64; an IPv4 phone and a PC seen only on IPv6 (or the other way round) don't match
     */
    public static function on_pc_network(object $db, int $location_id, string $address, int $now): bool
    {
        $network = self::network($address);

        return $network !== '' && (int) $db->value('SELECT COUNT(*) FROM {rpos_clock_seen} WHERE location_id = :l AND address = :a AND seen_at >= :since',
            ['l' => $location_id, 'a' => $network, 'since' => $now - self::SEEN]) > 0;
    }

    /** Whether a PC shows the branch's QR: one the owner set, or one that asked for it within SEEN seconds (#202) */
    public static function has_pc(object $db, int $location_id, int $now): bool
    {
        return (int) $db->value('SELECT COUNT(*) FROM {rpos_clock_devices} WHERE location_id = :l AND revoked_at IS NULL', ['l' => $location_id]) > 0
            || (int) $db->value('SELECT COUNT(*) FROM {rpos_clock_seen} WHERE location_id = :l AND seen_at >= :since', ['l' => $location_id, 'since' => $now - self::SEEN]) > 0;
    }

    // ---- the branch's spot ----

    /** @return array{lat: float, lng: float, radius: int}|null */
    public static function spot(object $db, int $location_id): ?array
    {
        $row = $db->row('SELECT lat, lng, radius FROM {rpos_clock_spots} WHERE location_id = :l', ['l' => $location_id]);

        return $row === null ? null : ['lat' => (float) $row['lat'], 'lng' => (float) $row['lng'], 'radius' => (int) $row['radius']];
    }

    public static function set_spot(object $db, int $location_id, float $lat, float $lng, int $radius, int $by, string $at): void
    {
        $db->exec('INSERT INTO {rpos_clock_spots} (location_id, lat, lng, radius, set_by, set_at) VALUES (:l, :lat, :lng, :r, :by, :at)'
            . ' ON CONFLICT (location_id) DO UPDATE SET lat = excluded.lat, lng = excluded.lng, radius = excluded.radius, set_by = excluded.set_by, set_at = excluded.set_at',
            ['l' => $location_id, 'lat' => $lat, 'lng' => $lng, 'r' => max(30, min(1000, $radius)), 'by' => $by, 'at' => $at]);
    }

    /** Metres between two points (haversine) */
    /** A distance as a person reads it: "85 m", "1.2 km", "486 km" (owner, 2026-11-01: never "485543 m") */
    public static function far(int $metres): string
    {
        return $metres < 1000 ? $metres . ' m' : ($metres < 100000 ? number_format($metres / 1000, 1) . ' km' : number_format((int) round($metres / 1000)) . ' km');
    }

    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $dlat = deg2rad($lat2 - $lat1);
        $dlng = deg2rad($lng2 - $lng1);
        $a = sin($dlat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dlng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    // ---- a punch ----

    /**
     * A time in or out from a person's phone (modules/api punch). Refusals are kept (rpos_punch_refusals) with the reason.
     * @param array<string, mixed> $phone the phone's row (core/Phones::verify)
     * @param array<string, mixed> $body qr, kind (in|out), lat, lng, accuracy (m), age (s since the fix), mock
     * @param string $address the phone's public address (the request's), for the Wi-Fi proof (#203)
     * The shop's time clock off (#210): refused, 'clock_off', and nothing kept (no time clock, no try at one).
     * @return array{ok: bool, error?: string, punch_id?: int, kind?: string, at?: string, location_id?: int, distance?: int, proof?: string}
     */
    public static function punch(object $db, string $slug, array $phone, array $body, int $now, string $key, string $address = ''): array
    {
        if (!self::on($db)) {
            return ['ok' => false, 'error' => 'clock_off', 'location_id' => 0];
        }
        $person_id = (int) $phone['person_id'];
        $refuse = static function (string $error, int $location_id = 0, ?int $distance = null, ?float $accuracy = null) use ($db, $person_id, $phone, $now): array {
            $db->exec('INSERT INTO {rpos_punch_refusals} (person_id, phone_id, location_id, at, reason, distance, accuracy) VALUES (:p, :ph, :l, :at, :r, :d, :a)',
                ['p' => $person_id, 'ph' => (int) $phone['phone_id'], 'l' => $location_id, 'at' => date('Y-m-d H:i:s', $now), 'r' => $error, 'd' => $distance, 'a' => $accuracy]);

            return ['ok' => false, 'error' => $error, 'location_id' => $location_id] + ($distance !== null ? ['distance' => $distance] : []);
        };
        if (!in_array($phone['attested'] ?? '', ['tee', 'strongbox'], true)) {
            return $refuse('not_proven');
        }
        $qr = self::check_qr(is_string($body['qr'] ?? null) ? $body['qr'] : '', $slug, $now, $key);
        if (!$qr['ok']) {
            return $refuse($qr['error']);
        }
        $location_id = $qr['location_id'];
        // a PC shows this branch's QR: one the owner set, or a branch PC that asked for it lately (#202)
        if (!self::has_pc($db, $location_id, $now)) {
            return $refuse('qr', $location_id);
        }
        if (!empty($body['mock'])) {
            return $refuse('mock', $location_id);
        }
        $lat = is_numeric($body['lat'] ?? null) ? (float) $body['lat'] : null;
        $lng = is_numeric($body['lng'] ?? null) ? (float) $body['lng'] : null;
        $accuracy = is_numeric($body['accuracy'] ?? null) ? (float) $body['accuracy'] : null;
        $age = is_numeric($body['age'] ?? null) ? (float) $body['age'] : null;
        // the phone's location, when it has a usable one; else why not (the Wi-Fi proof may still prove it, #203)
        $unusable = null;
        if ($lat === null || $lng === null || $accuracy === null || $age === null || abs($lat) > 90 || abs($lng) > 180) {
            $unusable = 'no_location';
        } elseif ($age > self::MAX_FIX_AGE || $age < -5) {
            $unusable = 'stale_location';
        } elseif ($accuracy > self::MAX_ACCURACY) {
            $unusable = 'weak_location';
        }
        $spot = self::spot($db, $location_id);
        $proof = 'location';
        $distance = -1;
        if ($unusable === null && $spot !== null) {
            // a usable location decides, whatever the network: far is refused
            $distance = (int) round(self::distance($lat, $lng, $spot['lat'], $spot['lng']));
            if ($distance > $spot['radius'] + $accuracy) {
                return $refuse('far', $location_id, $distance, $accuracy);
            }
        } elseif (self::on_pc_network($db, $location_id, $address, $now)) {
            // no usable location (or no spot set yet), but the phone is on the branch PC's network
            $proof = 'wifi';
        } else {
            return $refuse($unusable ?? 'no_spot', $location_id, null, $accuracy);
        }
        if ($proof === 'wifi') {
            [$lat, $lng, $accuracy] = [0.0, 0.0, 0.0];
        }
        $kind = in_array($body['kind'] ?? null, ['in', 'out'], true) ? (string) $body['kind'] : self::next_kind($db, $person_id, $now);
        $at = date('Y-m-d H:i:s', $now);
        $punch_id = 0;
        $db->transaction(static function (object $db) use ($person_id, $location_id, $kind, $at, $phone, $lat, $lng, $accuracy, $distance, $qr, $proof, &$punch_id): void {
            $prev = (string) ($db->value('SELECT hash FROM {rpos_punches} ORDER BY punch_id DESC LIMIT 1') ?? self::GENESIS);
            $fields = self::punch_fields($person_id, $location_id, $kind, $at, (int) $phone['phone_id'], $lat, $lng, $accuracy, $distance, $qr['window'], $proof);
            $db->exec('INSERT INTO {rpos_punches} (person_id, location_id, kind, at, phone_id, lat, lng, accuracy, distance, "window", prev_hash, hash, proof)'
                . ' VALUES (:p, :l, :k, :at, :ph, :lat, :lng, :acc, :d, :w, :prev, :hash, :proof)', [
                    'p' => $person_id, 'l' => $location_id, 'k' => $kind, 'at' => $at, 'ph' => (int) $phone['phone_id'], 'lat' => (float) self::coord($lat), 'lng' => (float) self::coord($lng),
                    'acc' => round($accuracy, 1), 'd' => $distance, 'w' => $qr['window'], 'prev' => $prev, 'hash' => self::hash($prev, $fields), 'proof' => $proof,
                ]);
            $punch_id = (int) $db->value('SELECT MAX(punch_id) FROM {rpos_punches}');
        });

        return ['ok' => true, 'punch_id' => $punch_id, 'kind' => $kind, 'at' => $at, 'location_id' => $location_id, 'distance' => $distance, 'proof' => $proof];
    }

    /**
     * What a punch's hash covers: its fields as before #203, and its proof only when it isn't the location (so every
     * punch made before stays as it was, and a proof changed afterwards shows)
     * @return list<int|string>
     */
    private static function punch_fields(int $person_id, int $location_id, string $kind, string $at, int $phone_id, float $lat, float $lng, float $accuracy, int $distance, int $window, string $proof): array
    {
        $fields = [$person_id, $location_id, $kind, $at, $phone_id, self::coord($lat), self::coord($lng), (string) round($accuracy, 1), $distance, $window];
        if ($proof !== 'location') {
            $fields[] = $proof;
        }

        return $fields;
    }

    /** The punch the person makes next: out after an in today, else in */
    public static function next_kind(object $db, int $person_id, int $now): string
    {
        $last = $db->value('SELECT kind FROM {rpos_punches} WHERE person_id = :p AND at >= :day ORDER BY punch_id DESC LIMIT 1', ['p' => $person_id, 'day' => date('Y-m-d 00:00:00', $now)]);

        return $last === 'in' ? 'out' : 'in';
    }

    /** A fix by the owner or an admin: a punch that doesn't count (void), or a missed one (in/out at a time) */
    public static function fix(object $db, ?int $punch_id, int $person_id, int $location_id, string $kind, string $at, string $reason, int $by, string $made_at): ?int
    {
        if (!in_array($kind, ['in', 'out', 'void'], true) || trim($reason) === '' || ($kind === 'void') !== ($punch_id !== null)) {
            return null;
        }
        $id = null;
        $db->transaction(static function (object $db) use ($punch_id, $person_id, $location_id, $kind, $at, $reason, $by, $made_at, &$id): void {
            $prev = (string) ($db->value('SELECT hash FROM {rpos_punch_fixes} ORDER BY fix_id DESC LIMIT 1') ?? self::GENESIS);
            $reason = mb_substr(trim($reason), 0, 300);
            $fields = [$punch_id ?? '', $person_id, $location_id, $kind, $at, $reason, $by, $made_at];
            $db->exec('INSERT INTO {rpos_punch_fixes} (punch_id, person_id, location_id, kind, at, reason, made_by, made_at, prev_hash, hash) VALUES (:pid, :p, :l, :k, :at, :r, :by, :made, :prev, :hash)', [
                'pid' => $punch_id, 'p' => $person_id, 'l' => $location_id, 'k' => $kind, 'at' => $at, 'r' => $reason, 'by' => $by, 'made' => $made_at, 'prev' => $prev, 'hash' => self::hash($prev, $fields),
            ]);
            $id = (int) $db->value('SELECT MAX(fix_id) FROM {rpos_punch_fixes}');
        });

        return $id;
    }

    /**
     * The chains checked from the first row: null when whole, else where it breaks
     * @return array{table: string, id: int}|null
     */
    public static function broken(object $db): ?array
    {
        $prev = self::GENESIS;
        foreach ($db->select('SELECT * FROM {rpos_punches} ORDER BY punch_id') as $r) {
            $fields = self::punch_fields((int) $r['person_id'], (int) $r['location_id'], (string) $r['kind'], (string) $r['at'], (int) $r['phone_id'], (float) $r['lat'], (float) $r['lng'], (float) $r['accuracy'], (int) $r['distance'], (int) $r['window'], (string) ($r['proof'] ?? 'location'));
            if ($r['prev_hash'] !== $prev || $r['hash'] !== self::hash($prev, $fields)) {
                return ['table' => 'punches', 'id' => (int) $r['punch_id']];
            }
            $prev = (string) $r['hash'];
        }
        $prev = self::GENESIS;
        foreach ($db->select('SELECT * FROM {rpos_punch_fixes} ORDER BY fix_id') as $r) {
            $fields = [$r['punch_id'] === null ? '' : (int) $r['punch_id'], (int) $r['person_id'], (int) $r['location_id'], (string) $r['kind'], (string) $r['at'], (string) $r['reason'], (int) $r['made_by'], (string) $r['made_at']];
            if ($r['prev_hash'] !== $prev || $r['hash'] !== self::hash($prev, $fields)) {
                return ['table' => 'fixes', 'id' => (int) $r['fix_id']];
            }
            $prev = (string) $r['hash'];
        }

        return null;
    }

    /**
     * The timesheet: person_id => day (Y-m-d) => [the day's punches as they count (fixes applied, in time order),
     * minutes worked (in → out pairs), whether an in is still open]
     * @return array<int, array<string, array{punches: list<array<string, mixed>>, minutes: int, open: bool}>>
     */
    public static function timesheet(object $db, string $from, string $to, ?int $location_id = null): array
    {
        $where = ' WHERE at >= :from AND at < :to' . ($location_id !== null ? ' AND location_id = :l' : '');
        $args = ['from' => $from . ' 00:00:00', 'to' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'] + ($location_id !== null ? ['l' => $location_id] : []);
        $voided = [];
        $rows = [];
        // a punch that doesn't count, whenever it was fixed; a missed punch added, in the range
        foreach ($db->select("SELECT punch_id, reason FROM {rpos_punch_fixes} WHERE kind = 'void'") as $f) {
            $voided[(int) $f['punch_id']] = (string) $f['reason'];
        }
        foreach ($db->select("SELECT fix_id, person_id, kind, at, reason FROM {rpos_punch_fixes}" . $where . " AND kind <> 'void'", $args) as $f) {
            $rows[] = ['person_id' => (int) $f['person_id'], 'kind' => (string) $f['kind'], 'at' => (string) $f['at'], 'fix' => (string) $f['reason'], 'fix_id' => (int) $f['fix_id']];
        }
        foreach ($db->select('SELECT punch_id, person_id, location_id, kind, at, distance, proof FROM {rpos_punches}' . $where, $args) as $p) {
            $rows[] = ['person_id' => (int) $p['person_id'], 'kind' => (string) $p['kind'], 'at' => (string) $p['at'], 'punch_id' => (int) $p['punch_id'], 'distance' => (int) $p['distance'],
                'proof' => (string) $p['proof'], 'void' => $voided[(int) $p['punch_id']] ?? null];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['person_id'], $a['at']] <=> [$b['person_id'], $b['at']]);
        $out = [];
        foreach ($rows as $r) {
            $out[$r['person_id']][substr($r['at'], 0, 10)]['punches'][] = $r;
        }
        foreach ($out as $person => $days) {
            foreach ($days as $day => $d) {
                $minutes = 0;
                $in = null;
                foreach ($d['punches'] as $r) {
                    if (($r['void'] ?? null) !== null) {
                        continue;
                    }
                    if ($r['kind'] === 'in') {
                        $in ??= strtotime($r['at']);
                    } elseif ($in !== null) {
                        $minutes += intdiv(strtotime($r['at']) - $in, 60);
                        $in = null;
                    }
                }
                $out[$person][$day]['minutes'] = $minutes;
                $out[$person][$day]['open'] = $in !== null;
            }
        }

        return $out;
    }

    private static function coord(float $v): string
    {
        return number_format($v, 6, '.', '');
    }

    /** @param list<int|string> $fields */
    private static function hash(string $prev, array $fields): string
    {
        return hash('sha256', $prev . '|' . implode('|', array_map('strval', $fields)));
    }
}
