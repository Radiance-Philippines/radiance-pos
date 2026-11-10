<?php
namespace Radiance;

/**
 * Passkeys (WebAuthn Level 2) for signing in with the device's fingerprint, face or PIN instead of the password (owner,
 * 2026-11-09: "passkey?" then "Passkey sign-in"; his dialog with the web: "Username, then fingerprint", "Everyone"). The
 * password stays. Pure checks of what the browser (navigator.credentials) or an app (Android Credential Manager,
 * Windows Hello) sends, with the PHP openssl and sodium already in use for the devices' keys; no library:
 *   - registration: clientDataJSON (type webauthn.create, the challenge we gave, our origin), the attestation object
 *     (CBOR: its authenticator data; attestation "none" is asked for and no attestation is trusted or needed), the
 *     authenticator data (our RP id's hash, user present, a credential), the credential's COSE key as a PEM;
 *   - sign-in: clientDataJSON (webauthn.get, the challenge, the origin), the authenticator data (the RP id's hash, user
 *     present), the signature over authenticatorData || SHA-256(clientDataJSON) by the stored key, and the signature
 *     counter (a counter that goes backwards, when both are counting, is a cloned key: refused).
 * Keys: ES256 (-7, P-256: most phones and security keys), RS256 (-257: Windows Hello), EdDSA (-8, Ed25519).
 * Every shop is under one RP id (posv3.radianceph.com, the host of BASE_URL); each shop keeps its own credentials in its
 * own file (rpos_passkeys, migrations/0046) and its own user handle per person (user_handle()), so a passkey of one shop
 * never signs anyone in at another.
 */
final class Passkey
{
    public const ES256 = -7;
    public const RS256 = -257;
    public const EDDSA = -8;
    public const ALGS = [self::ES256, self::RS256, self::EDDSA];
    /** how long a challenge is good for, and the browser's own timeout */
    public const CHALLENGE_SECONDS = 300;
    public const TIMEOUT_MS = 120000;
    /**
     * The apps' own origins, accepted beside the web's (sync/passkey): an Android app that Credential Manager lets use
     * this RP id (the site's /.well-known/assetlinks.json names it) signs as "android:apk-key-hash:<its signing
     * certificate's SHA-256, base64url>". The release key of com.radianceph.posv3 (CN=Radiance POS, RSA 4096, the owner's
     * dialog with the Android session, 2026-11-09), accepted by every shop; a Play-signed build adds its own when Play
     * shows it.
     */
    public const APP_ORIGINS = ['android:apk-key-hash:tW2yWp6N8LzGz6h9nAR3FChnt_2FMv-FJhxB2TYRZ_w'];
    /**
     * The apps' debug builds (com.radianceph.posv3.debug, ribs02's Android debug key): for testing only, accepted only
     * by a shop whose .env sets PASSKEY_DEBUG_APPS=1 (the demo line's test shops), never by a paying shop
     */
    public const DEBUG_APP_ORIGINS = ['android:apk-key-hash:_N_mhaQ6nbGhubKKUKiq5E6AOoS3BR8pAOZfWbA11Zo'];

    private const FLAG_UP = 0x01;
    private const FLAG_UV = 0x04;
    private const FLAG_BS = 0x10;
    private const FLAG_AT = 0x40;

    /**
     * The origins a passkey's client data may name here: the web's (the shop's address), the apps' release builds, and
     * the apps' debug builds where the shop's .env allows them
     * @return list<string>
     */
    public static function origins(string $base_url, ?bool $debug_apps = null): array
    {
        $debug_apps ??= (string) ($GLOBALS['rpos_env']['PASSKEY_DEBUG_APPS'] ?? '') === '1';
        return array_values(array_merge([self::rp($base_url)['origin']], self::APP_ORIGINS, $debug_apps ? self::DEBUG_APP_ORIGINS : []));
    }

    /**
     * A credential as the browser's toJSON() writes it (RegistrationResponseJSON / AuthenticationResponseJSON: the fields
     * under "response") or flat (this POS's own pages): the flat form either way
     */
    public static function flat(array $credential): array
    {
        $response = is_array($credential['response'] ?? null) ? $credential['response'] : [];
        $flat = ['id' => $credential['rawId'] ?? $credential['id'] ?? null];
        foreach (['clientDataJSON', 'attestationObject', 'authenticatorData', 'signature', 'userHandle'] as $field) {
            $flat[$field] = $response[$field] ?? $credential[$field] ?? null;
        }

        return $flat;
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64url(string $text): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/', $text) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);

        return $raw === false ? null : $raw;
    }

    /** A new challenge: 32 random bytes, base64url */
    public static function challenge(): string
    {
        return self::b64url(random_bytes(32));
    }

    /**
     * The relying party every Radiance site shares (owner, 2026-11-10, the IAM plan, radianceph#61): one passkey signs in
     * on posv3, the Academy and Radiance ID. Its apps' link file is https://radianceph.com/.well-known/assetlinks.json.
     */
    public const RP_ID = 'radianceph.com';

    /**
     * The RP id and the origin, from the shop's address (BASE_URL): https://posv3.radianceph.com/<shop>/ is RP_ID with the
     * origin https://posv3.radianceph.com; any other host (a local run, 127.0.0.1) is its own RP id
     */
    public static function rp(string $base_url): array
    {
        $parts = parse_url($base_url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $id = $host === self::RP_ID || str_ends_with($host, '.' . self::RP_ID) ? self::RP_ID : $host;

        return ['id' => $id, 'origin' => $scheme . '://' . $host . $port];
    }

    /** A person's user handle in this shop: never their id itself, never the same in two shops */
    public static function user_handle(string $shop, int $person_id): string
    {
        return self::b64url(substr(hash('sha256', 'rpos-passkey|' . $shop . '|' . $person_id, true), 0, 32));
    }

    /**
     * What navigator.credentials.create() is given (PublicKeyCredentialCreationOptions, binary fields as base64url)
     * @param list<string> $exclude the person's credential ids already here (base64url)
     */
    public static function creation_options(string $rp_id, string $rp_name, string $user_handle, string $user_name, string $display_name, string $challenge, array $exclude): array
    {
        return [
            'challenge' => $challenge,
            'rp' => ['id' => $rp_id, 'name' => $rp_name],
            'user' => ['id' => $user_handle, 'name' => $user_name, 'displayName' => $display_name],
            'pubKeyCredParams' => array_map(static fn (int $alg): array => ['type' => 'public-key', 'alg' => $alg], self::ALGS),
            'timeout' => self::TIMEOUT_MS,
            'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            'excludeCredentials' => array_map(static fn (string $id): array => ['type' => 'public-key', 'id' => $id], $exclude),
        ];
    }

    /**
     * What navigator.credentials.get() is given (PublicKeyCredentialRequestOptions)
     * @param list<string> $allow the person's credential ids (base64url): only theirs, in this shop, are offered
     */
    public static function request_options(string $rp_id, string $challenge, array $allow): array
    {
        return [
            'challenge' => $challenge,
            'rpId' => $rp_id,
            'timeout' => self::TIMEOUT_MS,
            'userVerification' => 'required',
            'allowCredentials' => array_map(static fn (string $id): array => ['type' => 'public-key', 'id' => $id], $allow),
        ];
    }

    /**
     * A new passkey checked: what the browser's create() answered (id, clientDataJSON, attestationObject, base64url)
     * @return array{ok: bool, error: ?string, credential_id?: string, public_key?: string, alg?: int, sign_count?: int, aaguid?: string}
     */
    public static function register(array $credential, string $challenge, string $rp_id, string|array $origin): array
    {
        $fail = static fn (string $why): array => ['ok' => false, 'error' => $why];
        $client = self::client_data($credential['clientDataJSON'] ?? null, 'webauthn.create', $challenge, $origin);
        if (is_string($client)) {
            return $fail($client);
        }
        $attestation = is_string($credential['attestationObject'] ?? null) ? self::unb64url($credential['attestationObject']) : null;
        if ($attestation === null) {
            return $fail('attestation');
        }
        try {
            $object = Cbor::decode($attestation);
        } catch (\Throwable) {
            return $fail('attestation');
        }
        if (!is_array($object) || !is_string($object['authData'] ?? null)) {
            return $fail('attestation');
        }
        $auth = self::auth_data($object['authData'], $rp_id, true);
        if (is_string($auth)) {
            return $fail($auth);
        }
        $id = is_string($credential['id'] ?? null) ? self::unb64url($credential['id']) : null;
        if ($id === null || $id !== $auth['credential_id']) {
            return $fail('credential');
        }
        $key = self::cose_to_key($auth['cose']);
        if ($key === null) {
            return $fail('algorithm');
        }

        return ['ok' => true, 'error' => null, 'credential_id' => self::b64url($auth['credential_id']), 'public_key' => $key['pem'], 'alg' => $key['alg'],
            'sign_count' => $auth['sign_count'], 'aaguid' => bin2hex($auth['aaguid']), 'synced' => $auth['synced']];
    }

    /**
     * A sign-in checked: what get() answered (id, clientDataJSON, authenticatorData, signature, base64url), against the
     * stored key and counter
     * @param string|null $user_handle the person's handle here: an assertion that names another is refused
     * @return array{ok: bool, error: ?string, sign_count?: int}
     */
    public static function verify(array $assertion, string $challenge, string $rp_id, string|array $origin, string $public_key, int $alg, int $stored_count, ?string $user_handle = null): array
    {
        $fail = static fn (string $why): array => ['ok' => false, 'error' => $why];
        $sent = $assertion['userHandle'] ?? null;
        if ($user_handle !== null && is_string($sent) && $sent !== '' && !hash_equals($user_handle, $sent)) {
            return $fail('user_handle');
        }
        $client_json = is_string($assertion['clientDataJSON'] ?? null) ? self::unb64url($assertion['clientDataJSON']) : null;
        $client = self::client_data($assertion['clientDataJSON'] ?? null, 'webauthn.get', $challenge, $origin);
        if (is_string($client) || $client_json === null) {
            return $fail(is_string($client) ? $client : 'client');
        }
        $auth_raw = is_string($assertion['authenticatorData'] ?? null) ? self::unb64url($assertion['authenticatorData']) : null;
        $signature = is_string($assertion['signature'] ?? null) ? self::unb64url($assertion['signature']) : null;
        if ($auth_raw === null || $signature === null || $signature === '') {
            return $fail('assertion');
        }
        $auth = self::auth_data($auth_raw, $rp_id, false);
        if (is_string($auth)) {
            return $fail($auth);
        }
        $signed = $auth_raw . hash('sha256', $client_json, true);
        if (!self::signature_ok($signed, $signature, $public_key, $alg)) {
            return $fail('signature');
        }
        // the counter: when the key counts, it only goes up (a copy of the key would repeat or go back)
        if (($auth['sign_count'] !== 0 || $stored_count !== 0) && $auth['sign_count'] <= $stored_count) {
            return $fail('counter');
        }

        return ['ok' => true, 'error' => null, 'sign_count' => $auth['sign_count']];
    }

    /** @return array<string, mixed>|string the client data, or why it is refused */
    /** @param string|list<string> $origin the origins accepted: the web's, and the apps' (APP_ORIGINS) */
    private static function client_data(mixed $text, string $type, string $challenge, string|array $origin): array|string
    {
        $json = is_string($text) ? self::unb64url($text) : null;
        $data = $json !== null ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return 'client';
        }
        if (($data['type'] ?? null) !== $type) {
            return 'type';
        }
        if (!is_string($data['challenge'] ?? null) || !hash_equals($challenge, $data['challenge'])) {
            return 'challenge';
        }
        if (!in_array($data['origin'] ?? null, (array) $origin, true) || !empty($data['crossOrigin'])) {
            return 'origin';
        }

        return $data;
    }

    /**
     * The authenticator data: our RP id, the user there (present, verified), the counter; with $created the credential
     * @return array{sign_count: int, synced: bool, credential_id?: string, aaguid?: string, cose?: array}|string
     */
    private static function auth_data(string $raw, string $rp_id, bool $created): array|string
    {
        if (strlen($raw) < 37) {
            return 'authenticator';
        }
        if (!hash_equals(hash('sha256', $rp_id, true), substr($raw, 0, 32))) {
            return 'rp';
        }
        $flags = ord($raw[32]);
        if (($flags & self::FLAG_UP) === 0 || ($flags & self::FLAG_UV) === 0) {
            return 'user';
        }
        $out = ['sign_count' => (int) unpack('N', substr($raw, 33, 4))[1], 'synced' => ($flags & self::FLAG_BS) !== 0];
        if (!$created) {
            return $out;
        }
        if (($flags & self::FLAG_AT) === 0 || strlen($raw) < 55) {
            return 'credential';
        }
        $out['aaguid'] = substr($raw, 37, 16);
        $length = (int) unpack('n', substr($raw, 53, 2))[1];
        $out['credential_id'] = substr($raw, 55, $length);
        if ($length < 16 || strlen($out['credential_id']) !== $length) {
            return 'credential';
        }
        try {
            $cose = Cbor::decode(substr($raw, 55 + $length), true);
        } catch (\Throwable) {
            return 'credential';
        }
        if (!is_array($cose)) {
            return 'credential';
        }
        $out['cose'] = $cose;

        return $out;
    }

    /** @return array{pem: string, alg: int}|null a COSE public key as what openssl / sodium read */
    private static function cose_to_key(array $cose): ?array
    {
        $alg = $cose[3] ?? null;
        $kty = $cose[1] ?? null;
        if ($alg === self::ES256 && $kty === 2 && ($cose[-1] ?? null) === 1 && is_string($cose[-2] ?? null) && is_string($cose[-3] ?? null)
            && strlen($cose[-2]) === 32 && strlen($cose[-3]) === 32) {
            // SubjectPublicKeyInfo: id-ecPublicKey, prime256v1, the uncompressed point
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $cose[-2] . $cose[-3];

            return ['pem' => self::pem($der), 'alg' => self::ES256];
        }
        if ($alg === self::RS256 && $kty === 3 && is_string($cose[-1] ?? null) && is_string($cose[-2] ?? null) && strlen($cose[-1]) >= 256) {
            $rsa = self::der(0x30, self::der_int($cose[-1]) . self::der_int($cose[-2]));
            $der = self::der(0x30, hex2bin('300d06092a864886f70d0101010500') . self::der(0x03, "\x00" . $rsa));

            return ['pem' => self::pem($der), 'alg' => self::RS256];
        }
        if ($alg === self::EDDSA && $kty === 1 && ($cose[-1] ?? null) === 6 && is_string($cose[-2] ?? null) && strlen($cose[-2]) === 32) {
            return ['pem' => 'ed25519:' . base64_encode($cose[-2]), 'alg' => self::EDDSA];
        }

        return null;
    }

    private static function signature_ok(string $signed, string $signature, string $public_key, int $alg): bool
    {
        if ($alg === self::EDDSA) {
            $raw = str_starts_with($public_key, 'ed25519:') ? base64_decode(substr($public_key, 8), true) : false;

            return $raw !== false && strlen($raw) === 32 && strlen($signature) === 64 && sodium_crypto_sign_verify_detached($signature, $signed, $raw);
        }
        if (!in_array($alg, [self::ES256, self::RS256], true)) {
            return false;
        }
        $key = openssl_pkey_get_public($public_key);
        // the key must be of the algorithm's kind (an EC key never passes for RS256, nor RSA for ES256)
        $type = $key !== false ? (openssl_pkey_get_details($key)['type'] ?? null) : null;
        if ($type !== ($alg === self::ES256 ? OPENSSL_KEYTYPE_EC : OPENSSL_KEYTYPE_RSA)) {
            return false;
        }

        return openssl_verify($signed, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function der(int $tag, string $body): string
    {
        $n = strlen($body);
        $length = $n < 0x80 ? chr($n) : (($bytes = ltrim(pack('N', $n), "\x00")) === '' ? "\x80" : chr(0x80 | strlen($bytes)) . $bytes);

        return chr($tag) . $length . $body;
    }

    /** An unsigned big-endian integer as DER INTEGER (a leading 0 when its top bit is set) */
    private static function der_int(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return self::der(0x02, $bytes);
    }
}
