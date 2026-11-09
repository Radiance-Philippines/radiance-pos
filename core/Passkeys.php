<?php
namespace Radiance;

/**
 * A shop's passkeys (rpos_passkeys, migrations/0046; core/Passkey checks them): a person's list (Profile > Passkeys),
 * one added or removed (each in the activity log: passkey.added, passkey.removed), and a sign-in with one, the web's
 * (modules/login) and a paired device's (sync/passkey) alike, under the password's own rules (core/Auth: the shop open,
 * the person not deleted, not Radiance support, not an access key). The person is named by their username first (the
 * owner's dialog: "Username, then fingerprint"), so only their passkeys in this shop are offered; a username the shop
 * doesn't have, or someone without a passkey, gets the same shape of answer (decoys()), so a passkey request never
 * tells whether a username is here.
 */
final class Passkeys
{
    public const NAME_MAX = 60;

    /** @return list<array{passkey_id: int, name: string, alg: int, created_at: string, last_used_at: ?string}> the person's passkeys */
    public static function of(object $db, int $person_id): array
    {
        return array_map(static fn (array $r): array => ['passkey_id' => (int) $r['passkey_id'], 'name' => (string) $r['name'], 'alg' => (int) $r['alg'],
            'created_at' => (string) $r['created_at'], 'last_used_at' => $r['last_used_at'] !== null ? (string) $r['last_used_at'] : null],
            $db->select('SELECT passkey_id, name, alg, created_at, last_used_at FROM {rpos_passkeys} WHERE person_id = :p AND removed_at IS NULL ORDER BY passkey_id', ['p' => $person_id]));
    }

    /** @return list<string> the person's credential ids (base64url) */
    public static function ids(object $db, int $person_id): array
    {
        return array_map('strval', array_column($db->select('SELECT credential_id FROM {rpos_passkeys} WHERE person_id = :p AND removed_at IS NULL ORDER BY passkey_id', ['p' => $person_id]), 'credential_id'));
    }

    /** One credential id that looks like a real one, the same each time for a shop and a username: for no passkey */
    public static function decoys(string $shop, string $username): array
    {
        return [Passkey::b64url(hash_hmac('sha256', 'rpos-passkey-decoy|' . mb_strtolower(trim($username)), 'rpos|' . $shop . '|' . __DIR__, true))];
    }

    /**
     * A passkey kept (Passkey::register's answer): its name trimmed (or "Passkey n"), the activity line
     * @param array{credential_id: string, public_key: string, alg: int, sign_count: int, aaguid: string} $made
     * @return int|null its id; null when the credential is already here
     */
    public static function add(object $db, int $person_id, array $made, string $name, string $now): ?int
    {
        if ($db->value('SELECT passkey_id FROM {rpos_passkeys} WHERE credential_id = :c', ['c' => $made['credential_id']]) !== null) {
            return null;
        }
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, self::NAME_MAX);
        if ($name === '') {
            $name = Lang::line('rpos_passkey_name_default', (string) (count(self::of($db, $person_id)) + 1));
        }

        return $db->transaction(static function (object $db) use ($person_id, $made, $name, $now): int {
            $id = (int) $db->insert('rpos_passkeys', ['person_id' => $person_id, 'credential_id' => $made['credential_id'], 'public_key' => $made['public_key'], 'alg' => $made['alg'],
                'sign_count' => $made['sign_count'], 'aaguid' => $made['aaguid'], 'name' => $name, 'created_at' => $now]);
            Activity::log($db, 'passkey.added', 'rpos_passkeys', (string) $id, $name, null, null, $person_id);

            return $id;
        });
    }

    /** One of the person's passkeys removed (never deleted): false when it isn't theirs or is gone already */
    public static function remove(object $db, int $person_id, int $passkey_id, string $now): bool
    {
        $name = $db->value('SELECT name FROM {rpos_passkeys} WHERE passkey_id = :id AND person_id = :p AND removed_at IS NULL', ['id' => $passkey_id, 'p' => $person_id]);
        if ($name === null) {
            return false;
        }
        $db->transaction(static function (object $db) use ($person_id, $passkey_id, $name, $now): void {
            $db->update('rpos_passkeys', ['removed_at' => $now, 'removed_by' => $person_id], 'passkey_id = :id', ['id' => $passkey_id]);
            Activity::log($db, 'passkey.removed', 'rpos_passkeys', (string) $passkey_id, (string) $name, null, null, $person_id);
        });

        return true;
    }

    /**
     * A sign-in with one of the person's passkeys: the assertion checked (Passkey::verify) against theirs alone, the
     * counter and the last use kept
     * @return array{ok: bool, error: ?string, name?: string}
     */
    public static function sign_in(object $db, int $person_id, array $assertion, string $challenge, string $rp_id, array $origins, string $now): array
    {
        $id = is_string($assertion['id'] ?? null) ? $assertion['id'] : '';
        $row = $person_id > 0 && $id !== ''
            ? $db->row('SELECT passkey_id, public_key, alg, sign_count, name FROM {rpos_passkeys} WHERE credential_id = :c AND person_id = :p AND removed_at IS NULL', ['c' => $id, 'p' => $person_id])
            : null;
        if ($row === null) {
            return ['ok' => false, 'error' => 'unknown'];
        }
        $check = Passkey::verify($assertion, $challenge, $rp_id, $origins, (string) $row['public_key'], (int) $row['alg'], (int) $row['sign_count']);
        if (!$check['ok']) {
            return ['ok' => false, 'error' => $check['error']];
        }
        $db->update('rpos_passkeys', ['sign_count' => $check['sign_count'], 'last_used_at' => $now], 'passkey_id = :id', ['id' => (int) $row['passkey_id']]);

        return ['ok' => true, 'error' => null, 'name' => (string) $row['name']];
    }
}
