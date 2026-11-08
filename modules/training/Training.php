<?php
use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;

/**
 * The free training for Radiance POS V3 (owner, 2026-10-25: "Offer free training session for Radiance POS V3 add a form
 * schedule site visit. number of particifants. if cashier / if inventory / or if owner tutorial."; #104). The shop's
 * admin asks Radiance to come and teach the team; Radiance answers in its admin (admin.radianceph.com > POS v3 >
 * Training: scheduled with the date, done), and this page shows where the request is. The files: core/Training.
 *
 *   GET  training               the open request and where it is, or the form; the earlier requests under it
 *   POST training/request       the form: kept (core/Training::check, save) and the page again (?sent=1), or the form
 *                               with what to fix (422)
 *   POST training/cancel/<id>   take back a request Radiance has not answered yet
 * Reached from Home's card, the Office tile and the setup check. Only for the shop's admin (the Settings grant,
 * "config") and Radiance support. Asking and taking back are in the activity log.
 */
class Training extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    public function index(): void
    {
        $this->open();
        $this->page([], [], isset($_GET['sent']) ? 'sent' : (isset($_GET['cancelled']) ? 'cancelled' : null));
    }

    public function request(): void
    {
        $this->open(true);
        [$fields, $errors] = \Radiance\Training::check($_POST, $this->branches(), date('Y-m-d'));
        if ($fields === null) {
            http_response_code(422);
            $this->page($_POST, $errors);

            return;
        }
        if (\Radiance\Training::open($this->home(), $this->slug()) !== null) {
            http_response_code(409);
            $this->page($_POST, ['_' => 'rpos_training_open_already']);

            return;
        }
        $saved = \Radiance\Training::save($this->home(), $this->slug(), AppConfig::get('company'), $fields, ['person_id' => $this->person_id, 'name' => $this->name()], new DateTimeImmutable('now'));
        if ($saved === null) {
            http_response_code(500);
            $this->page($_POST, ['_' => 'rpos_training_failed']);

            return;
        }
        \Radiance\Activity::log($this->db, 'shop.training_requested', 'rpos_training', $saved['id'],
            $saved['branch'] . ' · ' . $saved['participants'] . ' · ' . implode(', ', $saved['tracks']) . ' · ' . implode(', ', array_map(static fn (array $d): string => $d['date'] . ' ' . $d['time'], $saved['dates'])));
        redirect(BASE_URL . 'training?sent=1');
    }

    public function cancel(): void
    {
        // a POST, so the Guard's CSRF check runs (#273: a plain GET used to cancel a request)
        $this->open(true);
        $id = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        if (!\Radiance\Training::cancel($this->home(), $this->slug(), $id, $this->person_id, new DateTimeImmutable('now'))) {
            http_response_code(409);
            $this->page([], ['_' => 'rpos_training_cannot_cancel']);

            return;
        }
        \Radiance\Activity::log($this->db, 'shop.training_cancelled', 'rpos_training', $id);
        redirect(BASE_URL . 'training?cancelled=1');
    }

    /**
     * Home's card and the setup check's (modules/home, modules/setup): null for a person who does not ask for it, else
     * the open request (or null) and whether one was ever held
     * @return array{open: ?array<string, mixed>, done: bool}|null
     */
    public static function offer(object $db, int $person_id): ?array
    {
        if (!defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR') || !self::may($db, $person_id)) {
            return null;
        }
        $all = \Radiance\Training::all(\Radiance\ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT);
        $open = null;
        foreach ($all as $request) {
            if ($open === null && in_array($request['status'], ['new', 'scheduled'], true)) {
                $open = $request;
            }
        }

        return ['open' => $open, 'done' => in_array('done', array_column($all, 'status'), true)];
    }

    /** The shop's admin (the Settings grant) or Radiance support */
    public static function may(object $db, int $person_id): bool
    {
        return Grants::has_module($db, $person_id, 'config') || \Radiance\Support::is($db, $person_id);
    }

    /** A request's visit or preferred date in the shop's way of writing dates: "Thu 10/30/2026", "Thu 10/30/2026 02:00 PM" */
    public static function when(string $date, ?string $time = null): string
    {
        $at = DateTimeImmutable::createFromFormat('!Y-m-d' . ($time !== null ? ' H:i' : ''), $date . ($time !== null ? ' ' . $time : ''));
        if ($at === false) {
            return $date;
        }
        $format = AppConfig::get('dateformat', 'm/d/Y') . ($time !== null ? ' ' . AppConfig::get('timeformat', 'h:i A') : '');
        $format = str_replace(':s', '', $format);

        $days = explode(',', Lang::line('rpos_home_weekdays'));

        return ($days[(int) $at->format('w')] ?? $at->format('D')) . ' ' . $at->format($format);
    }

    private function page(array $post, array $errors, ?string $done = null): void
    {
        $all = \Radiance\Training::all($this->home(), $this->slug());
        $open = null;
        foreach ($all as $request) {
            if ($open === null && in_array($request['status'], ['new', 'scheduled'], true)) {
                $open = $request;
            }
        }
        $today = new DateTimeImmutable('today');
        $this->templates->radiance([
            'title' => Lang::line('rpos_training_title'),
            'view_module' => 'training',
            'view_file' => 'page',
            'menu_module' => 'office',
            'open' => $open,
            'earlier' => array_values(array_filter($all, static fn (array $r): bool => $r !== $open)),
            'branches' => $this->branches(),
            'post' => $post,
            'errors' => $errors,
            'done' => $done,
            'defaults' => [
                'address' => AppConfig::get('address'),
                'contact_name' => $this->name(),
                'contact_phone' => AppConfig::get('phone'),
            ],
            'min' => $today->modify('+1 day')->format('Y-m-d'),
            'max' => $today->modify('+' . \Radiance\Training::AHEAD_DAYS . ' days')->format('Y-m-d'),
        ]);
    }

    /** The shop's branches that are not archived: location_id => name */
    private function branches(): array
    {
        $branches = [];
        foreach ($this->db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0 ORDER BY location_id') as $row) {
            $branches[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $branches;
    }

    private function name(): string
    {
        $row = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $this->person_id]);

        return trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
    }

    private function home(): string
    {
        return \Radiance\ShopMode::home(RPOS_TENANT_DIR);
    }

    private function slug(): string
    {
        return RPOS_TENANT;
    }

    private function open(bool $write = false): void
    {
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        $this->db = new Db();
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        foreach (['rpos_training', 'rpos_home', 'common'] as $file) {
            Lang::load($file);
        }
        if (defined('RPOS_TENANT') && defined('RPOS_TENANT_DIR') && self::may($this->db, $this->person_id)) {
            return;
        }
        http_response_code(403);
        $this->templates->radiance(['title' => Lang::line('rpos_training_title'), 'view_module' => 'training', 'view_file' => 'refused']);
        exit;
    }
}
