<?php
/**
 * Radiance support's sign-in (#124; owner, 2026-10-26: "switch to sso. i don't know how but allow me only me as the
 * system user / super seperate account from their db").
 *
 *   GET sso/support#pass=<pass>   admin.radianceph.com > POS v3 > a shop's tile > "Sign in as Radiance support" sends
 *                                 the owner here with a pass it signed for this shop (core/SupportPass), after "#": a
 *                                 fragment never reaches the server, its logs or a proxy. The page (views/bridge.php)
 *                                 takes it out of the address and posts it, with the session's form token, to
 *   POST sso/support (pass)       which checks it (the server never reads a pass from an address). Accepted: a new
 *                                 session (a new id) as the shop's "super" person (core/Support::start), so its grants
 *                                 and history are its own, with the admin's email as the session's flag; logged as
 *                                 support.signed_in; then Home. The pass works once (its nonce is kept).
 *                                 Refused, whatever the reason: 403 and a plain page that says only that the link did not
 *                                 work; the reason goes to the activity log (support.refused) and the error log.
 * Open without signing in (modules/guard OPEN) and in every shop mode; never cached; the pass is not sent on as a
 * referrer.
 *
 * Radiance support's session only (#130; owner, 2026-10-27: "mag add ng impersonate button. or bumalik sa
 * admin.radianceph.com"; dialog: "See only, no changes", "Sign out, then the admin"); anyone else gets 404:
 *   GET  sso/view_as              the shop's employees (not super) to view the shop as, in the slide-over
 *   POST sso/view_as/<person>     view the shop as that employee (core/Support::view_start; support.viewed_as), Home;
 *                                 modules/guard keeps it see-only
 *   POST sso/stop_view            back to Radiance support (support.view_ended), Home
 *   POST sso/leave                end the session (support.left), then admin.radianceph.com > POS v3
 */
class Sso extends Trongate
{
    public function support(): void
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->bridge();
        }
        $db = new Db();
        $now = time();
        if (!defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR')) {
            $this->refuse($db, 'no_shop');
        }
        $checked = \Radiance\SupportPass::verify($_POST['pass'] ?? null, \Radiance\SupportPass::public_key(), RPOS_TENANT, $now);
        if (!$checked['ok']) {
            $this->refuse($db, $checked['reason']);
        }
        $claims = $checked['claims'];
        $person_id = \Radiance\Support::person_id($db);
        if ($person_id <= 0) {
            $this->refuse($db, 'no_super', $claims['email']);
        }
        if (!\Radiance\SupportPass::remember_nonce(\Radiance\SupportPass::nonce_dir(RPOS_TENANT_DIR), $claims['nonce'], $now)) {
            $this->refuse($db, 'reused', $claims['email']);
        }
        \Radiance\Support::start($person_id, $claims, $now);
        // the summary gets "Radiance support (<email>)" from the session (core/Activity)
        \Radiance\Activity::log($db, 'support.signed_in', 'employees', (string) $person_id, '', null,
            ['email' => $claims['email'], 'name' => $claims['name'], 'pass_issued_at' => gmdate('Y-m-d H:i:s', $claims['iat'])], $person_id);
        redirect(BASE_URL);
    }

    public function view_as(): void
    {
        $db = new Db();
        if (!\Radiance\Support::signed_in($db) || \Radiance\Support::viewing() > 0) {
            http_response_code(404);
            exit;
        }
        $people = self::people($db);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $data = ['people' => $people];
            if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
                $this->view('view_as', $data);

                return;
            }
            $this->templates->radiance(['title' => \Radiance\Lang::line('rpos_support_view_as'), 'view_module' => 'sso', 'view_file' => 'view_as', 'page' => true] + $data);

            return;
        }
        $id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        if (!isset($people[$id])) {
            http_response_code(404);
            exit;
        }
        $self = (int) $_SESSION['rpos_person_id'];
        \Radiance\Activity::log($db, 'support.viewed_as', 'employees', (string) $id, $people[$id]['name'], null, ['email' => \Radiance\Support::email(), 'viewed' => $people[$id]['name']], $self);
        \Radiance\Support::view_start($_SESSION, $id);
        $this->go(BASE_URL);
    }

    public function stop_view(): void
    {
        $db = new Db();
        $as = \Radiance\Support::viewing();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || $as === 0) {
            http_response_code(404);
            exit;
        }
        \Radiance\Support::view_end($_SESSION);
        $name = (string) ($db->value("SELECT TRIM(first_name || ' ' || last_name) FROM {people} WHERE person_id = :id", ['id' => $as]) ?? '');
        \Radiance\Activity::log($db, 'support.view_ended', 'employees', (string) $as, $name, null, ['email' => \Radiance\Support::email()], (int) $_SESSION['rpos_person_id']);
        $this->go(BASE_URL);
    }

    public function leave(): void
    {
        $db = new Db();
        // modules/guard has ended a viewing already: this is Radiance support's own person
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !\Radiance\Support::signed_in($db)) {
            http_response_code(404);
            exit;
        }
        $self = (int) $_SESSION['rpos_person_id'];
        \Radiance\Activity::log($db, 'support.left', 'employees', (string) $self, '', null, ['email' => \Radiance\Support::email()], $self);
        $_SESSION = ['rpos_csrf' => bin2hex(random_bytes(32))];
        session_regenerate_id(true);
        $this->go(\Radiance\Support::ADMIN_URL);
    }

    /**
     * The shop's employees Radiance support may view the shop as: not deleted, not super, by name
     * @return array<int, array{name: string, username: string}>
     */
    private static function people(Db $db): array
    {
        $out = [];
        foreach ($db->select("SELECT e.person_id, p.first_name, p.last_name, e.username FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.deleted = 0"
            . \Radiance\Support::not_sql($db, 'e.person_id') . ' ORDER BY p.first_name COLLATE NOCASE, p.last_name COLLATE NOCASE, e.person_id') as $row) {
            $out[(int) $row['person_id']] = ['name' => trim($row['first_name'] . ' ' . $row['last_name']), 'username' => (string) $row['username']];
        }

        return $out;
    }

    /**
     * GET sso/support: the page that posts the pass from the address's fragment (an older link's "?pass=" too, read
     * in the browser) with the session's form token, the address cleared first; its one script has this response's nonce
     */
    private function bridge(): never
    {
        $nonce = base64_encode(random_bytes(16));
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        $token = (string) ($_SESSION['rpos_csrf'] ?? '');
        require __DIR__ . '/views/bridge.php';
        exit;
    }

    /** Where to next: an HTMX request is sent there whole (HX-Redirect), a form's is redirected */
    private function go(string $url): never
    {
        header('Cache-Control: no-store');
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            header('HX-Redirect: ' . $url);
            exit;
        }
        redirect($url);
        exit;
    }

    /** 403 and the plain page; the reason (and the email of a pass whose signature was good) only in the logs */
    private function refuse(Db $db, string $reason, string $email = ''): never
    {
        error_log('radiance-pos: Radiance support pass refused (' . $reason . ')' . ($email !== '' ? ' for ' . $email : ''));
        try {
            \Radiance\Activity::log($db, 'support.refused', 'employees', '', $reason . ($email !== '' ? ' · ' . $email : ''), null, null, 0);
        } catch (\Throwable $e) {
            error_log('radiance-pos: the refused pass could not be logged: ' . $e->getMessage());
        }
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        require __DIR__ . '/views/refused.php';
        exit;
    }
}
