<?php
use Radiance\Lang;

require_once __DIR__ . '/lib/Device_list.php';

/**
 * Devices (radiance-pos-apps#6, P2.4; docs/SYNC.md sections 3 and 8): the PCs (later phones and tablets) that run the
 * Radiance POS app for this shop. An owner or admin pairs each one once with a one-time code made here (12 characters,
 * typed on the PC: 10 minutes, once; core/Sync/Devices), sees where each device says its key is (its TPM, or a software
 * key: what the device declares, not proven), when it
 * was paired and by whom, its last sync ("not synced since …" in red after 3 days: DESIGN §7), its last problem (a
 * refused change, a broken chain) and the sales POS v3's own engine worked out differently (core/Sync/Recheck), and
 * unpairs one (a question first): it is refused from its next request, its sales already sent stay. When the PCs'
 * copies of the shop reached the cap on the shop's disk (core/Sync/Copy::CAP_BYTES), a warning says so above the list:
 * no PC can download the shop until there is room, and nothing is ever deleted to make it.
 *
 *   GET  devices                     the page
 *   POST devices/pair                a new code, shown once, and the list
 *   POST devices/revoke/<device_id>  the device unpaired; the list
 * For whoever has the Employees grant (the shop's owner or admin), as Office > Phones; never Radiance support's own
 * person. Pairing (in core/Sync/Devices, when the PC sends the code) and unpairing are in the activity log.
 */
class Devices extends Trongate
{
    /** Days without a sync after which the page says so in red (Device_list, #273) */
    public const STALE_DAYS = Device_list::STALE_DAYS;

    private ?Db $db = null;
    private int $me = 0;

    public function index(): void
    {
        $this->open();
        $this->templates->radiance([
            'title' => Lang::line('rpos_devices_title'),
            'view_module' => 'devices',
            'view_file' => 'page',
            'menu_module' => 'office',
            'devices' => Device_list::rows($this->db, time()),
            'code' => null,
            'copies_full' => Device_list::copies_full(),
        ]);
    }

    /** A new pairing code, shown once, above the list */
    public function pair(): void
    {
        $this->open(true);
        try {
            $code = \Radiance\Sync\Devices::make_code($this->db, $this->me, new DateTimeImmutable('now'));
        } catch (\Throwable $e) {
            error_log('radiance-pos: a pairing code could not be made: ' . $e->getMessage());
            echo $this->render('list', ['devices' => Device_list::rows($this->db, time()), 'code' => null, 'failed' => true, 'copies_full' => Device_list::copies_full()]);

            return;
        }
        \Radiance\Activity::log($this->db, 'device.code_made', 'rpos_device_links', '', Lang::line('rpos_devices_code_log', \Radiance\Sync\Devices::LINK_MINUTES));
        echo $this->render('list', ['devices' => Device_list::rows($this->db, time()), 'code' => \Radiance\Sync\Devices::grouped($code), 'copies_full' => Device_list::copies_full()]);
    }

    public function revoke(): void
    {
        $this->open(true);
        $device_id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $device = $this->db->row('SELECT device_id, name FROM {rpos_devices} WHERE device_id = :id', ['id' => $device_id]);
        if ($device === null || !\Radiance\Sync\Devices::revoke($this->db, $device_id, $this->me, new DateTimeImmutable('now'))) {
            http_response_code(404);
            exit;
        }
        \Radiance\Activity::log($this->db, 'device.revoked', 'rpos_devices', (string) $device_id, (string) $device['name']);
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'success', 'message' => Lang::line('rpos_devices_revoked')]], JSON_HEX_TAG | JSON_HEX_AMP));
        echo $this->render('list', ['devices' => Device_list::rows($this->db, time()), 'code' => null, 'copies_full' => Device_list::copies_full()]);
    }

    /**
     * POST devices/unlock/<id> (on: 1 or 0): the device's fingerprint unlock switch (Device_list::set_unlock; the owner's
     * answer: on for phones and tablets, off for a shared PC)
     */
    public function unlock(): void
    {
        $this->open(true);
        $device_id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $on = ($_POST['on'] ?? '') === '1';
        if (Device_list::set_unlock($this->db, $device_id, $on, $this->me) === null) {
            http_response_code(404);
            exit;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'success', 'message' => Lang::line($on ? 'rpos_devices_unlock_saved_on' : 'rpos_devices_unlock_saved_off')]], JSON_HEX_TAG | JSON_HEX_AMP));
        echo $this->render('list', ['devices' => Device_list::rows($this->db, time()), 'code' => null, 'copies_full' => Device_list::copies_full()]);
    }

    /** Whoever may pair and unpair the shop's devices: the Employees grant (core/Sync/Devices::may) */
    public static function may(object $db, int $person_id): bool
    {
        return \Radiance\Sync\Devices::may($db, $person_id);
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
        foreach (['rpos_devices', 'common'] as $file) {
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
        $this->templates->radiance(['title' => Lang::line('rpos_devices_title'), 'view_module' => 'devices', 'view_file' => 'refused']);
        exit;
    }
}
