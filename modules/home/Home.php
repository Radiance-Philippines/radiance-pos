<?php
/**
 * The home page: a tile for every module the employee may open (their grants on the home menu), as on OSPOS
 * (RadOSPOS views/home/home.php).
 */
class Home extends Trongate
{
    public function index(): void
    {
        $_SESSION['rpos_menu_group'] = 'home';
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_home'),
            'view_module' => 'home',
            'view_file' => 'home',
            'modules' => \Radiance\Grants::menu(new Db(), (int) $_SESSION['rpos_person_id'], 'home'),
        ]);
    }
}
