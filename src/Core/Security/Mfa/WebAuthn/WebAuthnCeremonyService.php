<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\WebAuthn;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Utils\JsonArrayHelper;
use InvalidArgumentException;

/** FIDO2 / WebAuthn Level 2 Registration and Assertion Ceremony Engine. */
final readonly class WebAuthnCeremonyService implements WebAuthnCeremonyServiceInterface
{
    private const int CHALLENGE_TTL_SECONDS = 300;

    private WebAuthnAuthDataParser $authDataParser;

    public function __construct(
        private WebAuthnCredentialRepositoryInterface $credentialRepository,
        private SsoAuthStateRepositoryInterface $stateRepository,
        private ?TrustedDomainService $trustedDomainService = null,
        ?WebAuthnAuthDataParser $authDataParser = null
    ) {
        $this->authDataParser = $authDataParser ?? new WebAuthnAuthDataParser();
    }

    /** {@inheritdoc} */
    public function createRegistrationOptions(
        int $userId,
        string $username,
        string $displayName,
        string $rpId,
        int $tierId
    ): array {
        $challenge = self::base64UrlEncode(random_bytes(32));
        $cleanRpId = strtolower(trim($rpId));
        $this->stateRepository->storeState(
            $challenge,
            SsoAuthStateRepositoryInterface::TYPE_WEBAUTHN_CHALLENGE,
            $tierId,
            self::CHALLENGE_TTL_SECONDS,
            null,
            [
                'step_up_user_id' => $userId,
                'metadata' => ['ceremony' => 'create', 'rp_id' => $cleanRpId, 'user_id' => $userId],
            ]
        );

        $exclude = array_map(
            static fn(array $c): array => ['type' => 'public-key', 'id' => (string) ($c['credential_id'] ?? '')],
            $this->credentialRepository->findActiveByUser($userId)
        );

        return [
            'challenge' => $challenge, 'rp' => ['name' => 'Ammonly', 'id' => $cleanRpId],
            'user' => [
                'id' => self::base64UrlEncode(pack('N', $userId)), 'name' => $username,
                'displayName' => $displayName !== '' ? $displayName : $username,
            ],
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => CoseKeyToPemConverter::ALG_ES256],
                ['type' => 'public-key', 'alg' => CoseKeyToPemConverter::ALG_EDDSA],
                ['type' => 'public-key', 'alg' => CoseKeyToPemConverter::ALG_RS256],
            ],
            'timeout' => self::CHALLENGE_TTL_SECONDS * 1000, 'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'preferred'],
            'excludeCredentials' => $exclude,
        ];
    }

    /** {@inheritdoc} */
    public function verifyRegistration(
        int $userId,
        string $rpId,
        int $tierId,
        string $deviceName,
        string $clientDataJsonB64,
        string $attestationObjectB64,
        array $transports = []
    ): array {
        $cleanRpId = strtolower(trim($rpId));
        try {
            $parsed = $this->validateAndParseRegistration(
                $userId, $cleanRpId, $tierId, $clientDataJsonB64, $attestationObjectB64
            );
        } catch (InvalidArgumentException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        $recordId = $this->credentialRepository->saveCredential(
            $userId, $parsed['credential_id'], $parsed['public_key_pem'],
            $parsed['algorithm'], $parsed['sign_count'], $deviceName,
            ['aaguid' => $parsed['aaguid'], 'transports' => $transports]
        );

        return [
            'success' => true, 'credential_id' => $recordId, 'message' => 'WebAuthn passkey registered successfully.',
        ];
    }

    /** @return array{credential_id: string, public_key_pem: string, algorithm: int, sign_count: int, aaguid: string} */
    private function validateAndParseRegistration(
        int $userId,
        string $cleanRpId,
        int $tierId,
        string $clientDataJsonB64,
        string $attestationObjectB64
    ): array {
        $clientCheck = $this->verifyClientData($clientDataJsonB64, 'webauthn.create', $cleanRpId, $tierId);
        if ($clientCheck === null) {
            throw new InvalidArgumentException('Invalid WebAuthn clientDataJSON, origin, or challenge.');
        }
        $stateMeta = $clientCheck['state']['metadata'];
        if ((int) ($stateMeta['user_id'] ?? 0) !== $userId || ($stateMeta['ceremony'] ?? '') !== 'create') {
            throw new InvalidArgumentException('WebAuthn registration challenge user mismatch.');
        }
        $attRaw = self::base64UrlDecode($attestationObjectB64);
        if ($attRaw === null) {
            throw new InvalidArgumentException('Malformed WebAuthn attestationObject encoding.');
        }
        $decodedAtt = CborDecoder::decode($attRaw);
        if (!is_array($decodedAtt) || !is_string($decodedAtt['authData'] ?? null)) {
            throw new InvalidArgumentException('Missing authData in WebAuthn attestationObject.');
        }
        $parsed = $this->authDataParser->parseAttestedAuthData($decodedAtt['authData'], $cleanRpId);
        if ($this->credentialRepository->findByCredentialId($parsed['credential_id']) !== null) {
            throw new InvalidArgumentException('This WebAuthn security key is already registered.');
        }

        return $parsed;
    }

    /** {@inheritdoc} */
    public function createAuthenticationOptions(
        ?int $userId,
        string $rpId,
        int $tierId,
        ?string $mfaTicket = null,
        bool $requireUserVerification = true
    ): array {
        $challenge = self::base64UrlEncode(random_bytes(32));
        $cleanRpId = strtolower(trim($rpId));
        $this->stateRepository->storeState(
            $challenge, SsoAuthStateRepositoryInterface::TYPE_WEBAUTHN_CHALLENGE,
            $tierId, self::CHALLENGE_TTL_SECONDS, null,
            [
                'step_up_user_id' => $userId,
                'metadata' => [
                    'ceremony' => 'get', 'rp_id' => $cleanRpId, 'user_id' => $userId,
                    'mfa_ticket' => $mfaTicket, 'require_uv' => $requireUserVerification,
                ],
            ]
        );

        $allowCredentials = [];
        if ($userId !== null && $userId > 0) {
            foreach ($this->credentialRepository->findActiveByUser($userId) as $cred) {
                $item = ['type' => 'public-key', 'id' => (string) ($cred['credential_id'] ?? '')];
                if (!empty($cred['transports']) && is_array($cred['transports'])) {
                    $item['transports'] = $cred['transports'];
                }
                $allowCredentials[] = $item;
            }
        }

        return [
            'challenge' => $challenge, 'rpId' => $cleanRpId, 'timeout' => self::CHALLENGE_TTL_SECONDS * 1000,
            'userVerification' => $requireUserVerification ? 'required' : 'preferred',
            'allowCredentials' => $allowCredentials,
        ];
    }

    /** {@inheritdoc} */
    public function verifyAuthentication(
        string $rpId,
        int $tierId,
        string $credentialId,
        string $clientDataJsonB64,
        string $authenticatorDataB64,
        string $signatureB64,
        ?int $expectedUserId = null
    ): ?int {
        $cleanRpId = strtolower(trim($rpId));
        $clientCheck = $this->verifyClientData($clientDataJsonB64, 'webauthn.get', $cleanRpId, $tierId);
        $signature = self::base64UrlDecode($signatureB64);
        $ceremony = $clientCheck['state']['metadata']['ceremony'] ?? '';
        if ($clientCheck === null || $signature === null || $ceremony !== 'get') {
            return null;
        }

        $mustVerifyUv = (bool) ($clientCheck['state']['metadata']['require_uv'] ?? true);
        $rawAuthData = self::base64UrlDecode($authenticatorDataB64);
        $unpackedAuth = $rawAuthData !== null
            ? $this->authDataParser->unpackAndVerifyAssertionAuthData($rawAuthData, $cleanRpId, $mustVerifyUv)
            : null;
        $challengeUserId = $clientCheck['state']['metadata']['user_id'] ?? null;
        $stored = $unpackedAuth !== null ? $this->findAuthorizedCredentialForAssertion(
            $credentialId, $expectedUserId, $challengeUserId, $unpackedAuth['sign_count']
        ) : null;

        $isValidSig = $unpackedAuth !== null && $stored !== null
            && $this->authDataParser->verifyCryptographicAssertion(
                $unpackedAuth['raw'] . hash('sha256', $clientCheck['raw_client_data'], true),
                $signature,
                $stored
            );
        if (
            !$isValidSig
            || !$this->credentialRepository->updateSignCountAndLastUsed(
                (int) $stored['id'],
                $unpackedAuth['sign_count']
            )
        ) {
            return null;
        }

        return (int) ($stored['user_id'] ?? 0);
    }

    /** @return array<string, mixed>|null */
    private function findAuthorizedCredentialForAssertion(
        string $credentialId,
        ?int $expectedUserId,
        mixed $challengeUserId,
        int $signCount
    ): ?array {
        $stored = $this->credentialRepository->findByCredentialId($credentialId);
        if ($stored === null) {
            return null;
        }
        $credUserId = (int) ($stored['user_id'] ?? 0);
        $prevCount = (int) ($stored['sign_count'] ?? 0);
        $userMismatch = ($expectedUserId !== null && $expectedUserId > 0 && $credUserId !== $expectedUserId)
            || (is_int($challengeUserId) && $challengeUserId > 0 && $credUserId !== $challengeUserId);

        return ($userMismatch || (($prevCount > 0 || $signCount > 0) && $signCount <= $prevCount)) ? null : $stored;
    }

    /** @return array{raw_client_data: string, state: array<string, mixed>}|null */
    private function verifyClientData(
        string $clientDataJsonB64,
        string $expectedType,
        string $expectedRpId,
        int $tierId
    ): ?array {
        $rawClientData = self::base64UrlDecode($clientDataJsonB64);
        $clientData = $rawClientData !== null ? JsonArrayHelper::decode($rawClientData) : [];
        $type = is_string($clientData['type'] ?? null) ? $clientData['type'] : '';
        $challenge = is_string($clientData['challenge'] ?? null) ? $clientData['challenge'] : '';
        $origin = is_string($clientData['origin'] ?? null) ? $clientData['origin'] : '';

        if ($rawClientData === null || $type !== $expectedType || $challenge === ''
            || !$this->isOriginValidForRpId($origin, $expectedRpId)) {
            return null;
        }
        $state = $this->stateRepository->consumeState(
            $challenge,
            SsoAuthStateRepositoryInterface::TYPE_WEBAUTHN_CHALLENGE,
            $tierId
        );

        return ($state === null || ($state['metadata']['rp_id'] ?? '') !== $expectedRpId)
            ? null
            : ['raw_client_data' => $rawClientData, 'state' => $state];
    }

    private function isOriginValidForRpId(string $origin, string $rpId): bool
    {
        $parsed = SafeUriParser::parse($origin);
        $scheme = $parsed->scheme ?? '';
        $host = $parsed->host ?? '';
        $hasValidScheme = $scheme === 'https' || ($scheme === 'http' && $host === 'localhost');
        $hasOriginOnlyParts = $parsed !== null
            && $parsed->path === null
            && $parsed->query === null
            && $parsed->fragment === null
            && $parsed->user === null
            && $parsed->pass === null;
        $matchesRpId = $host === $rpId || str_ends_with($host, '.' . $rpId);

        return $host !== ''
            && $hasValidScheme
            && $hasOriginOnlyParts
            && $matchesRpId
            && ($this->trustedDomainService === null || $this->trustedDomainService->isHostTrusted($host));
    }

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): ?string
    {
        $clean = trim($encoded);
        if ($clean === '' || !preg_match('/^[\w\-]+=*$/', $clean)) {
            return null;
        }

        $remainder = strlen($clean) % 4;
        if ($remainder > 0) {
            $clean .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($clean, '-_', '+/'), true);

        return $decoded !== false ? $decoded : null;
    }
}
