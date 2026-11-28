<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for Multi-Factor Authentication (MFA) TOTP Engine.
 *
 * Implements RFC 6238 / RFC 4226 TOTP standards, multi-device key management,
 * anti-replay protection, and cryptographic single-use recovery codes.
 *
 * @package App\Core\Security\Mfa
 */
interface MfaTotpServiceInterface
{
    /**
     * Generates a cryptographically secure Base32-encoded secret key.
     *
     * @param int $byteLength Secret entropy in bytes (default 20 bytes = 160 bits).
     * @return string Base32-encoded secret.
     */
    public function generateSecret(int $byteLength = 20): string;

    /**
     * Computes the TOTP code for a given secret and authoritative timestamp.
     *
     * @param string $secret Base32-encoded secret.
     * @param int|null $timestamp Optional timestamp (defaults to adjusted NTP time).
     * @param int $digits Number of output digits (default 6).
     * @param int $period Time step in seconds (default 30).
     * @param string $algorithm Hash algorithm: sha1, sha256 or sha512 (default sha1, case-insensitive).
     * @throws \InvalidArgumentException When the period is not positive or the algorithm is unsupported.
     * @return string Zero-padded TOTP code.
     */
    public function calculateCode(
        string $secret,
        ?int $timestamp = null,
        int $digits = 6,
        int $period = 30,
        string $algorithm = 'sha1'
    ): string;

    /**
     * Verifies TOTP code against secret with anti-replay protection.
     *
     * @param string $code 6-digit user-submitted code.
     * @param string $secret Base32 secret.
     * @param int|null $lastUsedStep Previous verified time step to prevent replay.
     * @param int $window Tolerance steps (+/- window, default 1).
     * @param int $period Time step in seconds (default 30).
     * @param int $digits Expected code digits (default 6).
     * @return int|null Matched time step if valid, null on verification failure.
     */
    public function verifyCode(
        string $code,
        string $secret,
        ?int $lastUsedStep = null,
        int $window = 1,
        int $period = 30,
        string $algorithm = 'sha1',
        int $digits = 6
    ): ?int;

    /**
     * Builds standard otpauth URI for QR code generation and mobile authenticators.
     *
     * @param string $accountName User identifier or email.
     * @param string $secret Base32 secret.
     * @param string $issuer Application or organization name.
     * @param int $digits Digits count.
     * @param int $period Time step in seconds.
     * @param string $algorithm Hash algorithm.
     * @return string Standard otpauth://totp/... URI.
     */
    public function buildOtpAuthUri(
        string $accountName,
        string $secret,
        string $issuer = 'Ammonly',
        int $digits = 6,
        int $period = 30,
        string $algorithm = 'sha1'
    ): string;

    /**
     * Generates a batch of cryptographically secure single-use recovery codes.
     *
     * @param int $count Number of recovery codes to generate (default 8).
     * @return array<int, string> Plaintext recovery codes.
     */
    public function generateRecoveryCodes(int $count = 8): array;

    /**
     * Encrypts plaintext Base32 secret for persistent database storage.
     *
     * @param string $secret Plaintext Base32 secret.
     * @return string Authenticated encrypted string.
     */
    public function encryptSecret(string $secret): string;

    /**
     * Decrypts encrypted Base32 secret from database.
     *
     * @param string $encrypted Encrypted payload.
     * @return string Plaintext Base32 secret.
     */
    public function decryptSecret(string $encrypted): string;
}
