<?php
use Radiance\Lang;
use Radiance\Referrals;

/**
 * Refer & earn (#171; owner, 2026-10-31: "add a referer badge. and a refer to earn 500 each referal."): anyone in the
 * shop shares their own link; a shop that comes through it and pays its first month of Radiance POS V3 earns them
 * ₱500, sent by GCash. The page: the link (Copy, Share, its QR), the Referrer badge and the next level, where the ₱500
 * goes (the GCash name and number), and the person's referrals as Radiance has them (admin.radianceph.com > POS v3 >
 * Referrals). The files: core/Referrals.
 *
 *   GET  refer          the page; the person's link is made the first time they open it
 *   POST refer/gcash    the GCash name and number: kept and the page again (?saved=1), or the page with what to fix (422)
 * For everyone signed in, from the profile, Home's card and Help. Not for Radiance support (no person of the shop's);
 * while support views as someone (#130) the page shows only what is there. The demo shows a sample link and keeps
 * nothing.
 */
class Refer extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    public function index(): void
    {
        $this->open();
        $this->page([], [], isset($_GET['saved']) ? 'saved' : null);
    }

    public function gcash(): void
    {
        $this->open();
        if (\Radiance\Demo::on()) {
            http_response_code(409);
            $this->page($_POST, ['_' => 'rpos_refer_demo_no_save']);

            return;
        }
        [$fields, $errors] = Referrals::check_gcash($_POST);
        if ($fields === null) {
            http_response_code(422);
            $this->page($_POST, $errors);

            return;
        }
        $now = new DateTimeImmutable('now');
        if (Referrals::ensure($this->home(), RPOS_TENANT, $this->person_id, $this->name(), \Radiance\AppConfig::get('company'), $now) === null
            || !Referrals::save_gcash($this->home(), RPOS_TENANT, $this->person_id, $fields, $now)) {
            http_response_code(500);
            $this->page($_POST, ['_' => 'rpos_refer_failed']);

            return;
        }
        // the number is the person's own: the log keeps its last 4 digits only
        \Radiance\Activity::log($this->db, 'person.referral_gcash', 'employees', (string) $this->person_id, $fields['gcash_name'] . ' · …' . substr($fields['gcash_number'], -4));
        redirect(BASE_URL . 'refer?saved=1');
    }

    /**
     * Home's card (modules/home): for a person who may refer and has not opened the page yet (no link of theirs),
     * else false
     */
    public static function offer(object $db, int $person_id): bool
    {
        if (!self::may($db, $person_id) || \Radiance\Support::viewing() > 0) {
            return false;
        }

        return \Radiance\Demo::on() || Referrals::person(\Radiance\ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT, $person_id) === null;
    }

    /**
     * A person of the shop's (signed in, in a shop); never Radiance support itself, nor an access key's sign-in (#213);
     * never while the admin has Refer & earn off for the shop (#326, core/Features: Home's card, the profile's link)
     */
    public static function may(object $db, int $person_id): bool
    {
        return $person_id > 0 && defined('RPOS_TENANT') && defined('RPOS_TENANT_DIR') && \Radiance\Features::on('refer') && !\Radiance\Support::is($db, $person_id) && !\Radiance\AccessKey::is($db, $person_id);
    }

    private function page(array $post, array $errors, ?string $done = null): void
    {
        $demo = \Radiance\Demo::on();
        $viewing = \Radiance\Support::viewing() > 0;
        $person = null;
        if ($demo) {
            $person = ['code' => Referrals::DEMO_CODE, 'gcash_name' => '', 'gcash_number' => ''];
        } elseif ($viewing) {
            // see only (#130): what the person has, nothing made for them
            $person = Referrals::person($this->home(), RPOS_TENANT, $this->person_id);
        } else {
            $person = Referrals::ensure($this->home(), RPOS_TENANT, $this->person_id, $this->name(), \Radiance\AppConfig::get('company'), new DateTimeImmutable('now'));
        }
        $referrals = $demo ? [] : Referrals::referrals($this->home(), RPOS_TENANT, $this->person_id);
        $counted = Referrals::counted($referrals);
        $this->templates->radiance([
            'title' => Lang::line('rpos_refer_title'),
            'view_module' => 'refer',
            'view_file' => 'page',
            'person' => $person,
            'link' => $person !== null ? Referrals::link((string) $person['code']) : null,
            'referrals' => $referrals,
            'counted' => $counted,
            'level' => Referrals::level($counted),
            'next' => Referrals::next_level($counted),
            'totals' => Referrals::totals($referrals),
            'demo' => $demo,
            'viewing' => $viewing,
            'post' => $post,
            'errors' => $errors,
            'done' => $done,
        ]);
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

    private function open(): void
    {
        $this->db = new Db();
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        foreach (['rpos_refer', 'common'] as $file) {
            Lang::load($file);
        }
        if (self::may($this->db, $this->person_id)) {
            return;
        }
        http_response_code(403);
        $this->templates->radiance(['title' => Lang::line('rpos_refer_title'), 'view_module' => 'refer', 'view_file' => 'refused']);
        exit;
    }
}
