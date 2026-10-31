<?php
use Radiance\Grants;
use Radiance\Lang;

/**
 * Phones (#172; the owner's "Phone locked to one person": each person's phone is linked once by the owner): the shop's
 * people and the phone each has, how well it proved itself (a phone the time clock trusts, or one that may only scan),
 * and the way to link one: a QR for 10 minutes, scanned by the Radiance POS app on that person's phone
 * (core/Phones; docs/android/DESIGN.md section 2). Unlinking ends it at once.
 *
 *   GET  phones                   the list
 *   POST phones/link/<person_id>  a new one-time QR for that person (an HTMX panel under them)
 *   POST phones/unlink/<phone_id> the phone is unlinked; the list again
 *   POST phones/test/<phone_id>   a test alert to that phone (#175, core/Push), when its app takes alerts
 * For whoever has the Employees grant (the shop's owner or admin), as people are made there. Not Radiance support's
 * own person. Linking and unlinking are in the activity log.
 */
class Phones extends Trongate
{
    private ?Db $db = null;
    private int $me = 0;

    public function index(): void
    {
        $this->open();
        $this->templates->radiance([
            'title' => Lang::line('rpos_phones_title'),
            'view_module' => 'phones',
            'view_file' => 'page',
            'menu_module' => 'office',
            'people' => $this->people(),
        ]);
    }

    public function link(): void
    {
        $this->open(true);
        $person_id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $person = $this->person($person_id);
        if ($person === null) {
            http_response_code(404);
            exit;
        }
        $code = \Radiance\Phones::make_link($this->db, $person_id, $this->me, new DateTimeImmutable('now'));
        \Radiance\Activity::log($this->db, 'phone.link_shown', 'employees', (string) $person_id, $person['name']);
        echo $this->render('link', [
            'person' => $person,
            'url' => \Radiance\Phones::link_url(BASE_URL, $code),
            'minutes' => \Radiance\Phones::LINK_MINUTES,
        ]);
    }

    public function unlink(): void
    {
        $this->open(true);
        $phone_id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $phone = $this->db->row('SELECT phone_id, person_id, model FROM {rpos_phones} WHERE phone_id = :id', ['id' => $phone_id]);
        if ($phone === null || $this->person((int) $phone['person_id']) === null || !\Radiance\Phones::revoke($this->db, $phone_id, $this->me, new DateTimeImmutable('now'))) {
            http_response_code(404);
            exit;
        }
        \Radiance\Activity::log($this->db, 'phone.unlinked', 'rpos_phones', (string) $phone_id, $this->person((int) $phone['person_id'])['name'] . ' · ' . (string) $phone['model']);
        \Radiance\Push::soon($this->db);
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'success', 'message' => Lang::line('rpos_phones_unlinked')]], JSON_HEX_TAG | JSON_HEX_AMP));
        echo $this->render('list', ['people' => $this->people()]);
    }

    public function test(): void
    {
        $this->open(true);
        $phone_id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $phone = $this->db->row("SELECT phone_id, person_id FROM {rpos_phones} WHERE phone_id = :id AND revoked_at IS NULL AND push_token <> ''", ['id' => $phone_id]);
        if ($phone === null || $this->person((int) $phone['person_id']) === null) {
            http_response_code(404);
            exit;
        }
        $sent = \Radiance\Push::add($this->db, [(int) $phone['person_id']], 'test', static fn (string $l): array => [Lang::in($l, 'rpos_push', 'rpos_push_test_title'), Lang::in($l, 'rpos_push', 'rpos_push_test_body')], '', 'test', date('Y-m-d H:i:s'));
        echo '<p class="rpos-phones-note">' . rpos_t($sent > 0 ? 'rpos_phones_test_sent' : 'rpos_phones_test_failed') . '</p>';
    }

    /** Whoever may link the shop's phones: the Employees grant */
    public static function may(object $db, int $person_id): bool
    {
        return Grants::has_module($db, $person_id, 'employees') && !\Radiance\Support::is($db, $person_id);
    }

    /**
     * The shop's people (not deleted, not Radiance support) with their phone now
     * @return list<array{person_id: int, name: string, username: string, phone: ?array<string, mixed>}>
     */
    private function people(): array
    {
        $rows = $this->db->select('SELECT e.person_id, e.username, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id'
            . ' WHERE e.deleted = 0' . \Radiance\Support::not_sql($this->db, 'e.person_id') . ' ORDER BY p.first_name, p.last_name');
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'person_id' => (int) $r['person_id'],
                'name' => trim((string) $r['first_name'] . ' ' . (string) $r['last_name']),
                'username' => (string) $r['username'],
                'phone' => \Radiance\Phones::of($this->db, (int) $r['person_id']),
            ];
        }

        return $out;
    }

    /** @return array{person_id: int, name: string}|null one of the shop's people (not Radiance support) */
    private function person(int $id): ?array
    {
        foreach ($this->people() as $p) {
            if ($p['person_id'] === $id) {
                return $p;
            }
        }

        return null;
    }

    private function render(string $view, array $data): string
    {
        extract($data);
        ob_start();
        require __DIR__ . '/views/' . $view . '.php';

        return (string) ob_get_clean();
    }

    private function open(bool $write = false): void
    {
        $this->db = new Db();
        $this->me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        foreach (['rpos_phones', 'common'] as $file) {
            Lang::load($file);
        }
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (self::may($this->db, $this->me)) {
            return;
        }
        http_response_code(403);
        $this->templates->radiance(['title' => Lang::line('rpos_phones_title'), 'view_module' => 'phones', 'view_file' => 'refused']);
        exit;
    }
}
