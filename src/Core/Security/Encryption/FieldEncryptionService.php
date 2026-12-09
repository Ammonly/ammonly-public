<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Encryption;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;

/**
 * Enterprise Field-Level Encryption Service (AES-256-GCM / Authenticated Encryption at Rest).
 *
 * Transparently encrypts and decrypts sensitive database field values (PESEL, bank account numbers,
 * credentials, API tokens) before storage and upon retrieval, supporting optional AEAD AAD binding
 * with seamless backward-compatible decryption for pre-AAD database records.
 *
 * @package App\Core\Security\Encryption
 */
final readonly class FieldEncryptionService
{
    private const string CIPHER_ALGO = 'aes-256-gcm';
    private const string ENCRYPTED_PREFIX = 'enc:v1:aes-gcm:';
    private const string HKDF_DOMAIN_INFO = 'ammonly-field-encryption-v1';
    private const int IV_LENGTH = 12;
    private const int TAG_LENGTH = 16;

    /**
     * Encrypts plain text value using authenticated AES-256-GCM encryption.
     *
     * @param string      $plainText Raw sensitive string.
     * @param string|null $customKey Optional 256-bit binary or passphrase encryption key.
     * @param string      $aad       Optional Additional Authenticated Data (e.g. table:record:column).
     * @return string Serialized ciphertext with prefix, IV, tag, and payload.
     */
    public static function encrypt(string $plainText, ?string $customKey = null, string $aad = ''): string
    {
        if ($plainText === '' || self::isEncrypted($plainText)) {
            return $plainText;
        }

        return self::encryptPlaintext($plainText, $customKey, $aad);
    }

    /**
     * Encrypts user-supplied plaintext unconditionally without short-circuiting `enc:v1:` prefixes (`#218`).
     */
    public static function encryptPlaintext(string $plainText, ?string $customKey = null, string $aad = ''): string
    {
        if ($plainText === '') {
            return '';
        }

        $key = self::resolveKey($customKey);
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $cipherRaw = openssl_encrypt(
            $plainText,
            self::CIPHER_ALGO,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            self::TAG_LENGTH
        );

        if ($cipherRaw === false) {
            throw new FieldEncryptionException('Field encryption failed: OpenSSL returned false.');
        }

        return self::ENCRYPTED_PREFIX . base64_encode($iv . $tag . $cipherRaw);
    }

    /**
     * Builds deterministic AEAD Additional Authenticated Data binding a ciphertext to `(moduleId, fieldKey)`.
     */
    public static function buildFieldAad(int $moduleId, string $fieldKey): string
    {
        return 'uitype1030:' . $moduleId . ':' . $fieldKey;
    }

    /**
     * Decrypts encrypted package back into original plain text.
     *
     * When `$aad !== ''` and primary authentication fails, falls back to empty-AAD verification
     * strictly for legacy rows encrypted prior to AAD binding (ciphertexts encrypted with a
     * different non-empty AAD still fail MAC verification).
     *
     * @param string      $cipherPackage Encrypted string package.
     * @param string|null $customKey     Optional encryption key.
     * @param string      $aad           Optional Additional Authenticated Data.
     * @return string Decrypted original string.
     * @throws FieldEncryptionException If integrity verification fails or ciphertext is malformed.
     */
    public static function decrypt(string $cipherPackage, ?string $customKey = null, string $aad = ''): string
    {
        if (!self::isEncrypted($cipherPackage)) {
            return $cipherPackage;
        }

        [$iv, $tag, $cipherData] = self::unpackCipherPackage($cipherPackage);
        foreach (self::resolveCandidateDecryptionKeys($customKey) as $key) {
            $decrypted = self::decryptWithAadOrLegacyFallback($cipherData, $key, $iv, $tag, $aad);
            if ($decrypted !== false) {
                return $decrypted;
            }
        }

        throw new FieldEncryptionException('Field decryption failed: MAC verification or key mismatch.');
    }

    /**
     * Checks whether a given string is already an encrypted field package.
     */
    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::ENCRYPTED_PREFIX);
    }

    /**
     * Masks sensitive string for public DataGrid display (e.g. •••••••1234).
     */
    public static function mask(
        string $value,
        int $visibleTail = 4,
        ?string $customKey = null,
        string $aad = ''
    ): string {
        $plain = self::isEncrypted($value) ? self::decrypt($value, $customKey, $aad) : $value;
        $len = mb_strlen($plain, 'UTF-8');
        if ($visibleTail <= 0 || $len <= $visibleTail) {
            return str_repeat('•', max(4, $len));
        }

        $maskedPart = str_repeat('•', max(4, $len - $visibleTail));
        $visiblePart = mb_substr($plain, -$visibleTail, null, 'UTF-8');

        return $maskedPart . $visiblePart;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function unpackCipherPackage(string $cipherPackage): array
    {
        $encodedPayload = substr($cipherPackage, strlen(self::ENCRYPTED_PREFIX));
        $binary = base64_decode($encodedPayload, true);
        $minHeaderLen = self::IV_LENGTH + self::TAG_LENGTH;

        if ($binary === false || strlen($binary) < $minHeaderLen) {
            throw new FieldEncryptionException('Malformed encrypted field payload.');
        }

        return [
            substr($binary, 0, self::IV_LENGTH),
            substr($binary, self::IV_LENGTH, self::TAG_LENGTH),
            substr($binary, $minHeaderLen),
        ];
    }

    private static function decryptWithAadOrLegacyFallback(
        string $cipherData,
        string $key,
        string $iv,
        string $tag,
        string $aad
    ): string|false {
        $decrypted = openssl_decrypt(
            $cipherData,
            self::CIPHER_ALGO,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad
        );

        if ($decrypted === false && $aad !== '') {
            return openssl_decrypt(
                $cipherData,
                self::CIPHER_ALGO,
                $key,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                ''
            );
        }

        return $decrypted;
    }

    private static function resolveKey(?string $customKey): string
    {
        return AppSecretKeyResolver::resolveDomainBinaryKey(
            domainInfo: self::HKDF_DOMAIN_INFO,
            dedicatedEnvKeys: ['AMMONLY_FIELD_ENCRYPTION_KEY'],
            explicitKey: $customKey,
            missingErrorMessage: 'Field encryption key is not configured and config/settings/security.php is missing.'
        );
    }

    /**
     * Resolves active key followed by HKDF-derived previous master keys for zero-downtime key rotation.
     *
     * @return list<string>
     */
    private static function resolveCandidateDecryptionKeys(?string $customKey): array
    {
        $keys = [self::resolveKey($customKey)];
        if ($customKey !== null && trim($customKey) !== '') {
            return $keys;
        }

        foreach (AppSecretKeyResolver::resolvePreviousKeys() as $previousMasterKey) {
            $trimmed = trim($previousMasterKey);
            if ($trimmed !== '') {
                $keys[] = hash_hkdf('sha256', $trimmed, 32, self::HKDF_DOMAIN_INFO);
            }
        }

        return $keys;
    }
}
