<?php
/*
 * A software passkey authenticator for the HTTP tests (core/Passkey checks what it makes): what a phone's or a PC's
 * navigator.credentials.create() / get() answer for an RP id and an origin, with a P-256 key (ES256), base64url fields.
 */
final class PasskeyAuthenticator
{
    public \OpenSSLAsymmetricKey $key;
    public string $id;
    private int $count = 0;

    public function __construct(private string $rp_id, private string $origin)
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->id = random_bytes(32);
    }

    public function credential_id(): string
    {
        return \Radiance\Passkey::b64url($this->id);
    }

    /** create()'s answer to the server's options (its challenge) */
    public function create(array $options): array
    {
        $d = openssl_pkey_get_details($this->key)['ec'];
        $cose = "\xa5" . "\x01\x02" . "\x03\x26" . "\x20\x01" . "\x21\x58\x20" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . "\x22\x58\x20" . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
        $auth = hash('sha256', $this->rp_id, true) . "\x45" . pack('N', 0) . str_repeat("\0", 16) . pack('n', strlen($this->id)) . $this->id . $cose;
        $att = "\xa3" . "\x63fmt" . "\x64none" . "\x67attStmt" . "\xa0" . "\x68authData" . "\x59" . pack('n', strlen($auth)) . $auth;

        return ['id' => $this->credential_id(), 'clientDataJSON' => $this->client('webauthn.create', (string) $options['challenge']), 'attestationObject' => \Radiance\Passkey::b64url($att)];
    }

    /** get()'s answer for a challenge */
    public function get(string $challenge): array
    {
        $auth = hash('sha256', $this->rp_id, true) . "\x05" . pack('N', ++$this->count);
        $client = $this->client('webauthn.get', $challenge);
        openssl_sign($auth . hash('sha256', (string) \Radiance\Passkey::unb64url($client), true), $sig, $this->key, OPENSSL_ALGO_SHA256);

        return ['id' => $this->credential_id(), 'clientDataJSON' => $client, 'authenticatorData' => \Radiance\Passkey::b64url($auth), 'signature' => \Radiance\Passkey::b64url($sig)];
    }

    private function client(string $type, string $challenge): string
    {
        return \Radiance\Passkey::b64url((string) json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false]));
    }
}
