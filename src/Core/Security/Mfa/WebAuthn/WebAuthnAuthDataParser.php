<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\WebAuthn;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Parses WebAuthn authenticatorData structures (registration and assertion) and verifies
 * cryptographic assertion signatures across ES256, ES384, RS256, and EdDSA credentials.
 */
final readonly class WebAuthnAuthDataParser
{
    private const int FLAG_USER_PRESENT = 0x01;
    private const int FLAG_USER_VERIFIED = 0x04;
    private const int FLAG_ATTESTED_CRED_DATA = 0x40;

    /**
     * Parses attested authenticatorData from a `webauthn.create` ceremony.
     *
     * @return array{credential_id: string, public_key_pem: string, algorithm: int, sign_count: int, aaguid: string}
     */
    public function parseAttestedAuthData(string $authData, string $rpId): array
    {
        if (strlen($authData) < 55) {
            throw new InvalidArgumentException('Truncated WebAuthn authenticatorData.');
        }

        $rpIdHash = substr($authData, 0, 32);
        $flags = ord($authData[32]);
        if (!hash_equals(hash('sha256', $rpId, true), $rpIdHash)) {
            throw new InvalidArgumentException('WebAuthn rpIdHash mismatch.');
        }
        if (($flags & self::FLAG_USER_PRESENT) === 0 || ($flags & self::FLAG_ATTESTED_CRED_DATA) === 0) {
            throw new InvalidArgumentException('WebAuthn user-present or attested-credential flag missing.');
        }

        /** @var array{1: int} $unpackedCount */
        $unpackedCount = unpack('N', substr($authData, 33, 4));
        $aaguidHex = bin2hex(substr($authData, 37, 16));
        /** @var array{1: int} $unpackedCredLen */
        $unpackedCredLen = unpack('n', substr($authData, 53, 2));
        $credLen = $unpackedCredLen[1];

        if ($credLen < 1 || 55 + $credLen >= strlen($authData)) {
            throw new InvalidArgumentException('Invalid WebAuthn credentialId length.');
        }

        $rawCredId = substr($authData, 55, $credLen);
        [$coseKey, ] = CborDecoder::decodeWithOffset($authData, 55 + $credLen);
        if (!is_array($coseKey)) {
            throw new InvalidArgumentException('Invalid COSE credential public key.');
        }

        [$pem, $alg] = CoseKeyToPemConverter::coseToPem($coseKey);

        return [
            'credential_id'  => rtrim(strtr(base64_encode($rawCredId), '+/', '-_'), '='),
            'public_key_pem' => $pem,
            'algorithm'      => $alg,
            'sign_count'     => $unpackedCount[1],
            'aaguid'         => $aaguidHex,
        ];
    }

    /**
     * Validates `rpIdHash` and UP/UV flags on raw assertion `authenticatorData` and extracts `sign_count`.
     *
     * @return array{raw: string, sign_count: int}|null
     */
    public function unpackAndVerifyAssertionAuthData(
        string $authData,
        string $cleanRpId,
        bool $mustVerifyUv
    ): ?array {
        if (strlen($authData) < 37) {
            return null;
        }
        $flags = ord($authData[32]);
        $flagsOk = ($flags & self::FLAG_USER_PRESENT) !== 0
            && (!$mustVerifyUv || ($flags & self::FLAG_USER_VERIFIED) !== 0);
        if (!hash_equals(hash('sha256', $cleanRpId, true), substr($authData, 0, 32)) || !$flagsOk) {
            return null;
        }
        /** @var array{1: int} $unpackedCount */
        $unpackedCount = unpack('N', substr($authData, 33, 4));

        return ['raw' => $authData, 'sign_count' => $unpackedCount[1]];
    }

    /**
     * Verifies a WebAuthn assertion signature against the stored credential public key.
     *
     * @param array<string, mixed> $stored
     */
    public function verifyCryptographicAssertion(string $signedPayload, string $signature, array $stored): bool
    {
        $pem = (string) ($stored['public_key_pem'] ?? '');
        $alg = (int) ($stored['algorithm'] ?? CoseKeyToPemConverter::ALG_ES256);

        if ($alg === CoseKeyToPemConverter::ALG_EDDSA) {
            $pubKey = openssl_pkey_get_public($pem);
            return $pubKey !== false && openssl_verify($signedPayload, $signature, $pubKey, 0) === 1;
        }

        $openSslAlg = $alg === CoseKeyToPemConverter::ALG_ES384 ? OPENSSL_ALGO_SHA384 : OPENSSL_ALGO_SHA256;
        $sigToVerify = $signature;
        $sigLen = strlen($signature);
        $isDerSequence = $sigLen >= 6
            && $signature[0] === "\x30"
            && (ord($signature[1]) + 2) === $sigLen
            && $signature[2] === "\x02";
        if ($alg === CoseKeyToPemConverter::ALG_ES256 && $sigLen === 64 && !$isDerSequence) {
            $sigToVerify = CoseKeyToPemConverter::ecdsaJoseToDer($signature, 32);
        }

        return openssl_verify($signedPayload, $sigToVerify, $pem, $openSslAlg) === 1;
    }
}
