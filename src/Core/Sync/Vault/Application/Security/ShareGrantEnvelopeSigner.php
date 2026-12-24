<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;

/**
 * Stateless Edge Envelope Signer & Password AEAD Protector (`AMMONLY-SHARE-v1`).
 *
 * Allows `On-Demand` tiers to verify share-link authenticity, expiry, kind, and password-requirement
 * flags at the HTTP edge with `0` database/outbox amplification for forged or expired URLs, and
 * encrypts user-submitted unlock passwords with AES-256-GCM (AAD-bound to `selector:leaseUuid`)
 * before queuing `ephemeral_hydration_request` in `{prefix}core_sync_outbox`.
 *
 * @package App\Core\Sync\Vault\Application\Security
 */
final readonly class ShareGrantEnvelopeSigner
{
    public const string VERSION_PREFIX = 's1';
    public const array ALLOWED_GRANT_KINDS = [
        'quote_sign',
        'document_access',
        'shared_form',
        'order_tracking',
        'newsletter_manage',
        'newsletter_confirm',
        'inquiry_thread',
    ];
    private const string HKDF_SIGN_DOMAIN = 'ammonly-vault-share-grant-sign-v1';
    private const string HKDF_ENC_DOMAIN = 'ammonly-vault-share-grant-pw-aead-v1';
    private const string AEAD_CIPHER = 'aes-256-gcm';

    private string $signingKey;
    private string $binaryAeadKey;

    public function __construct(
        ?string $explicitSecret = null,
    ) {
        $this->signingKey = AppSecretKeyResolver::resolveDomainSigningKey(
            self::HKDF_SIGN_DOMAIN,
            ['VAULT_SHARE_GRANT_SECRET'],
            $explicitSecret
        );
        $this->binaryAeadKey = AppSecretKeyResolver::resolveDomainBinaryKey(
            self::HKDF_ENC_DOMAIN,
            ['VAULT_SHARE_GRANT_SECRET'],
            $explicitSecret
        );
    }

    /**
     * Generates a fresh `(grantSelector, rawTokenVerifier, verifierSha256Hash)` triple.
     *
     * @return array{selector: string, verifier: string, verifier_hash: string}
     */
    public static function generateGrantCredentials(): array
    {
        $selector = self::base64UrlEncode(random_bytes(12));
        $verifier = self::base64UrlEncode(random_bytes(24));

        return [
            'selector'      => $selector,
            'verifier'      => $verifier,
            'verifier_hash' => hash('sha256', $verifier),
        ];
    }

    /**
     * Creates a URL-safe signed `AMMONLY-SHARE-v1` token containing zero PII.
     */
    public function signEnvelope(
        string $grantSelector,
        string $rawVerifier,
        int $expiresAtUnix,
        string $grantKind,
        bool $requiresPassword = false,
    ): string {
        $cleanSelector = trim($grantSelector);
        $cleanVerifier = trim($rawVerifier);
        $cleanKind = in_array($grantKind, self::ALLOWED_GRANT_KINDS, true) ? $grantKind : 'document_access';
        $pwFlag = $requiresPassword ? '1' : '0';
        $body = implode('.', [
            self::VERSION_PREFIX,
            $cleanSelector,
            $cleanVerifier,
            (string) $expiresAtUnix,
            $cleanKind,
            $pwFlag,
        ]);
        $mac = hash_hmac('sha256', $body, $this->signingKey, true);

        return $body . '.' . self::base64UrlEncode($mac);
    }

    /**
     * Verifies an incoming URL envelope at the `On-Demand` edge without database or outbox queries.
     *
     * @return array{
     *     selector: string,
     *     verifier: string,
     *     expires_at_unix: int,
     *     grant_kind: string,
     *     requires_password: bool
     * }|null
     */
    public function verifyEnvelope(string $envelope, ?int $nowUnix = null): ?array
    {
        $parts = explode('.', trim($envelope));
        if (count($parts) !== 7 || $parts[0] !== self::VERSION_PREFIX) {
            return null;
        }
        [$ver, $selector, $verifier, $expRaw, $kind, $pwRaw, $sigB64] = $parts;
        $syntaxValid = preg_match('/^[A-Za-z0-9_-]{8,32}$/', $selector) === 1
            && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $verifier) === 1
            && ctype_digit($expRaw)
            && in_array($kind, self::ALLOWED_GRANT_KINDS, true)
            && in_array($pwRaw, ['0', '1'], true);
        if (!$syntaxValid) {
            return null;
        }

        $body = implode('.', [$ver, $selector, $verifier, $expRaw, $kind, $pwRaw]);
        $expectedSig = self::base64UrlEncode(hash_hmac('sha256', $body, $this->signingKey, true));
        $expUnix = (int) $expRaw;
        $now = $nowUnix ?? time();

        return (hash_equals($expectedSig, $sigB64) && $expUnix > $now)
            ? [
                'selector'          => $selector,
                'verifier'          => $verifier,
                'expires_at_unix'   => $expUnix,
                'grant_kind'        => $kind,
                'requires_password' => $pwRaw === '1',
            ]
            : null;
    }

    /**
     * Encrypts a user-submitted grant unlock password using AES-256-GCM bound to `(selector, leaseUuid)`.
     */
    public function encryptPasswordEnvelope(string $plainPassword, string $grantSelector, string $leaseUuid): string
    {
        $iv = random_bytes(12);
        $aad = 'AMMONLY-SHARE-PW-v1|' . trim($grantSelector) . '|' . strtolower(trim($leaseUuid));
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plainPassword,
            self::AEAD_CIPHER,
            $this->binaryAeadKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            16
        );

        return is_string($ciphertext)
            ? self::base64UrlEncode($iv) . '.' . self::base64UrlEncode($tag) . '.' . self::base64UrlEncode($ciphertext)
            : '';
    }

    /**
     * Decrypts and authenticates a grant unlock password envelope bound to `(selector, leaseUuid)`.
     */
    public function decryptPasswordEnvelope(string $envelope, string $grantSelector, string $leaseUuid): ?string
    {
        $parts = explode('.', trim($envelope));
        if (count($parts) !== 3) {
            return null;
        }
        $iv = self::base64UrlDecode($parts[0]);
        $tag = self::base64UrlDecode($parts[1]);
        $ct = self::base64UrlDecode($parts[2]);
        if ($iv === null || strlen($iv) !== 12 || $tag === null || strlen($tag) !== 16 || $ct === null) {
            return null;
        }

        $aad = 'AMMONLY-SHARE-PW-v1|' . trim($grantSelector) . '|' . strtolower(trim($leaseUuid));
        $plain = openssl_decrypt($ct, self::AEAD_CIPHER, $this->binaryAeadKey, OPENSSL_RAW_DATA, $iv, $tag, $aad);

        return is_string($plain) ? $plain : null;
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): ?string
    {
        $clean = trim($encoded);
        if ($clean === '' || preg_match('/^[A-Za-z0-9_-]+$/', $clean) !== 1) {
            return null;
        }
        $padded = str_pad(strtr($clean, '-_', '+/'), (int) (ceil(strlen($clean) / 4) * 4), '=');
        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
    }
}
