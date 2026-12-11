<?php
namespace Radiance;

/**
 * Free training for Radiance POS V3 (owner, 2026-10-25: "Offer free training session for Radiance POS V3 add a form
 * schedule site visit. number of particifants. if cashier / if inventory / or if owner tutorial."; #104). The shop's
 * admin asks for it in the POS (modules/training: when, where, how many, which lessons, who to call); Radiance
 * schedules it in the admin (admin.radianceph.com > POS v3 > Training), and the shop sees where it is.
 *
 * The files, in the radiance-pos home on this host, as the shop modes are (core/ShopMode); each side writes only its own:
 *   run/training/<slug>/<id>.json         the request, the POS's: written once, then only its cancel (cancelled_at) while
 *                                         it is still new
 *   run/training/<slug>/<id>.status.json  Radiance's answer, the admin's: {"status": "scheduled|done|cancelled",
 *                                         "at": "Y-m-d H:i" (the visit, Manila time), "note": text, "set_at", "set_by"}
 * A request with neither a cancel nor an answer is new. One open request (new or scheduled) at a time.
 */
final class Training
{
    public const TRACKS = ['cashier', 'inventory', 'owner'];
    public const TIMES = ['morning', 'afternoon', 'any'];
    public const STATUSES = ['new', 'scheduled', 'done', 'cancelled'];
    /** preferred dates a request may give */
    public const MAX_DATES = 3;
    public const MAX_PARTICIPANTS = 50;
    /** the latest preferred date, days from today */
    public const AHEAD_DAYS = 90;
    public const ID = '/^\d{8}T\d{6}-[0-9a-f]{6}$/D';
    public const SLUG = '/^[a-z0-9_-]+$/D';
    private const LIMITS = ['address' => 300, 'contact_name' => 80, 'contact_phone' => 60, 'notes' => 1000];

    /** The shop's folder of requests, or null for an address that is not a shop's */
    public static function dir(string $home, string $slug): ?string
    {
        return preg_match(self::SLUG, $slug) === 1 ? rtrim($home, '/') . '/run/training/' . $slug : null;
    }

    /**
     * The shop's requests, newest first, each with its answer: status, at, note
     * @return list<array<string, mixed>>
     */
    public static function all(string $home, string $slug): array
    {
        $dir = self::dir($home, $slug);
        if ($dir === null || !is_dir($dir)) {
            return [];
        }
        $requests = [];
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            if (preg_match(self::ID, $id) !== 1) {
                continue;
            }
            $request = self::read($file);
            if ($request !== null) {
                $requests[] = self::with_answer($request, self::read($dir . '/' . $id . '.status.json'));
            }
        }
        usort($requests, static fn (array $a, array $b): int => strcmp((string) $b['id'], (string) $a['id']));

        return $requests;
    }

    /** The shop's open request (new or scheduled), or null */
    public static function open(string $home, string $slug): ?array
    {
        foreach (self::all($home, $slug) as $request) {
            if (in_array($request['status'], ['new', 'scheduled'], true)) {
                return $request;
            }
        }

        return null;
    }

    /**
     * A request and Radiance's answer as one: status (new without an answer; cancelled by the shop wins), at, note
     * @param array<string, mixed> $request
     * @param array<string, mixed>|null $answer
     */
    public static function with_answer(array $request, ?array $answer): array
    {
        $status = 'new';
        $at = null;
        $note = '';
        if ($answer !== null && in_array($answer['status'] ?? null, ['scheduled', 'done', 'cancelled'], true)) {
            $status = (string) $answer['status'];
            $at = is_string($answer['at'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $answer['at']) === 1 ? $answer['at'] : null;
            $note = is_string($answer['note'] ?? null) ? mb_substr($answer['note'], 0, 1000) : '';
            if ($status === 'scheduled' && $at === null) {
                $status = 'new';
            }
        }
        if (!empty($request['cancelled_at']) && $status !== 'done') {
            $status = 'cancelled';
        }

        return ['status' => $status, 'at' => $at, 'note' => $note] + $request;
    }

    /**
     * The form checked: [the request's fields, or null; the errors, field => language key]. $branches: location_id =>
     * name (the shop's branches that are not archived); $today: the shop's date (Y-m-d).
     * @param array<string, mixed> $post
     * @param array<int, string> $branches
     * @return array{0: ?array<string, mixed>, 1: array<string, string>}
     */
    public static function check(array $post, array $branches, string $today): array
    {
        $errors = [];
        $text = static fn (string $k): string => trim(preg_replace('/\s+/u', ' ', is_string($post[$k] ?? null) ? $post[$k] : '') ?? '');
        $first = new \DateTimeImmutable($today . ' 00:00:00');
        $dates = [];
        $given = is_array($post['dates'] ?? null) ? array_slice(array_values($post['dates']), 0, self::MAX_DATES) : [];
        foreach ($given as $i => $slot) {
            $date = is_array($slot) && is_string($slot['date'] ?? null) ? trim($slot['date']) : '';
            $time = is_array($slot) && is_string($slot['time'] ?? null) ? $slot['time'] : 'any';
            if ($date === '') {
                continue;
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($d === false || $d->format('Y-m-d') !== $date) {
                $errors['dates_' . $i] = 'rpos_training_date_invalid';
                continue;
            }
            if ($d <= $first || $d > $first->modify('+' . self::AHEAD_DAYS . ' days')) {
                $errors['dates_' . $i] = 'rpos_training_date_range';
                continue;
            }
            $time = in_array($time, self::TIMES, true) ? $time : 'any';
            $key = $date . ' ' . $time;
            if (!isset($dates[$key])) {
                $dates[$key] = ['date' => $date, 'time' => $time];
            }
        }
        if ($dates === [] && !isset($errors['dates_0']) && !isset($errors['dates_1']) && !isset($errors['dates_2'])) {
            $errors['dates_0'] = 'rpos_training_date_required';
        }
        $location = (int) ($post['location_id'] ?? 0);
        if (!isset($branches[$location])) {
            $errors['location_id'] = 'rpos_training_branch_required';
        }
        $address = $text('address');
        if ($address === '') {
            $errors['address'] = 'rpos_training_address_required';
        }
        $participants = is_string($post['participants'] ?? null) && ctype_digit(trim($post['participants'])) ? (int) trim($post['participants']) : 0;
        if ($participants < 1 || $participants > self::MAX_PARTICIPANTS) {
            $errors['participants'] = 'rpos_training_participants_range';
        }
        $tracks = array_values(array_intersect(self::TRACKS, is_array($post['tracks'] ?? null) ? $post['tracks'] : []));
        if ($tracks === []) {
            $errors['tracks'] = 'rpos_training_tracks_required';
        }
        $name = $text('contact_name');
        if ($name === '') {
            $errors['contact_name'] = 'rpos_training_contact_required';
        }
        $phone = $text('contact_phone');
        if ($phone === '') {
            $errors['contact_phone'] = 'rpos_training_phone_required';
        } elseif (!PhPhone::valid($phone)) {
            $errors['contact_phone'] = 'rpos_training_phone_invalid';
        }
        $notes = trim(is_string($post['notes'] ?? null) ? str_replace("\r\n", "\n", $post['notes']) : '');
        $fields = ['address' => $address, 'contact_name' => $name, 'contact_phone' => $phone, 'notes' => $notes];
        foreach (self::LIMITS as $k => $max) {
            if (mb_strlen($fields[$k]) > $max && !isset($errors[$k])) {
                $errors[$k] = 'rpos_training_too_long';
            }
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        return [[
            'dates' => array_values($dates),
            'location_id' => $location,
            'branch' => $branches[$location],
            'participants' => $participants,
            'tracks' => $tracks,
        ] + $fields, []];
    }

    /**
     * A new request kept (one folder per shop, 0700; the file written whole, then moved into place), or null when the
     * shop already has an open one
     * @param array<string, mixed> $fields Training::check's
     * @param array{person_id: int, name: string} $by
     */
    public static function save(string $home, string $slug, string $company, array $fields, array $by, \DateTimeImmutable $now): ?array
    {
        $dir = self::dir($home, $slug);
        if ($dir === null) {
            return null;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }

        return self::locked($dir, static fn (): ?array => self::save_now($home, $slug, $dir, $company, $fields, $by, $now));
    }

    /** save() holding the shop's lock: the open request looked for again, so two at once make one (Aikido) */
    private static function save_now(string $home, string $slug, string $dir, string $company, array $fields, array $by, \DateTimeImmutable $now): ?array
    {
        if (self::open($home, $slug) !== null) {
            return null;
        }
        $request = [
            'id' => $now->format('Ymd\THis') . '-' . bin2hex(random_bytes(3)),
            'slug' => $slug,
            'company' => $company,
        ] + $fields + [
            'requested_by' => ['person_id' => $by['person_id'], 'name' => $by['name']],
            'requested_at' => $now->format('c'),
            'cancelled_at' => null,
        ];

        return self::write($dir . '/' . $request['id'] . '.json', $request) ? $request : null;
    }

    /** The shop takes back its request while Radiance has not answered it yet; false when it cannot */
    public static function cancel(string $home, string $slug, string $id, int $person_id, \DateTimeImmutable $now): bool
    {
        $dir = self::dir($home, $slug);
        if ($dir === null || preg_match(self::ID, $id) !== 1) {
            return false;
        }
        if (!is_dir($dir)) {
            return false;
        }

        // the answer read again holding the shop's lock (Aikido: an answer written between the check and the cancel)
        return self::locked($dir, static function () use ($dir, $id, $person_id, $now): bool {
            $request = self::read($dir . '/' . $id . '.json');
            if ($request === null || self::with_answer($request, self::read($dir . '/' . $id . '.status.json'))['status'] !== 'new') {
                return false;
            }
            $request['cancelled_at'] = $now->format('c');
            $request['cancelled_by'] = $person_id;

            return self::write($dir . '/' . $id . '.json', $request);
        });
    }

    /**
     * $work run holding the shop's training lock (run/training/<slug>/.lock, flock exclusive): a request made or taken
     * back here, and Radiance's answer written beside it, each hold it while they look and write
     */
    private static function locked(string $dir, \Closure $work): mixed
    {
        $lock = @fopen($dir . '/.lock', 'c');
        if ($lock === false) {
            return $work();
        }
        flock($lock, LOCK_EX);
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** A JSON object from a file, or null (missing, too big, not one) */
    public static function read(string $file): ?array
    {
        if (!is_file($file) || filesize($file) > 65536) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    private static function write(string $file, array $data): bool
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }
}
