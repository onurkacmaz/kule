<?php

namespace Features\Auth\Passkeys\Infrastructure;

use App\Models\User;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Counter\CounterChecker;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * The WebAuthn relying party: builds the options the browser passes to
 * navigator.credentials.create() / get() and verifies what comes back.
 *
 * Passkeys must be verified by the person (biometrics or PIN): options ask
 * for `userVerification: required` and answers without the UV flag fail.
 * Credential ids and public keys are stored base64url.
 */
class WebAuthnServer
{
    public const int MAX_CREDENTIAL_ID_LENGTH = 512;

    /** COSE ES256 and RS256, the algorithms every platform authenticator offers. */
    private const array ALGORITHMS = [-7, -257];

    private ?SerializerInterface $serializer = null;

    /**
     * @return array<string, mixed> options for navigator.credentials.create(), as JSON
     */
    public function creationOptions(User $user, string $challenge): array
    {
        return $this->toArray($this->buildCreationOptions($user, $challenge));
    }

    /**
     * @return array<string, mixed> options for navigator.credentials.get(), as JSON
     */
    public function requestOptions(string $challenge, ?User $user): array
    {
        return $this->toArray($this->buildRequestOptions($challenge, $user));
    }

    /**
     * @param  array<string, mixed>  $credential  PublicKeyCredential.toJSON() of a registration
     * @return array{credential_id: string, public_key: string, sign_count: int, transports: list<string>, aaguid: string}
     *
     * @throws InvalidPasskeyException
     */
    public function verifyAttestation(array $credential, string $challenge, User $user): array
    {
        try {
            $response = $this->parse($credential)->response;

            if (! $response instanceof AuthenticatorAttestationResponse) {
                throw new InvalidPasskeyException('Not a registration response.');
            }

            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->creationCeremony())
                ->check($response, $this->buildCreationOptions($user, $challenge), $this->rpId());
        } catch (InvalidPasskeyException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new InvalidPasskeyException('Passkey registration rejected: '.$e->getMessage(), previous: $e);
        }

        $credentialId = Base64UrlSafe::encodeUnpadded($record->publicKeyCredentialId);

        // WebAuthn allows ids up to 1023 bytes; the column holds 512 characters.
        if (strlen($credentialId) > self::MAX_CREDENTIAL_ID_LENGTH) {
            throw new InvalidPasskeyException('Credential id longer than '.self::MAX_CREDENTIAL_ID_LENGTH.' characters.');
        }

        return [
            'credential_id' => $credentialId,
            'public_key' => Base64UrlSafe::encodeUnpadded($record->credentialPublicKey),
            'sign_count' => $record->counter,
            'transports' => array_values(array_filter($record->transports, 'is_string')),
            'aaguid' => $record->aaguid->toRfc4122(),
        ];
    }

    /**
     * @param  array<string, mixed>  $credential  PublicKeyCredential.toJSON() of a sign-in
     * @return int the authenticator's new sign counter
     *
     * @throws InvalidPasskeyException
     */
    public function verifyAssertion(array $credential, string $challenge, Passkey $passkey): int
    {
        try {
            $response = $this->parse($credential)->response;

            if (! $response instanceof AuthenticatorAssertionResponse) {
                throw new InvalidPasskeyException('Not a sign-in response.');
            }

            if (! $response->authenticatorData->isUserVerified()) {
                throw new InvalidPasskeyException('The person was not verified by the authenticator.');
            }

            $record = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())
                ->check($this->record($passkey), $response, $this->buildRequestOptions($challenge, null), $this->rpId(), $passkey->user_id);
        } catch (InvalidPasskeyException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new InvalidPasskeyException('Passkey sign-in rejected: '.$e->getMessage(), previous: $e);
        }

        return $record->counter;
    }

    /**
     * The credential id a browser answer claims, base64url, or null when the
     * payload has none.
     *
     * @param  array<string, mixed>  $credential
     */
    public static function credentialId(array $credential): ?string
    {
        $id = $credential['id'] ?? null;

        if (! is_string($id) || $id === '' || strlen($id) > 1400) {
            return null;
        }

        try {
            return Base64UrlSafe::encodeUnpadded(Base64UrlSafe::decodeNoPadding(rtrim($id, '=')));
        } catch (Throwable) {
            return null;
        }
    }

    private function buildCreationOptions(User $user, string $challenge): PublicKeyCredentialCreationOptions
    {
        return PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create((string) config('webauthn.rp_name'), $this->rpId()),
            user: PublicKeyCredentialUserEntity::create($user->email, (string) $user->id, $user->name),
            challenge: $challenge,
            pubKeyCredParams: array_map(fn (int $alg) => PublicKeyCredentialParameters::createPk($alg), self::ALGORITHMS),
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $user->passkeys()->get()->map(fn (Passkey $passkey) => $this->descriptor($passkey))->all(),
            timeout: $this->timeout(),
        );
    }

    private function buildRequestOptions(string $challenge, ?User $user): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            challenge: $challenge,
            rpId: $this->rpId(),
            allowCredentials: $user === null ? [] : $user->passkeys()->get()->map(fn (Passkey $passkey) => $this->descriptor($passkey))->all(),
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: $this->timeout(),
        );
    }

    private function descriptor(Passkey $passkey): PublicKeyCredentialDescriptor
    {
        return PublicKeyCredentialDescriptor::create(
            PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            Base64UrlSafe::decodeNoPadding($passkey->credential_id),
            $passkey->transports ?? [],
        );
    }

    private function record(Passkey $passkey): CredentialRecord
    {
        return CredentialRecord::create(
            publicKeyCredentialId: Base64UrlSafe::decodeNoPadding($passkey->credential_id),
            type: PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            transports: $passkey->transports ?? [],
            attestationType: 'none',
            trustPath: EmptyTrustPath::create(),
            aaguid: $passkey->aaguid ? Uuid::fromString($passkey->aaguid) : Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            credentialPublicKey: Base64UrlSafe::decodeNoPadding($passkey->public_key),
            userHandle: (string) $passkey->user_id,
            counter: $passkey->sign_count,
        );
    }

    /**
     * @param  array<string, mixed>  $credential
     */
    private function parse(array $credential): PublicKeyCredential
    {
        return $this->serializer()->deserialize(json_encode($credential, JSON_THROW_ON_ERROR), PublicKeyCredential::class, 'json');
    }

    private function ceremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins((array) config('webauthn.origins', []));
        // PasskeyAssertions checks the counter, so a clone can be recorded before it is refused.
        $factory->setCounterChecker(new class implements CounterChecker
        {
            public function check(CredentialRecord $credentialRecord, int $currentCounter): void {}
        });

        return $factory;
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(object $options): array
    {
        return json_decode($this->serializer()->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]), true, flags: JSON_THROW_ON_ERROR);
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(new AttestationStatementSupportManager))->create();
    }

    private function rpId(): string
    {
        return (string) config('webauthn.rp_id');
    }

    private function timeout(): int
    {
        return (int) config('webauthn.challenge_ttl', 5) * 60_000;
    }
}
