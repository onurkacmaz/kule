<?php

namespace Tests\Support;

use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * A software passkey for tests: one ES256 credential that answers WebAuthn
 * registration and sign-in the way a browser and an authenticator would,
 * as the JSON of PublicKeyCredential.toJSON().
 */
final class VirtualAuthenticator
{
    private const int FLAG_USER_PRESENT = 0x01;

    private const int FLAG_USER_VERIFIED = 0x04;

    private const int FLAG_ATTESTED_DATA = 0x40;

    public readonly string $credentialId;

    private OpenSSLAsymmetricKey $key;

    public function __construct(
        public string $rpId = 'app.test',
        public string $origin = 'https://app.test',
        public int $signCount = 0,
        int $credentialIdLength = 32,
    ) {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        if ($key === false) {
            throw new RuntimeException('Could not create a P-256 key.');
        }

        $this->key = $key;
        $this->credentialId = random_bytes($credentialIdLength);
    }

    public function id(): string
    {
        return self::b64($this->credentialId);
    }

    /**
     * Answer navigator.credentials.create() for the given options.
     *
     * @param  array<string, mixed>  $options  creation options as JSON (challenge base64url)
     * @return array<string, mixed>
     */
    public function register(array $options, bool $userVerified = true): array
    {
        $clientData = $this->clientData('webauthn.create', (string) $options['challenge']);

        $attestedData = str_repeat("\0", 16)
            .pack('n', strlen($this->credentialId))
            .$this->credentialId
            .$this->cosePublicKey();

        $authData = $this->authData(
            self::FLAG_USER_PRESENT | ($userVerified ? self::FLAG_USER_VERIFIED : 0) | self::FLAG_ATTESTED_DATA,
        ).$attestedData;

        $attestationObject = self::cborMap([
            [self::cborText('fmt'), self::cborText('none')],
            [self::cborText('attStmt'), self::cborMap([])],
            [self::cborText('authData'), self::cborBytes($authData)],
        ]);

        return $this->credential([
            'clientDataJSON' => self::b64($clientData),
            'attestationObject' => self::b64($attestationObject),
            'transports' => ['internal'],
        ]);
    }

    /**
     * Answer navigator.credentials.get() for the given challenge.
     *
     * @param  string  $challenge  base64url, as in the request options
     * @return array<string, mixed>
     */
    public function assert(string $challenge, bool $userVerified = true, ?string $origin = null, ?string $userHandle = null): array
    {
        $this->signCount++;

        $clientData = $this->clientData('webauthn.get', $challenge, $origin);
        $authData = $this->authData(self::FLAG_USER_PRESENT | ($userVerified ? self::FLAG_USER_VERIFIED : 0));

        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => self::b64($clientData),
            'authenticatorData' => self::b64($authData),
            'signature' => self::b64($signature),
            'userHandle' => $userHandle === null ? null : self::b64($userHandle),
        ]);
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function credential(array $response): array
    {
        return [
            'id' => $this->id(),
            'rawId' => $this->id(),
            'type' => 'public-key',
            'authenticatorAttachment' => 'platform',
            'response' => array_filter($response, fn ($value) => $value !== null),
            'clientExtensionResults' => [],
        ];
    }

    private function clientData(string $type, string $challenge, ?string $origin = null): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => $challenge,
            'origin' => $origin ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function authData(int $flags): string
    {
        return hash('sha256', $this->rpId, true).chr($flags).pack('N', $this->signCount);
    }

    private function cosePublicKey(): string
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];

        // {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}
        return self::cborMap([
            [self::cborInt(1), self::cborInt(2)],
            [self::cborInt(3), self::cborInt(-7)],
            [self::cborInt(-1), self::cborInt(1)],
            [self::cborInt(-2), self::cborBytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))],
            [self::cborInt(-3), self::cborBytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))],
        ]);
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function cborHead(int $major, int $length): string
    {
        return match (true) {
            $length < 24 => chr(($major << 5) | $length),
            $length < 0x100 => chr(($major << 5) | 24).chr($length),
            $length < 0x10000 => chr(($major << 5) | 25).pack('n', $length),
            default => chr(($major << 5) | 26).pack('N', $length),
        };
    }

    private static function cborInt(int $value): string
    {
        return $value >= 0 ? self::cborHead(0, $value) : self::cborHead(1, -1 - $value);
    }

    private static function cborBytes(string $bytes): string
    {
        return self::cborHead(2, strlen($bytes)).$bytes;
    }

    private static function cborText(string $text): string
    {
        return self::cborHead(3, strlen($text)).$text;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $pairs  encoded key and value
     */
    private static function cborMap(array $pairs): string
    {
        return self::cborHead(5, count($pairs)).implode('', array_map(fn (array $pair) => $pair[0].$pair[1], $pairs));
    }
}
