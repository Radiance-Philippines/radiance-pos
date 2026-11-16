<?php
use Radiance\Auth;
use Radiance\Lang;
use Radiance\Passkey;
use Radiance\Passkeys;
use Radiance\Sync\Devices;

/**
 * Passkeys on a paired device (owner, 2026-11-09: "Passkey sign-in"; radiance-pos-apps docs/PASSKEYS.md §2): signing a
 * person in online with their fingerprint or face (Android's Credential Manager, Windows Hello; the same RP id as the web,
 * posv3.radianceph.com), and the person's own passkeys in the app's Profile (the owner's answer: offered there only; the
 * password asked again to add one). The same verifier and rules as the web (core/Passkey, core/Passkeys). Signed by the
 * device as every sync route; 5 refused sign-ins in 10 minutes and the device waits (429 wait), passwords and passkeys
 * together. The browser's own JSON shapes (PublicKeyCredential*OptionsJSON, the *ResponseJSON credentials).
 *
 *   POST sync/passkey/challenge {person_id} or {username}
 *        → {challenge_id, expires_at, options: PublicKeyCredentialRequestOptionsJSON}: that person's passkeys only (the
 *          owner's dialog: "Username, then fingerprint"; the device's person tile); 409 no_passkey (none, or not someone
 *          who signs in here)
 *   POST sync/passkey/signin {challenge_id, credential: AuthenticationResponseJSON}
 *        → sync/signin's answer + method "passkey"; 409 challenge (none, used, expired, another device's), 401 passkey (a
 *          WebAuthn check failed), 401 login (the person may no longer sign in); new_password_due (and
 *          new_password_message) as sync/signin (a shop's admin still on the password the shop was made with: signed in,
 *          then sync/new_password with it typed, #331)
 *   With the person's own X-Rpos-Person (their Profile on the device):
 *   GET  sync/passkeys                         → {passkeys: [{id, name, created_at, last_used_at, synced}]}
 *   POST sync/passkeys/options {password}      → {challenge_id, expires_at, options: PublicKeyCredentialCreationOptionsJSON};
 *                                                401 login (not their password), 429 wait (the device's 5 in 10 minutes)
 *   POST sync/passkeys/add {challenge_id, name, credential: RegistrationResponseJSON} → {passkeys}; 401 passkey, 409 challenge
 *   POST sync/passkeys/<id>/remove             → {passkeys}; 404 not_found
 * Every refusal of the shop: 402 unpaid, 503 stopped, as sync/signin.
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
        $this->passkey_open();
        match (explode('?', (string) (SEGMENTS[3] ?? ''))[0]) {
            'challenge' => $this->passkey_challenge($now),
            'signin' => $this->passkey_signin($now),
            default => $this->refuse(404, 'unknown'),
        };
    }

    /** The person's own passkeys, from their Profile on the device */
    public function passkeys(): void
    {
        $method = $this->method() === 'POST' ? 'POST' : 'GET';
        $this->verified($method);
        $this->passkey_open();
        $me = $this->person();
        $now = time();
        $part = static fn (int $i): string => explode('?', (string) (SEGMENTS[$i] ?? ''))[0];
        [$a, $b] = [$part(3), $part(4)];
        match (true) {
            $method === 'GET' && $a === '' => $this->answer(['passkeys' => $this->passkeys_list($me)]),
            $method === 'POST' && $a === 'options' => $this->passkeys_options($me, $now),
            $method === 'POST' && $a === 'add' => $this->passkeys_add($me, $now),
            $method === 'POST' && ctype_digit($a) && $b === 'remove' => $this->passkeys_remove($me, (int) $a, $now),
            default => $this->refuse(404, 'unknown'),
        };
    }

    /** The shop takes sign-ins (core/Auth::gate), the words loaded */
    private function passkey_open(): void
    {
        Lang::load('rpos_passkey');
        $closed = Auth::gate();
        if ($closed !== null) {
            $this->refuse($closed === Auth::UNPAID ? 402 : 503, $closed === Auth::UNPAID ? 'unpaid' : 'stopped');
        }
    }

    private function passkey_challenge(int $now): void
    {
        $body = $this->json();
        $person_id = 0;
        if (is_int($body['person_id'] ?? null) || (is_string($body['person_id'] ?? null) && ctype_digit($body['person_id']))) {
            $username = (string) ($this->db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => (int) $body['person_id']]) ?? '');
            $person_id = $username !== '' && Auth::person($this->db, $username) === (int) $body['person_id'] ? (int) $body['person_id'] : 0;
        } elseif (is_string($body['username'] ?? null) && trim($body['username']) !== '') {
            $person_id = Auth::person($this->db, $body['username']);
        } else {
            $this->refuse(400, 'body');
        }
        $ids = $person_id > 0 ? Passkeys::ids($this->db, $person_id) : [];
        if ($ids === []) {
            $this->refuse(409, 'no_passkey');
        }
        $challenge = Passkeys::challenge_for($this->db, 'signin', (int) $this->device['device_id'], $person_id, $now);
        $this->answer([
            'challenge_id' => $challenge,
            'expires_at' => $now + Passkey::CHALLENGE_SECONDS,
            'options' => Passkey::request_options(Passkey::rp(BASE_URL)['id'], $challenge, $ids),
        ]);
    }

    private function passkey_signin(int $now): void
    {
        $body = $this->json();
        $challenge = is_string($body['challenge_id'] ?? null) ? $body['challenge_id'] : (is_string($body['challenge'] ?? null) ? $body['challenge'] : '');
        $credential = is_array($body['credential'] ?? null) ? $body['credential'] : null;
        $person_id = Passkeys::take_challenge($this->db, $challenge, 'signin', (int) $this->device['device_id'], $now);
        if ($person_id === null || $credential === null) {
            Devices::signin_failed($this->db, $this->device, $now);
            $this->refuse(409, 'challenge');
        }
        // the person again: deleted, removed or renamed away since the challenge, they no longer sign in
        $username = (string) ($this->db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person_id]) ?? '');
        if ($person_id <= 0 || Auth::person($this->db, $username) !== $person_id) {
            $this->refuse(401, 'login');
        }
        $rp = Passkey::rp(BASE_URL);
        $check = Passkeys::sign_in($this->db, $person_id, $credential, $challenge, $rp['id'], Passkey::origins(BASE_URL), date('Y-m-d H:i:s', $now));
        if (!empty($check['banned'])) {
            // IAM Ban (#368): the assertion checked and the person is banned: 409 banned, the shop's words (not counted as a wrong try)
            Lang::load('rpos_iam');
            $this->refuse(409, 'banned', [], [], Auth::BANNED);
        }
        if (!$check['ok']) {
            Devices::signin_failed($this->db, $this->device, $now);
            $this->refuse(401, 'passkey', [], [], 'rpos_passkey_signin_failed');
        }
        $this->signed_in($person_id, $now, (string) $check['name']);
    }

    /** @return list<array{id: int, name: string, created_at: string, last_used_at: ?string, synced: bool}> */
    private function passkeys_list(int $me): array
    {
        return array_map(static fn (array $k): array => ['id' => $k['passkey_id'], 'name' => $k['name'], 'created_at' => $k['created_at'], 'last_used_at' => $k['last_used_at'], 'synced' => $k['synced']],
            Passkeys::of($this->db, $me));
    }

    private function passkeys_options(int $me, int $now): void
    {
        // the password asked again counts in the device's 5 in 10 minutes, and is refused at once past them (PASSKEYS.md
        // §9 item 9: a person's token alone must not let anyone keep guessing that person's password here)
        if (!Devices::signin_allowed($this->device, $now)) {
            $this->refuse(429, 'wait');
        }
        $body = $this->json();
        if (!Passkeys::password_ok($this->db, $me, is_string($body['password'] ?? null) ? $body['password'] : '')) {
            Devices::signin_failed($this->db, $this->device, $now);
            $this->refuse(401, 'login');
        }
        $person = $this->db->row('SELECT e.username, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.person_id = :p', ['p' => $me]) ?? [];
        $company = (string) \Radiance\AppConfig::get('company', '');
        $challenge = Passkeys::challenge_for($this->db, 'create', (int) $this->device['device_id'], $me, $now);
        $this->answer([
            'challenge_id' => $challenge,
            'expires_at' => $now + Passkey::CHALLENGE_SECONDS,
            'options' => Passkey::creation_options(Passkey::rp(BASE_URL)['id'], $company !== '' ? $company : 'Radiance POS', Passkeys::handle($this->db, $me),
                trim((string) ($person['username'] ?? '') . ' · ' . $company, ' ·'), trim((string) ($person['first_name'] ?? '') . ' ' . (string) ($person['last_name'] ?? '')),
                $challenge, Passkeys::ids($this->db, $me)),
        ]);
    }

    private function passkeys_add(int $me, int $now): void
    {
        $body = $this->json();
        $challenge = is_string($body['challenge_id'] ?? null) ? $body['challenge_id'] : '';
        if (Passkeys::take_challenge($this->db, $challenge, 'create', (int) $this->device['device_id'], $now) !== $me || !is_array($body['credential'] ?? null)) {
            $this->refuse(409, 'challenge');
        }
        $made = Passkey::register(Passkey::flat($body['credential']), $challenge, Passkey::rp(BASE_URL)['id'], Passkey::origins(BASE_URL));
        if (!$made['ok'] || Passkeys::add($this->db, $me, $made, is_string($body['name'] ?? null) ? $body['name'] : '', date('Y-m-d H:i:s', $now)) === null) {
            $this->refuse(401, 'passkey', [], [], 'rpos_passkey_add_failed');
        }
        $this->answer(['passkeys' => $this->passkeys_list($me)]);
    }

    private function passkeys_remove(int $me, int $id, int $now): void
    {
        if (!Passkeys::remove($this->db, $me, $id, date('Y-m-d H:i:s', $now))) {
            $this->refuse(404, 'not_found');
        }
        $this->answer(['passkeys' => $this->passkeys_list($me)]);
    }
}
