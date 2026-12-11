<?php
namespace Radiance;

/**
 * A shop's Google links (migrations/0048; radiance-pos-apps docs/GOOGLE-SIGNIN.md §1, §7, §8; core/Google checks the
 * tokens): beside core/Passkeys. A person LINKS their Google account in Profile (the password asked again first), never
 * signs up: the key is Google's sub, the email only shows which account it is and never finds anyone. One open link
 * per account and per person in a shop: an account linked to someone else here is refused ("taken"), so the shop's
 * shared Gmail can't become everyone's key. Unlinked by the person (Profile) or by whoever holds Employees (Office >
 * Employees), and when the employee is deleted; never deleted itself (removed_at, by whom, why), its email masked then.
 * Each step in the activity log: google.linked, google.unlinked, google.refused (an unknown account as sub#<hash>,
 * never its email), google.password_reset.
 *
 * Sessions (modules/guard, check_session() on every request): a web session signed in with Google keeps its link
 * (SESSION) and ends when the link is removed or the shop's Google sign-in is off; a password set again through Google
 * (the owner's answer: "a forgotten password can be set after a fresh Google sign-in") ends the person's other web
 * sessions (rpos_person_auth.sessions_after, against the session's SIGNED_IN_AT) and their device tokens
 * (Passkeys::password_changed). Unlinking ends only the device tokens a Google sign-in gave (rpos_device_people.method,
 * W2); the password and passkeys are untouched.
 */
final class GoogleLinks
{
    /** The session's link: a web session signed in with Google */
    public const SESSION = 'rpos_google_link';
    /** When the session was signed in (unix seconds; modules/login) */
    public const SIGNED_IN_AT = 'rpos_signed_in_at';
    /** @var list<string> */
    public const VIAS = ['web', 'android', 'windows'];
    /** @var list<string> */
    public const WHYS = ['self', 'owner', 'person_removed'];

    /** Whether the shop file keeps Google links (SQLite, 0048) */
    public static function ready(object $db): bool
    {
        if (!method_exists($db, 'driver') || $db->driver() !== 'sqlite') {
            return false;
        }
        $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';

        return (int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => $prefix . 'rpos_person_google']) === 1;
    }

    /**
     * The person's open link, or null
     * @return array{link_id: int, person_id: int, sub: string, email: string, via: string, linked_at: string, last_used_at: ?string}|null
     */
    public static function of(object $db, int $person_id): ?array
    {
        return self::row($db->row('SELECT * FROM {rpos_person_google} WHERE person_id = :p AND removed_at IS NULL', ['p' => $person_id]));
    }

    /** The open link of a Google account (its sub), or null */
    public static function by_sub(object $db, string $sub): ?array
    {
        return self::row($db->row('SELECT * FROM {rpos_person_google} WHERE sub = :s AND removed_at IS NULL', ['s' => $sub]));
    }

    /** The open link $link_id, or null */
    public static function by_id(object $db, int $link_id): ?array
    {
        return self::row($db->row('SELECT * FROM {rpos_person_google} WHERE link_id = :l AND removed_at IS NULL', ['l' => $link_id]));
    }

    /**
     * A Google account linked to the person: ['ok' => true, 'link_id'] (their own already: the same link), or why not:
     * taken (someone else here has it), has (they have another one: unlink it first)
     * @return array{ok: bool, error?: string, link_id?: int}
     */
    public static function link(object $db, int $person_id, string $sub, string $email, string $via, string $now): array
    {
        if (!in_array($via, self::VIAS, true)) {
            throw new \InvalidArgumentException('not a way to link: ' . $via);
        }

        $email = mb_strtolower($email);

        return $db->transaction(static function (object $db) use ($person_id, $sub, $email, $via, $now): array {
            $taken = self::by_sub($db, $sub);
            if ($taken !== null) {
                return $taken['person_id'] === $person_id ? ['ok' => true, 'link_id' => $taken['link_id']] : ['ok' => false, 'error' => 'taken'];
            }
            if (self::of($db, $person_id) !== null) {
                return ['ok' => false, 'error' => 'has'];
            }
            $id = (int) $db->insert('rpos_person_google', ['person_id' => $person_id, 'sub' => $sub, 'email' => mb_strtolower($email), 'via' => $via, 'linked_at' => $now]);
            Activity::log($db, 'google.linked', 'rpos_person_google', (string) $id, self::username($db, $person_id) . ' · ' . Google::mask($email) . ' · ' . $via, null, null, $person_id);

            return ['ok' => true, 'link_id' => $id];
        });
    }

    /**
     * The person's link removed (never deleted; its email masked): by themselves (self), by whoever holds Employees
     * (owner), or the employee deleted (person_removed). The device tokens a Google sign-in gave end too. False: no link
     */
    public static function unlink(object $db, int $person_id, int $by, string $why, string $now): bool
    {
        if (!in_array($why, self::WHYS, true)) {
            throw new \InvalidArgumentException('not a reason to unlink: ' . $why);
        }
        $link = self::of($db, $person_id);
        if ($link === null) {
            return false;
        }
        $db->transaction(static function (object $db) use ($link, $person_id, $by, $why, $now): void {
            $db->update('rpos_person_google', ['removed_at' => $now, 'removed_by' => $by, 'removed_why' => $why, 'email' => Google::mask($link['email'])],
                'link_id = :id', ['id' => $link['link_id']]);
            self::end_google_tokens($db, $person_id, (int) strtotime($now));
            $who = match ($why) {
                'self' => 'by themselves',
                'owner' => 'by ' . self::username($db, $by),
                default => 'person removed',
            };
            Activity::log($db, 'google.unlinked', 'rpos_person_google', (string) $link['link_id'], self::username($db, $person_id) . ' · ' . $who, null, null, $by > 0 ? $by : null);
        });

        return true;
    }

    /** A sign-in with the link: its last use, and its email when Google says it changed */
    public static function used(object $db, int $link_id, string $email, string $now): void
    {
        $db->update('rpos_person_google', ['last_used_at' => $now, 'email' => mb_strtolower($email)], 'link_id = :id AND removed_at IS NULL', ['id' => $link_id]);
    }

    /**
     * A session checked (modules/guard, every request): none (no one signed in), ok, or why it ends: reset (the
     * person's password was set again through Google after this session began), unlinked (its Google link is gone),
     * off (the shop's Google sign-in is off). A shop file before 0048 is ok
     */
    public static function check_session(object $db, array $session): string
    {
        $person = (int) ($session['rpos_person_id'] ?? 0);
        if ($person <= 0) {
            return 'none';
        }
        // Radiance support's own sessions, its viewing as someone (#130), and an access key's (#213) are never these
        if (isset($session[Support::VIEW_SELF]) || isset($session[AccessKey::SESSION])) {
            return 'ok';
        }
        try {
            // a session from that second or before ends; the one the new password signs in is marked after it (+1)
            $after = self::sessions_after($db, $person);
            if ($after !== null && (int) ($session[self::SIGNED_IN_AT] ?? 0) <= $after) {
                return 'reset';
            }
            if (!isset($session[self::SESSION])) {
                return 'ok';
            }
            if (!Google::on($db)) {
                return 'off';
            }
            $link = self::by_id($db, (int) $session[self::SESSION]);

            return $link !== null && $link['person_id'] === $person ? 'ok' : 'unlinked';
        } catch (\Throwable) {
            // the link can't be read: a Google session ends (never kept on faith); a password session goes on, as before
            // the shop's file had these tables
            return isset($session[self::SESSION]) ? 'off' : 'ok';
        }
    }

    /** When the person's web sessions from before end (unix seconds), or null */
    public static function sessions_after(object $db, int $person_id): ?int
    {
        $at = $db->value('SELECT sessions_after FROM {rpos_person_auth} WHERE person_id = :p', ['p' => $person_id]);

        return is_string($at) && $at !== '' ? (int) strtotime($at) : null;
    }

    /**
     * A password set again through Google (the owner's answer, his 4th): the password (8 to 72 bytes, the caller
     * checks), its date, the person's device tokens ended (Passkeys::password_changed), their other web sessions ended
     * (sessions_after = $now: every session marked $now or before ends; the caller marks the one it signs in $now + 1),
     * in the activity log. Only while the link is still the person's open one, read again inside the write (Aikido: a
     * reset racing the link's removal); else GoogleLinkGone and nothing written.
     * @throws GoogleLinkGone
     */
    public static function reset_password(object $db, int $person_id, int $link_id, string $password, int $now): void
    {
        $still_linked = static function (object $db) use ($person_id, $link_id): void {
            $link = self::by_id($db, $link_id);
            if ($link === null || $link['person_id'] !== $person_id) {
                throw new GoogleLinkGone();
            }
        };
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $retired = RadianceIdAccount::active($db);
        $local = static function (object $db) use ($person_id, $link_id, $now, $hash, $retired, $still_linked): void {
            $still_linked($db);
            $mirrored = RadianceIdOutbox::snapshot($db, $person_id);
            // P3a (#366): a retired shop keeps no hash, the marker stands for it (Radiance ID has the password, written first)
            $db->update('employees', $retired ? RadianceIdAccount::marker() : ['password' => $hash, 'hash_version' => 2], 'person_id = :id AND deleted = 0', ['id' => $person_id]);
            Passkeys::password_changed($db, $person_id, $now);
            // Radiance ID's copy follows (#321, core/RadianceIdOutbox: a password_set, while the shop's switch is on)
            RadianceIdOutbox::changed($db, $person_id, $mirrored, $now);
            $db->exec('INSERT INTO {rpos_person_auth} (person_id, sessions_after) VALUES (:p, :at) ON CONFLICT (person_id) DO UPDATE SET sessions_after = excluded.sessions_after',
                ['p' => $person_id, 'at' => date('Y-m-d H:i:s', $now)]);
            Activity::log($db, 'google.password_reset', 'employees', (string) $person_id, self::username($db, $person_id) . ' · after a Google sign-in (link ' . $link_id . ')' . ($retired ? ' · Radiance ID' : ''), null, null, $person_id);
        };
        if ($retired) {
            // Radiance ID is told first (password_set), then the shop writes (core/RadianceIdAccount); RadianceIdAccountRefused: nothing changed
            $still_linked($db);
            RadianceIdAccount::change($db, $person_id, ['password' => $hash, 'hash_version' => 2], $now, $person_id, 'web', $local);

            return;
        }
        $db->transaction($local);
    }

    /**
     * The people told when someone's password is set again through Google: that person, and whoever may manage the
     * shop's employees (the Employees grant: the owner and admins), never Radiance support
     * @return list<int>
     */
    public static function told_of_reset(object $db, int $person_id): array
    {
        $owners = array_map('intval', array_column($db->select(
            "SELECT DISTINCT e.person_id FROM {employees} e JOIN {grants} g ON g.person_id = e.person_id WHERE e.deleted = 0 AND g.permission_id = 'employees'"
            . Support::not_sql($db, 'e.person_id') . ' ORDER BY e.person_id'
        ), 'person_id'));

        return array_values(array_unique(array_merge([$person_id], $owners)));
    }

    /** The person's username (the activity lines' name) */
    public static function username(object $db, int $person_id): string
    {
        return (string) ($db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person_id]) ?? ('#' . $person_id));
    }

    /** The device tokens a Google sign-in gave the person, ended (W2; a shop file before it has none) */
    private static function end_google_tokens(object $db, int $person_id, int $now): void
    {
        try {
            $db->exec("UPDATE {rpos_device_people} SET revoked_at = :now WHERE person_id = :p AND method = 'google' AND revoked_at IS NULL", ['now' => $now, 'p' => $person_id]);
        } catch (\Throwable) {
            // no devices on this shop file
        }
    }

    /** @return array{link_id: int, person_id: int, sub: string, email: string, via: string, linked_at: string, last_used_at: ?string}|null */
    private static function row(?array $r): ?array
    {
        return $r === null ? null : [
            'link_id' => (int) $r['link_id'], 'person_id' => (int) $r['person_id'], 'sub' => (string) $r['sub'], 'email' => (string) $r['email'], 'via' => (string) $r['via'],
            'linked_at' => (string) $r['linked_at'], 'last_used_at' => $r['last_used_at'] !== null ? (string) $r['last_used_at'] : null,
        ];
    }
}
