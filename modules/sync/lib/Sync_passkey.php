<?php
use Radiance\Auth;
use Radiance\Lang;
use Radiance\Passkey;
use Radiance\Passkeys;
use Radiance\Sync\Devices;

/**
 * A paired device signs a person in online with a passkey instead of the password (owner, 2026-11-09: "Passkey sign-in";
 * the web's own rules, core/Passkeys): Android's Credential Manager or Windows Hello asks for the person's fingerprint,
 * face or screen lock, bound to the same RP id as the web (posv3.radianceph.com), and the answer is exactly sync/signin's.
 * Signed by the device, as every sync route; 5 refused sign-ins in 10 minutes and the device waits (429 wait), the
 * password's and the passkey's together.
 *
 *   POST sync/passkey/challenge {username}  → {challenge, rp_id, allow_credentials: [base64url], timeout, user_verification,
 *                                             expires_at}: for that person's passkeys in this shop alone (the owner's
 *                                             dialog: "Username, then fingerprint"); a username the shop doesn't have,
 *                                             or someone without a passkey, gets the same shape (a decoy id)
 *   POST sync/passkey/signin {challenge, credential: {id, clientDataJSON, authenticatorData, signature}}
 *                                           → sync/signin's own answer {person_id, name, username, signed_in_at, unlock_key,
 *                                             person_token, token_expires_at}; 401 login when it isn't one of that
 *                                             person's passkeys, the challenge isn't this device's, is used or older than
 *                                             5 minutes; 402 unpaid, 503 stopped as sync/signin
 * The client data's origin: the web's (https://posv3.radianceph.com), or an app's (Passkey::APP_ORIGINS).
 */
trait Sync_passkey
{
    public function passkey(): void
    {
        $this->verified('POST');
        $now = time();
        if (!Devices::signin_allowed($this->device, $now)) {
            $this->refuse(429, 'wait');
        }
        Lang::load('rpos_passkey');
        $closed = Auth::gate();
        if ($closed !== null) {
            $this->refuse($closed === Auth::UNPAID ? 402 : 503, $closed === Auth::UNPAID ? 'unpaid' : 'stopped');
        }
        match (explode('?', (string) (SEGMENTS[3] ?? ''))[0]) {
            'challenge' => $this->passkey_challenge($now),
            'signin' => $this->passkey_signin($now),
            default => $this->refuse(404, 'unknown'),
        };
    }

    private function passkey_challenge(int $now): void
    {
        $body = $this->json();
        $username = is_string($body['username'] ?? null) ? trim($body['username']) : '';
        if ($username === '') {
            $this->refuse(400, 'body');
        }
        $person_id = Auth::person($this->db, $username);
        $ids = $person_id > 0 ? Passkeys::ids($this->db, $person_id) : [];
        $challenge = Passkey::challenge();
        $this->db->transaction(function (object $db) use ($challenge, $person_id, $now): void {
            $db->exec('DELETE FROM {rpos_passkey_challenges} WHERE expires_at < :now', ['now' => $now]);
            $db->insert('rpos_passkey_challenges', ['challenge' => $challenge, 'device_id' => (int) $this->device['device_id'], 'person_id' => $person_id, 'expires_at' => $now + Passkey::CHALLENGE_SECONDS]);
        });
        $rp = Passkey::rp(BASE_URL);
        $this->answer([
            'challenge' => $challenge,
            'rp_id' => $rp['id'],
            'allow_credentials' => $ids !== [] ? $ids : Passkeys::decoys(defined('RPOS_TENANT') ? RPOS_TENANT : '', $username),
            'timeout' => Passkey::TIMEOUT_MS,
            'user_verification' => 'required',
            'expires_at' => $now + Passkey::CHALLENGE_SECONDS,
        ]);
    }

    private function passkey_signin(int $now): void
    {
        $body = $this->json();
        $challenge = is_string($body['challenge'] ?? null) ? $body['challenge'] : '';
        $credential = is_array($body['credential'] ?? null) ? $body['credential'] : null;
        // the challenge this device asked for, once
        $asked = $challenge !== '' ? $this->db->row('SELECT person_id, expires_at FROM {rpos_passkey_challenges} WHERE challenge = :c AND device_id = :d', ['c' => $challenge, 'd' => (int) $this->device['device_id']]) : null;
        if ($asked !== null) {
            $this->db->exec('DELETE FROM {rpos_passkey_challenges} WHERE challenge = :c', ['c' => $challenge]);
        }
        $person_id = $asked !== null && (int) $asked['expires_at'] >= $now ? (int) $asked['person_id'] : 0;
        // the person again: deleted, removed or renamed away since the challenge, they no longer sign in
        $username = $person_id > 0 ? (string) $this->db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person_id]) : '';
        if ($person_id > 0 && Auth::person($this->db, $username) !== $person_id) {
            $person_id = 0;
        }
        $rp = Passkey::rp(BASE_URL);
        $check = $person_id > 0 && $credential !== null
            ? Passkeys::sign_in($this->db, $person_id, $credential, $challenge, $rp['id'], array_merge([$rp['origin']], Passkey::APP_ORIGINS), date('Y-m-d H:i:s', $now))
            : ['ok' => false, 'error' => 'challenge'];
        if (!$check['ok']) {
            Devices::signin_failed($this->db, $this->device, $now);
            $this->refuse(401, 'login', [], [], 'rpos_passkey_signin_failed');
        }
        $this->signed_in($person_id, $now, (string) $check['name']);
    }
}
