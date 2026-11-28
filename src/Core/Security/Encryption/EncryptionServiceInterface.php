<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Encryption;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enterprise Application Encryption Service Contract.
 *
 * Provides authenticated symmetric encryption and decryption for sensitive data,
 * such as SMTP credentials, third-party API secrets, and access tokens.
 *
 * @package App\Core\Security\Encryption
 */
interface EncryptionServiceInterface
{
    /**
     * Encrypts plaintext string using authenticated encryption (AES-256-GCM).
     *
     * @param string $plaintext Raw secret text to encrypt.
     * @return string Encrypted payload formatted as versioned serialized string.
     */
    public function encrypt(string $plaintext): string;

    /**
     * Decrypts encrypted payload back to original plaintext string.
     *
     * @param string $payload Serialized encrypted payload.
     * @return string Original plaintext secret.
     */
    public function decrypt(string $payload): string;

    /**
     * Checks if given string is an encrypted payload format.
     *
     * @param string $value String to test.
     * @return bool True if formatted as encrypted payload.
     */
    public function isEncrypted(string $value): bool;

    /**
     * Re-encrypts payload using active key version if payload was encrypted with an older key.
     *
     * @param string $payload Serialized encrypted payload.
     * @return string Re-encrypted payload with current active key.
     */
    public function reEncrypt(string $payload): string;
}
