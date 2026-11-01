<?php
use Radiance\Lang;

/**
 * Phones (#172, #194; the owner's "Phone locked to one person"; 2026-11-01: "dapat sa sarili nilang account sila mag
 * lilink phone", "tas yung owner / admin mag aapprove"): the shop's people and the phone each has, how well it proved
 * itself (a phone the time clock trusts, or one that may only scan), and the phones waiting for approval, on top. Each
 * person links their own phone in their Profile (modules/home, core/Phones); nobody links one for someone else. An
 * owner or admin approves or rejects a waiting phone here (never their own: another owner or admin does), and unlinks
 * anyone's. Unlinking ends it at once.
 *
 *   GET  phones                    the list; ?focus=<phone_id> (a notice's button, #207): that phone's person ringed
 *   POST phones/approve/<phone_id> a waiting phone works from now on (the person's earlier phone is unlinked); the list
 *   POST phones/reject/<phone_id>  a waiting phone is turned down; the list
 *   POST phones/unlink/<phone_id>  the phone is unlinked; the list again
 *   POST phones/test/<phone_id>    a test alert to that phone (#175, core/Push), when its app takes alerts
 * For whoever has the Employees grant (the shop's owner or admin), as people are made there. Not Radiance support's
 * own person. Approving, rejecting and unlinking are in the activity log.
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
            'me' => $this->me,
            'focus' => $this->focus(),
        ]);
    }

    /**
     * ?focus=<phone_id> (#207: "Phone waiting for approval" on the Notice Board opens it): the person whose phone it is,
     * their card ringed and brought into view, whether the phone still waits, was approved or turned down; 0 for none
     */
    private function focus(): int
    {
        $id = $_GET['focus'] ?? null;
        if (!is_string($id) || !ctype_digit($id)) {
            return 0;
        }

        return (int) ($this->db->value('SELECT person_id FROM {rpos_phones} WHERE phone_id = :id', ['id' => (int) $id]) ?? 0);
    }

    /** A waiting phone approved (#194): by an owner or admin, never for their own phone */
    public function approve(): void
    {
        $this->open(true);
        $phone = $this->waiting_phone();
        if ($phone === null || (int) $phone['person_id'] === $this->me || !\Radiance\Phones::approve($this->db, (int) $phone['phone_id'], $this->me, new DateTimeImmutable('now'))) {
            http_response_code(404);
            exit;
        }
        $name = $this->person((int) $phone['person_id'])['name'];
        \Radiance\Activity::log($this->db, 'phone.approved', 'rpos_phones', (string) $phone['phone_id'], $name . ' · ' . (string) $phone['model']);
        \Radiance\Push::soon($this->db);
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'success', 'message' => Lang::line('rpos_phones_approved', $name)]], JSON_HEX_TAG | JSON_HEX_AMP));
        echo $this->render('list', ['people' => $this->people(), 'me' => $this->me]);
    }

    /** A waiting phone turned down (#194): it is revoked; the person's approved phone stays */
    public function reject(): void
    {
        $this->open(true);
        $phone = $this->waiting_phone();
        if ($phone === null || !\Radiance\Phones::reject($this->db, (int) $phone['phone_id'], $this->me, new DateTimeImmutable('now'))) {
            http_response_code(404);
            exit;
        }
        \Radiance\Activity::log($this->db, 'phone.rejected', 'rpos_phones', (string) $phone['phone_id'], $this->person((int) $phone['person_id'])['name'] . ' · ' . (string) $phone['model']);
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'success', 'message' => Lang::line('rpos_phones_rejected')]], JSON_HEX_TAG | JSON_HEX_AMP));
        echo $this->render('list', ['people' => $this->people(), 'me' => $this->me]);
    }

    /** @return array<string, mixed>|null the waiting phone the address names, of one of the shop's people */
    private function waiting_phone(): ?array
    {
        $phone_id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $phone = $this->db->row('SELECT phone_id, person_id, model FROM {rpos_phones} WHERE phone_id = :id AND waiting = 1 AND revoked_at IS NULL', ['id' => $phone_id]);

        return $phone !== null && $this->person((int) $phone['person_id']) !== null ? $phone : null;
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
        echo $this->render('list', ['people' => $this->people(), 'me' => $this->me]);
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

    /** Whoever may approve and unlink the shop's phones: the Employees grant (core/Phones::may_approve) */
    public static function may(object $db, int $person_id): bool
    {
        return \Radiance\Phones::may_approve($db, $person_id);
    }

    /**
     * The shop's people (not deleted, not Radiance support) with their phone now and their phone waiting for approval;
     * whoever has one waiting first
     * @return list<array{person_id: int, name: string, username: string, phone: ?array<string, mixed>, waiting: ?array<string, mixed>}>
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
                'waiting' => \Radiance\Phones::waiting_of($this->db, (int) $r['person_id']),
            ];
        }
        // stable: the alphabetical order inside each group
        usort($out, static fn (array $a, array $b): int => ($b['waiting'] !== null) <=> ($a['waiting'] !== null));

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
