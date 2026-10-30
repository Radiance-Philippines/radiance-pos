<?php
require_once dirname(__DIR__) . '/tutorials/Tutorials.php';
require_once dirname(__DIR__) . '/training/Training.php';

use Radiance\Lang;

/**
 * Help / FAQ (owner, 2026-10-30: "add help / faq"; #170): the questions of the person's screens by group, each opening
 * its answer and the tutorials it points to; a search box over them (public/js/rpos-help.js); and how to reach
 * Radiance. The questions: core/Help.
 *
 *   GET help    the page (the top bar's Help button and the footer link here); help#q-<id> opens one question
 * Anyone signed in; a question about a screen the person does not have is not shown.
 */
class Help extends Trongate
{
    public function index(): void
    {
        $db = new Db();
        $person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        Lang::load('rpos_help');
        Lang::load('rpos_tutorials');
        $this->templates->radiance([
            'title' => Lang::line('rpos_help_title'),
            'view_module' => 'help',
            'view_file' => 'page',
            'groups' => \Radiance\Help::groups(\Radiance\Help::for_person($db, $person_id)),
            'tutorials' => \Radiance\Tutorials::for_person($db, $person_id),
            'training' => Training::may($db, $person_id),
        ]);
    }
}
