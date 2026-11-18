<?php
/**
 * The Kitchen screen (#392, docs/KITCHEN.md section 5.1): its own module and grant, `kitchen`, on Home (core/Grants::MENU_MAP),
 * and the admin's `kitchen` feature (core/Features: while it's off every address here answers "not in this shop" before this
 * runs, modules/guard). T4 of the tables and kitchen design is the doors only: the module row, its grant, its address and its
 * place in the menu. The screen itself (New, Preparing, Ready) is T11; until then the page says so.
 *
 *   GET  kitchen    the screen (for now: a short note)
 */
class Kitchen extends Trongate
{
    public function index(): void
    {
        $db = new Db();
        $person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        \Radiance\Lang::load('rpos_kitchen');
        if (!\Radiance\Grants::has_module($db, $person_id, 'kitchen')) {
            http_response_code(403);
            $this->templates->radiance(['title' => \Radiance\Lang::line('module_kitchen'), 'view_module' => 'kitchen', 'view_file' => 'no_access']);

            return;
        }
        $this->templates->radiance(['title' => \Radiance\Lang::line('module_kitchen'), 'view_module' => 'kitchen', 'view_file' => 'soon']);
    }
}
