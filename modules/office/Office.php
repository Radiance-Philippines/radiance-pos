<?php
/**
 * The office menu (RadOSPOS controllers/Office.php + views/home/office.php): a tile for every module the employee may
 * open on the office menu (grants with menu_group office or both). Opening it switches the top menu to the office
 * modules, as OSPOS's Secure_Controller does with menu_group 'office'; Home switches it back.
 */
class Office extends Trongate
{
    public function index(): void
    {
        $db = new Db();
        $person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if (!\Radiance\Grants::has_module($db, $person_id, 'office')) {
            http_response_code(403);
            $this->templates->radiance([
                'title' => \Radiance\Lang::line('module_office'),
                'view_module' => 'office',
                'view_file' => 'no_access',
            ]);

            return;
        }
        $_SESSION['rpos_menu_group'] = 'office';
        \Radiance\Lang::load('rpos_activity');
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_office'),
            'view_module' => 'office',
            'view_file' => 'office',
            'modules' => \Radiance\Grants::menu($db, $person_id, 'office'),
            // the activity log (#97): radiance-pos's own page, no OSPOS module row; the Settings grant or "super"
            'activity_log' => \Radiance\Grants::has_module($db, $person_id, 'config')
                || (string) $db->value('SELECT username FROM {employees} WHERE person_id = :id', ['id' => $person_id]) === 'super',
        ]);
    }
}
