<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use UnexpectedValueException;

/**
 * Post-quantum Harvest-Now-Decrypt-Later (HNDL) symmetric key-wrapping & HMAC proof helper
 * for `AMMONLY-JOIN-v1` cluster pairing handshakes.
 *
 * Uses the out-of-band 256-bit `join_token_hash = SHA-256(join_secret)` persisted on the standalone
 * node as a quantum-resistant pre-shared secret:
 * 1. Panel transmits `pqc-hmac-v1:<HMAC-SHA256>` instead of the raw `join_secret` on the wire.
 * 2. Panel wraps `pair_signing_key` and `cluster_bearer_token` inside an inner `AES-256-GCM`
 *    (`HKDF-SHA256`) AEAD envelope bound to `{tier}:{panelFingerprint}:{timestamp}` BEFORE outer
 *    X25519/RSA asymmetric sealing, preventing passive quantum decryption of recorded handshakes.
 *
 * @package App\Core\Tier\Application\Service
 */
final readonly class ClusterPqcHandshakeCipher
{
    public const string PROOF_PREFIX = 'pqc-hmac-v1:';
    private const string CIPHER = 'aes-256-gcm';
    private const int IV_BYTES = 12;
    private const int TAG_BYTES = 16;
    private const string HKDF_INFO_PREFIX = 'ammonly-cluster-join-pqc-v1:';

    public static function computeJoinProofFromSecret(
        string $rawJoinSecret,
        string $panelFingerprint,
        int $timestamp,
    ): string {
        $joinTokenHash = hash('sha256', trim($rawJoinSecret));

        return self::computeJoinProofFromHash($joinTokenHash, $panelFingerprint, $timestamp);
    }

    public static function computeJoinProofFromHash(
        string $joinTokenHash,
        string $panelFingerprint,
        int $timestamp,
    ): string {
        $canonical = trim($panelFingerprint) . '|' . $timestamp;

        return self::PROOF_PREFIX . hash_hmac('sha256', $canonical, strtolower(trim($joinTokenHash)));
    }

    public static function verifyJoinProofOrLegacySecret(
        string $providedSecretOrProof,
        string $expectedJoinTokenHash,
        string $panelFingerprint,
        int $timestamp,
    ): bool {
        $cleanExpected = strtolower(trim($expectedJoinTokenHash));
        $cleanProvided = trim($providedSecretOrProof);
        if ($cleanExpected === '' || $cleanProvided === '') {
            return false;
        }

        if (str_starts_with($cleanProvided, self::PROOF_PREFIX)) {
            $expectedProof = self::computeJoinProofFromHash($cleanExpected, $panelFingerprint, $timestamp);

            return hash_equals($expectedProof, $cleanProvided);
        }

        return hash_equals($cleanExpected, hash('sha256', $cleanProvided));
    }

    /** @param array{pair_signing_key: string, cluster_bearer_token: string} $credentials */
    public static function wrapCredentialsWithSecret(
        array $credentials,
        string $rawJoinSecret,
        AppTier $targetTier,
        string $panelFingerprint,
        int $timestamp,
    ): string {
        $joinTokenHash = hash('sha256', trim($rawJoinSecret));
        $key = self::deriveAeadKey($joinTokenHash, $targetTier);
        $aad = self::buildAad($targetTier, $panelFingerprint, $timestamp);
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $innerJson = (string) json_encode($credentials, JSON_THROW_ON_ERROR);
        $ciphertext = openssl_encrypt(
            $innerJson,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            self::TAG_BYTES
        );
        if (!is_string($ciphertext) || strlen($tag) !== self::TAG_BYTES) {
            throw new UnexpectedValueException('Failed to wrap cluster credentials with PQC AES-256-GCM layer.');
        }

        return (string) json_encode([
            'pqc_v' => 1,
            'iv'    => base64_encode($iv),
            'tag'   => base64_encode($tag),
            'ct'    => base64_encode($ciphertext),
        ], JSON_THROW_ON_ERROR);
    }

    /** @return array{signing_key: string, bearer: string} */
    public static function unwrapCredentialsOrLegacy(
        string $unsealedJson,
        string $expectedJoinTokenHash,
        AppTier $localTier,
        string $panelFingerprint,
        int $timestamp,
    ): array {
        if (!json_validate($unsealedJson)) {
            throw new UnexpectedValueException('Failed to unseal cluster credentials envelope.');
        }
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($unsealedJson, true);
        if (array_key_exists('pqc_v', $decoded)) {
            $decoded = self::decryptWrappedEnvelope(
                $decoded,
                $expectedJoinTokenHash,
                $localTier,
                $panelFingerprint,
                $timestamp
            );
        }

        $signingKey = (string) ($decoded['pair_signing_key'] ?? '');
        $bearer = (string) ($decoded['cluster_bearer_token'] ?? '');
        if (strlen($signingKey) < 32 || strlen($bearer) < 24) {
            throw new UnexpectedValueException('Unsealed cluster credentials failed entropy validation.');
        }

        return ['signing_key' => $signingKey, 'bearer' => $bearer];
    }

    /**
     * @param array<string, mixed> $envelope
     * @return array<string, mixed>
     */
    private static function decryptWrappedEnvelope(
        array $envelope,
        string $expectedJoinTokenHash,
        AppTier $localTier,
        string $panelFingerprint,
        int $timestamp,
    ): array {
        $iv = is_string($envelope['iv'] ?? null) ? base64_decode($envelope['iv'], true) : false;
        $tag = is_string($envelope['tag'] ?? null) ? base64_decode($envelope['tag'], true) : false;
        $ct = is_string($envelope['ct'] ?? null) ? base64_decode($envelope['ct'], true) : false;
        if (
            ($envelope['pqc_v'] ?? null) !== 1
            || !is_string($iv)
            || strlen($iv) !== self::IV_BYTES
            || !is_string($tag)
            || strlen($tag) !== self::TAG_BYTES
            || !is_string($ct)
        ) {
            throw new UnexpectedValueException('Malformed PQC cluster credentials inner envelope.');
        }

        $plain = openssl_decrypt(
            $ct,
            self::CIPHER,
            self::deriveAeadKey($expectedJoinTokenHash, $localTier),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            self::buildAad($localTier, $panelFingerprint, $timestamp)
        );
        if (!is_string($plain) || !json_validate($plain)) {
            throw new UnexpectedValueException('PQC cluster credentials AEAD authentication failed.');
        }

        /** @var array<string, mixed> $inner */
        $inner = json_decode($plain, true);

        return $inner;
    }

    private static function deriveAeadKey(string $joinTokenHash, AppTier $tier): string
    {
        return hash_hkdf('sha256', strtolower(trim($joinTokenHash)), 32, self::HKDF_INFO_PREFIX . $tier->value);
    }

    private static function buildAad(AppTier $tier, string $panelFingerprint, int $timestamp): string
    {
        return 'ammonly-join-v1:' . $tier->value . ':' . trim($panelFingerprint) . ':' . $timestamp;
    }
}
