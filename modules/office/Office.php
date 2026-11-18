<?php
/**
 * The office menu: a tile for every module the employee may
 * open on the office menu (grants with menu_group office or both). Opening it switches the top menu to the office
 * modules (menu_group 'office'); Home switches it back.
 */
require_once dirname(__DIR__) . '/training/Training.php';
require_once dirname(__DIR__) . '/phones/Phones.php';
require_once dirname(__DIR__) . '/timesheet/Timesheet.php';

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
        \Radiance\Lang::load('rpos_activity');
        \Radiance\Lang::load('rpos_training');
        \Radiance\Lang::load('rpos_phones');
        \Radiance\Lang::load('rpos_timesheet');
        \Radiance\Lang::load('rpos_devices');
        \Radiance\Lang::load('rpos_hooks');
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_office'),
            'view_module' => 'office',
            'view_file' => 'office',
            'modules' => \Radiance\Grants::menu($db, $person_id, 'office'),
            // the activity log (#97): radiance-pos's own page, no module row; the Settings grant or "super"
            'activity_log' => \Radiance\Grants::has_module($db, $person_id, 'config') || \Radiance\Support::is($db, $person_id),
            // the free training (#104): the same people
            'training' => Training::may($db, $person_id),
            // the shop's phones (#172): who has the Employees grant
            'phones' => Phones::may($db, $person_id),
            // the PCs paired with the shop (radiance-pos-apps#6): the same people
            'devices' => \Radiance\Sync\Devices::may($db, $person_id),
            // the shop's incoming webhooks (#382): the same people, whoever has the Employees permission
            'webhooks' => \Radiance\Hooks\Hooks::may($db, $person_id),
            // the time clock's timesheet (#173): the same people, while the shop's time clock is on (#210)
            'timesheet' => Timesheet::may($db, $person_id) && \Radiance\TimeClock::on($db),
        ]);
    }
}
