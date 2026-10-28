<?php
require_once dirname(__DIR__) . '/table/Table_list.php';

use Radiance\Lang;

/**
 * The tutorials (owner, 2026-10-25: "tutorial gifs / vids"; 2026-10-27: Sinag presents them; #103): short videos of the
 * everyday tasks with Sinag saying each step (core/Tutorials: which there are, who sees each, the pages they are about).
 *
 *   GET tutorials             every tutorial of the person's screens, by group (Kahera, stock, the owner, the team)
 *   GET tutorials/show/<id>   one: the video and its steps (the slide-over; a page of its own without HTMX)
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
        $data = ['id' => $id, 'steps' => \Radiance\Tutorials::steps($id)];
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            $this->view('show', $data);

            return;
        }
        $this->templates->radiance(['title' => Lang::line(\Radiance\Tutorials::key($id) . '_title'), 'view_module' => 'tutorials', 'view_file' => 'show', 'page' => true] + $data);
    }

    /** A tutorial's link: it opens in the slide-over (its title as the dialog's) */
    public static function link(string $id, string $inner, string $class = 'modal-dlg'): string
    {
        return Table_list::dialog_link(rpos_url('tutorials/show/' . $id), Lang::line(\Radiance\Tutorials::key($id) . '_title'), $inner, [], 'a', $class);
    }

    private function open(): void
    {
        $this->db = new Db();
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        Lang::load('rpos_tutorials');
    }
}
