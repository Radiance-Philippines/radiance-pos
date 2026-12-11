<?php
namespace Radiance;

/**
 * A shop's admin still on the password given when the shop was made is asked for a new one after signing in (owner, IAM
 * dialog 2026-11-10: "yung default pass ng admin date sa bawat instance bigyan sila ng force update password";
 * migrations/0049), never held for it (#331; owner, 2026-11-12: "akala ko ba makakalogin paren sila tapos modal lang yung
 * mag palit ng password and remind me later?", his choice "Modal + Remind me later"). rpos_person_auth.new_password_due says since when (UTC; null: nothing asked). Migration 0049 asks it
 * of person 2, the admin tools/new-shop.php makes with the password typed in admin.radianceph.com, where nothing shows a
 * password set since; tools/new-shop.php asks it of every new shop's admin. Never of the demo shop (its shown sign-ins
 * never change, core/Demo), Radiance support (core/Support) or an access key's person (core/AccessKey): none of them
 * has a password of their own to change.
 * - The web: a sign-in of someone due marks the session (modules/login signed_in); every page opens, and every whole page
 *   shows the modal (modules/login/views/new_password_modal.php: the current password, the new one twice, Save and
 *   "Remind me later") while the session is marked. "Remind me later" (login/new_password_later) takes the mark off this
 *   session only: the next sign-in shows it again while new_password_due stays. login/new_password is its plain page.
 * - The apps: sync/signin and sync/passkey/signin of someone due sign them in as anyone (200, the token and all) with
 *   new_password_due true and new_password_message (the shop's words); the app asks, and sync/new_password sets the new
 *   one, then signs them in again (modules/sync). Nothing here ends a token before the new password is saved.
 * - Any password set clears it (Passkeys::password_changed: this step, Profile, Employees, Google's reset), as the
 *   migration reads a password set since as done.
 * - "Don't ask me again" (#358; owner, 2026-11-16): a third button on the modal (login/new_password_decline) and
 *   sync/new_password {action: "decline"} for the apps: new_password_due emptied for good and new_password_declined set
 *   (migration 0058), logged as auth.new_password_declined; Radiance ID's copy carries new_password "declined". An admin
 *   asking again, or any password set, clears it.
 * Never a password or a hash in a log line or an answer. Tests: tests/NewPasswordTest.php, tests/NewPasswordHttpTest.php.
 */
final class NewPassword
{
    /** The session's mark: this sign-in's pages show the new password's modal (modules/templates), until saved or put off */
    public const SESSION = 'rpos_new_password';

    /** What to fix, once, in the modal on the page its Save came back to (modules/login new_password, modules/templates) */
    public const ERROR = 'rpos_new_password_error';

    /** Whether the person must set a new password before going on */
    public static function due(object $db, int $person_id): bool
    {
        if ($person_id <= 0 || Demo::on() || !self::ready($db) || Support::is($db, $person_id) || AccessKey::is($db, $person_id)) {
            return false;
        }

        return $db->value('SELECT a.new_password_due FROM {rpos_person_auth} a JOIN {employees} e ON e.person_id = a.person_id WHERE a.person_id = :p AND e.deleted = 0',
            ['p' => $person_id]) !== null;
    }

    /** A new password asked of the person from $now (a new shop's admin: tools/new-shop.php) */
    public static function set(object $db, int $person_id, int $now): void
    {
        if (!self::ready($db)) {
            return;
        }
        $local = static function (object $db) use ($person_id, $now): void {
            $mirrored = RadianceIdOutbox::snapshot($db, $person_id);
            $db->exec('INSERT INTO {rpos_person_auth} (person_id, new_password_due) VALUES (:p, :at) ON CONFLICT (person_id) DO UPDATE SET new_password_due = excluded.new_password_due',
                ['p' => $person_id, 'at' => gmdate('Y-m-d H:i:s', $now)]);
            // asked again by an admin: an earlier "Don't ask me again" no longer holds (#358)
            if (self::declinable($db)) {
                $db->exec('UPDATE {rpos_person_auth} SET new_password_declined = NULL WHERE person_id = :p', ['p' => $person_id]);
            }
            // Radiance ID's copy follows (#321: updated, new_password_due, while the shop's switch is on)
            RadianceIdOutbox::changed($db, $person_id, $mirrored, $now);
        };
        if (RadianceIdAccount::active($db)) {
            // P3a (#366): at a Retired shop Radiance ID is told first (updated, new_password "due"), then the shop writes
            RadianceIdAccount::change($db, $person_id, ['new_password_due' => gmdate('Y-m-d H:i:s', $now), 'new_password_declined' => null], $now, null, 'tool', $local);

            return;
        }
        $db->transaction($local);
    }

    /** A password set: nothing more is asked of the person (Passkeys::password_changed calls it on every way one is set) */
    public static function done(object $db, int $person_id): void
    {
        if (self::ready($db)) {
            $db->exec('UPDATE {rpos_person_auth} SET new_password_due = NULL WHERE person_id = :p AND new_password_due IS NOT NULL', ['p' => $person_id]);
            if (self::declinable($db)) {
                $db->exec('UPDATE {rpos_person_auth} SET new_password_declined = NULL WHERE person_id = :p AND new_password_declined IS NOT NULL', ['p' => $person_id]);
            }
        }
    }

    /**
     * "Don't ask me again" (#358; owner, 2026-11-16): the person is never asked again, the password unchanged. Sign-in shows
     * no modal and the apps get new_password_due false, until an admin asks again (set) or a password is set (done). One
     * transaction: the column, Radiance ID's copy (updated, new_password "declined") and the activity line
     * auth.new_password_declined. $via: where it was chosen (web, or the device's name). False when nothing was asked of them
     */
    public static function decline(object $db, int $person_id, int $now, string $via, string $platform = 'web'): bool
    {
        if (!self::due($db, $person_id) || !self::declinable($db)) {
            return false;
        }
        $local = static function (object $db) use ($person_id, $now, $via): void {
            $mirrored = RadianceIdOutbox::snapshot($db, $person_id);
            $db->exec('UPDATE {rpos_person_auth} SET new_password_due = NULL, new_password_declined = :at WHERE person_id = :p',
                ['p' => $person_id, 'at' => gmdate('Y-m-d H:i:s', $now)]);
            RadianceIdOutbox::changed($db, $person_id, $mirrored, $now);
            $username = (string) ($db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person_id]) ?? '');
            Activity::log($db, 'auth.new_password_declined', 'employees', (string) $person_id, trim($username . ' · declined the new-password reminder · ' . $via . (RadianceIdAccount::active($db) ? ' · Radiance ID' : ''), ' ·'), null, null, $person_id);
        };
        if (RadianceIdAccount::active($db)) {
            // P3a (#366): Radiance ID first (updated, new_password "declined"), then the shop
            RadianceIdAccount::change($db, $person_id, ['new_password_due' => null, 'new_password_declined' => gmdate('Y-m-d H:i:s', $now)], $now, $person_id, $platform, $local);

            return true;
        }
        $db->transaction($local);

        return true;
    }

    /** Whether the shop file has the declined column (migration 0058) */
    private static function declinable(object $db): bool
    {
        if (!self::ready($db)) {
            return false;
        }
        $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';

        return (int) $db->value("SELECT COUNT(*) FROM pragma_table_info(:t) WHERE name = 'new_password_declined'", ['t' => $prefix . 'rpos_person_auth']) === 1;
    }

    /**
     * The first problem with a new password, under Profile's rules and in its words (Home_profile::password_problem: the
     * current password the person's own, the new one 8 to 72 bytes, the same twice, not the current one): [field,
     * language key, arguments], or null when it may be saved. $repeat null: not asked here (the apps ask it themselves)
     * @return array{0: string, 1: string, 2: list<string>}|null
     */
    public static function problem(object $db, int $person_id, string $current, string $password, ?string $repeat): ?array
    {
        require_once dirname(__DIR__) . '/modules/home/lib/Home_profile.php';
        $post = ['current_password' => $current, 'password' => $password] + ($repeat !== null ? ['repeat_password' => $repeat] : []);

        return \Home_profile::password_problem($post, static fn (string $typed): bool => Passkeys::password_ok($db, $person_id, $typed));
    }

    /**
     * The new password saved, in one transaction: employees (Profile's columns), its date and the end of the person's
     * tokens on every device (Passkeys::password_changed, which also clears what was asked), and the activity line.
     * $via: where it was set (web, or the device's name)
     */
    public static function save(object $db, int $person_id, string $password, int $now, string $via, string $platform = 'web'): void
    {
        require_once dirname(__DIR__) . '/modules/home/lib/Home_profile.php';
        $columns = \Home_profile::password_columns($password);
        $retired = RadianceIdAccount::active($db);
        $local = static function (object $db) use ($person_id, $now, $via, $columns, $retired): void {
            // still asked, inside the write: a password set meanwhile (another request, which clears the ask) is never
            // written over by one that checked the old password (Aikido: Improper Authentication)
            if (!self::due($db, $person_id)) {
                throw new NewPasswordGone();
            }
            $mirrored = RadianceIdOutbox::snapshot($db, $person_id);
            // a retired shop keeps no hash: the marker (core/RadianceIdAccount); the hash is Radiance ID's (and its cache's)
            $db->update('employees', $retired ? RadianceIdAccount::marker() : $columns, 'person_id = :id AND deleted = 0', ['id' => $person_id]);
            Passkeys::password_changed($db, $person_id, $now);
            // Radiance ID's copy follows (#321: a password_set, new_password_due false, while the shop's switch is on)
            RadianceIdOutbox::changed($db, $person_id, $mirrored, $now);
            $username = (string) ($db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person_id]) ?? '');
            Activity::log($db, 'auth.new_password', 'employees', (string) $person_id, trim($username . ' · in place of the password the shop was made with · ' . $via . ($retired ? ' · Radiance ID' : ''), ' ·'), null, null, $person_id);
        };
        if ($retired) {
            if (!self::due($db, $person_id)) {
                throw new NewPasswordGone();
            }
            // P3a (#366): Radiance ID first (password_set, new_password_due false), then the shop writes the marker
            RadianceIdAccount::change($db, $person_id, ['password' => $columns['password'], 'hash_version' => 2], $now, $person_id, $platform, $local);

            return;
        }
        $db->transaction($local);
    }

    /** Whether the shop file has the column (migration 0049); a MySQL shop never asks */
    private static function ready(object $db): bool
    {
        if (!method_exists($db, 'driver') || $db->driver() !== 'sqlite') {
            return false;
        }
        $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';

        return (int) $db->value("SELECT COUNT(*) FROM pragma_table_info(:t) WHERE name = 'new_password_due'", ['t' => $prefix . 'rpos_person_auth']) === 1;
    }
}
