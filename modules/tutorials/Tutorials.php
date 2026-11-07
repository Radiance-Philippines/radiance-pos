<?php
require_once dirname(__DIR__) . '/table/Table_list.php';

use Radiance\Lang;

/**
 * The tutorials (owner, 2026-10-25: "tutorial gifs / vids"; 2026-10-27: Sinag presents them; #103): short videos of the
 * everyday tasks with Sinag saying each step (core/Tutorials: which there are, who sees each, the pages they are about).
 *
 *   GET tutorials             every tutorial of the person's screens, by group (Kahera, stock, the owner, the team)
 *   GET tutorials/show/<id>   one: the video and its steps (the slide-over; a page of its own without HTMX), picked
 *                             up where the person stopped, Next after it (#224)
 *   POST tutorials/progress/<id>  where the person reached in it (#224, per person: a shop's PC is shared)
 * Sinag offers the ones of a page on that page (views/offer.php, through modules/templates); the footer links here.
 * Anyone signed in; a tutorial of a screen the person does not have is not shown, nor served.
 */
class Tutorials extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    public function index(): void
    {
        $this->open();
        $mine = \Radiance\Tutorials::for_person($this->db, $this->person_id);
        $groups = [];
        foreach (\Radiance\Tutorials::GROUPS as $group) {
            $ids = array_values(array_filter($mine, static fn (string $id): bool => \Radiance\Tutorials::ALL[$id][2] === $group));
            if ($ids !== []) {
                $groups[$group] = $ids;
            }
        }
        $this->templates->radiance([
            'title' => Lang::line('rpos_tutorials_title'),
            'view_module' => 'tutorials',
            'view_file' => 'page',
            'groups' => $groups,
            // #224: each card says whether it was watched, or where the person stopped
            'watched' => $this->watched(),
            'progress' => \Radiance\Tutorials::progress($this->db, $this->person_id),
            'cert' => \Radiance\Certification::ready($this->db) && \Radiance\Certification::roles($this->db, $this->person_id) !== [],
        ]);
    }

    public function show(): void
    {
        $this->open();
        $id = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        if (!in_array($id, \Radiance\Tutorials::for_person($this->db, $this->person_id), true)) {
            http_response_code(404);
            exit;
        }
        // #224: picked up where the person stopped, whether it was watched, and the one after it
        $data = ['id' => $id, 'steps' => \Radiance\Tutorials::steps($id),
            'resume' => \Radiance\Tutorials::progress($this->db, $this->person_id)[$id] ?? 0.0,
            'watched' => isset($this->watched()[$id]),
            'next' => \Radiance\Tutorials::next($this->db, $this->person_id, $id)];
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            $this->view('show', $data);

            return;
        }
        $this->templates->radiance(['title' => Lang::line(\Radiance\Tutorials::key($id) . '_title'), 'view_module' => 'tutorials', 'view_file' => 'show', 'page' => true] + $data);
    }

    /**
     * POST tutorials/progress/<id> {seconds}: where the person reached in it (#224), from the player while it plays, on a
     * pause and when it is closed; 0 at its end or on Start over. Not while Radiance support views the shop as someone.
     */
    public function progress(): void
    {
        $this->open();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            exit;
        }
        $id = (string) (SEGMENTS[3] ?? '');
        $seconds = is_numeric($_POST['seconds'] ?? null) ? (float) $_POST['seconds'] : -1.0;
        if ($seconds >= 0 && \Radiance\Support::viewing() === 0 && in_array($id, \Radiance\Tutorials::for_person($this->db, $this->person_id), true)) {
            try {
                \Radiance\Tutorials::save_progress($this->db, $this->person_id, $id, $seconds, date('Y-m-d H:i:s'));
            } catch (\Throwable $e) {
                // a shop file before migration 0040: nothing kept, nothing broken
            }
        }
        http_response_code(204);
    }

    /** A tutorial's link: it opens in the slide-over (its title as the dialog's) */
    public static function link(string $id, string $inner, string $class = 'modal-dlg'): string
    {
        return Table_list::dialog_link(rpos_url('tutorials/show/' . $id), Lang::line(\Radiance\Tutorials::key($id) . '_title'), $inner, [], 'a', $class);
    }

    /** @return array<string, string> the tutorials the person watched to their end (Certified Radiance, #162) */
    private function watched(): array
    {
        return \Radiance\Certification::ready($this->db) ? \Radiance\Certification::watched($this->db, $this->person_id) : [];
    }

    private function open(): void
    {
        $this->db = new Db();
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        Lang::load('rpos_tutorials');
    }
}
