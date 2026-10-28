<?php
namespace Radiance;

/**
 * A refusal says who to ask (#157; found by the read-only sweep #151, the owner's dialog 2026-10-28: all four CTA
 * groups): OSPOS's "You do not have permission to access the module named Items", then the way to get it, in plain
 * words: the owner gives it (Office > Employees > the person > Permissions), or, for someone who may open Employees
 * (the owner, an admin), they can give it to themselves there. Plain text: it is a toast or a page's line.
 */
final class Refusal
{
    /** $what: the module's or report's name, as the person reads it; $db and $person_id: who is refused */
    public static function no_permission(string $what, ?object $db = null, int $person_id = 0): string
    {
        Lang::load('error');
        Lang::load('rpos_refusal');

        return rtrim(Lang::line('error_no_permission_module') . ' ' . $what, ' .') . '. ' . self::who($db, $person_id);
    }

    /** Who gives it: themselves when they may open Employees, else the owner */
    public static function who(?object $db = null, int $person_id = 0): string
    {
        Lang::load('rpos_refusal');
        $self = $db !== null && $person_id > 0 && Grants::has_module($db, $person_id, 'employees');

        return Lang::line($self ? 'rpos_refusal_give_yourself' : 'rpos_refusal_ask_owner');
    }
}
