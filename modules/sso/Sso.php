<?php
/**
 * Radiance support's sign-in (#124; owner, 2026-10-26: "switch to sso. i don't know how but allow me only me as the
 * system user / super seperate account from their db").
 *
 *   GET sso/support?pass=<pass>   admin.radianceph.com > POS v3 > a shop's tile > "Sign in as Radiance support" sends
 *                                 the owner here with a pass it signed for this shop (core/SupportPass). Accepted: a new
 *                                 session (a new id) as the shop's "super" person (core/Support::start), so its grants
 *                                 and history are its own, with the admin's email as the session's flag; logged as
 *                                 support.signed_in; then Home. The pass works once (its nonce is kept).
 *                                 Refused, whatever the reason: 403 and a plain page that says only that the link did not
 *                                 work; the reason goes to the activity log (support.refused) and the error log.
 * Open without signing in (modules/guard OPEN) and in every shop mode; never cached; the pass is not sent on as a
 * referrer.
 */
class Sso extends Trongate
{
    public function support(): void
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $db = new Db();
        $now = time();
        if (!defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR')) {
            $this->refuse($db, 'no_shop');
        }
        $checked = \Radiance\SupportPass::verify($_GET['pass'] ?? null, \Radiance\SupportPass::public_key(), RPOS_TENANT, $now);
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
