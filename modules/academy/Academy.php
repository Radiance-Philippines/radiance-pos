<?php
use Radiance\AcademyPass;
use Radiance\Lang;

/**
 * Radiance Academy, Phase 1 (radianceph docs/ACADEMY.md, "API: what POS v3 web builds"):
 *   GET academy/go?to=<place>  a person signed in here goes to the Academy as themselves: a one-use pass good for 60
 *                              seconds (core/AcademyPass), answered 302 to academy.radianceph.com/pass?p=<pass>, never
 *                              cached, with no referrer.
 * - the demo shop: 404, and no Academy link anywhere (the owner's ruling 6);
 * - Radiance support viewing as someone: no pass, "Sign in as yourself to open the Academy";
 * - until the key is on this host (run/keys/academy-pass): this site's own page for the place (Help, Tutorials,
 *   Certified Radiance), so a link that already says academy/go still works.
 * Anyone signed in (modules/guard); the Academy shows them only what their grants open.
 */
class Academy extends Trongate
{
    public function go(): void
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        if (\Radiance\Demo::on()) {
            $this->templates->error_404();

            return;
        }
        $to = AcademyPass::place(is_string($_GET['to'] ?? null) ? $_GET['to'] : 'home');
        if (\Radiance\Support::viewing($_SESSION) > 0) {
            Lang::load('rpos_academy');
            http_response_code(403);
            $this->templates->radiance(['title' => Lang::line('rpos_academy_title'), 'view_module' => 'academy', 'view_file' => 'viewing_as']);

            return;
        }
        $secret = AcademyPass::secret();
        if ($secret === null) {
            redirect(BASE_URL . AcademyPass::local($to));

            return;
        }
        $db = new Db();
        $person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $support = \Radiance\Support::signed_in($db) ? 'self' : null;
        $slug = defined('RPOS_TENANT') ? (string) RPOS_TENANT : '';
        $pass = AcademyPass::sign(AcademyPass::payload($db, $slug, $person_id, $to, time(), $support), $secret);
        header('Location: ' . AcademyPass::URL . $pass, true, 302);
        exit;
    }
}
