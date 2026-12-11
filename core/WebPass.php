<?php
namespace Radiance;

/**
 * A one-time pass from a paired device to the web (migrations/0047; owner, via the Android session, 2026-11-09:
 * "andaming button na nag reredirect sa web … tapos need ko pa mag sign in"): a page the apps don't draw yet opens in
 * the browser already signed in as the person signed in on that device. Made by sync/office/web-pass (signed by the device
 * and that person's token), used by login/pass: once, within SECONDS, for a person who still signs in here (core/Auth),
 * landing on a page of this shop alone (page(): a path in it, never another site). Kept as its SHA-256 only; marked used
 * before anything is read.
 */
final class WebPass
{
    public const SECONDS = 60;

    /** A page of this shop as a path in it ('' for Home), or null: never a scheme, a host, a "..", a "//" or a backslash */
    public static function page(string $page): ?string
    {
        $page = ltrim(trim($page), '/');
        if ($page === '') {
            return '';
        }
        if (strlen($page) > 200 || str_contains($page, '..') || str_contains($page, '//') || str_contains($page, '\\')
            || preg_match('#^[a-z][a-z0-9_]*(/[A-Za-z0-9_.\-]*)*(\?[A-Za-z0-9_.\-=&%]*)?$#D', $page) !== 1) {
            return null;
        }

        return $page;
    }

    /** A pass made: the token (base64url, 32 random bytes) the link carries */
    public static function make(object $db, int $person_id, int $device_id, string $page, int $now): string
    {
        $token = Passkey::b64url(random_bytes(32));
        $db->transaction(static function (object $db) use ($token, $person_id, $device_id, $page, $now): void {
            $db->exec('DELETE FROM {rpos_web_passes} WHERE expires_at < :old', ['old' => $now - 86400]);
            $db->insert('rpos_web_passes', ['token_hash' => hash('sha256', $token), 'person_id' => $person_id, 'device_id' => $device_id, 'page' => $page,
                'created_at' => $now, 'expires_at' => $now + self::SECONDS]);
        });

        return $token;
    }

    /**
     * A pass used, once: marked used FIRST, then read; null when it is unknown, used or too old
     * @return array{person_id: int, device_id: int, page: string}|null
     */
    public static function take(object $db, string $token, int $now): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) {
            return null;
        }
        $hash = hash('sha256', $token);
        // only while its device is still paired and its person still signed in on it (Aikido: a pass outlived the unpairing)
        if ($db->exec('UPDATE {rpos_web_passes} SET used_at = :now WHERE token_hash = :h AND used_at IS NULL AND expires_at >= :now
                AND EXISTS (SELECT 1 FROM {rpos_devices} d WHERE d.device_id = {rpos_web_passes}.device_id AND d.revoked_at IS NULL)
                AND EXISTS (SELECT 1 FROM {rpos_device_people} p WHERE p.device_id = {rpos_web_passes}.device_id
                    AND p.person_id = {rpos_web_passes}.person_id AND p.revoked_at IS NULL)', ['now' => $now, 'h' => $hash]) !== 1) {
            return null;
        }
        $row = $db->row('SELECT person_id, device_id, page FROM {rpos_web_passes} WHERE token_hash = :h', ['h' => $hash]);

        return $row === null ? null : ['person_id' => (int) $row['person_id'], 'device_id' => (int) $row['device_id'], 'page' => (string) $row['page']];
    }
}
