<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use App\Core\Time\Infrastructure\Service\NtpTimeSyncService;
use InvalidArgumentException;
use Random\RandomException;

/**
 * Enterprise Multi-Factor Authentication TOTP Engine.
 *
 * Implements RFC 6238 and NIST SP 800-63B standards with authoritative NTP time sync,
 * anti-replay protection, Base32 encoding, and AEAD-encrypted secret persistence.
 *
 * @package App\Core\Security\Mfa
 */
final readonly class MfaTotpService implements MfaTotpServiceInterface
{
    /** @var string Standard Base32 alphabet (RFC 4648). */
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** @var list<string> HMAC algorithms permitted by RFC 6238 (digests of at least 20 bytes). */
    private const SUPPORTED_ALGORITHMS = ['sha1', 'sha256', 'sha512'];

    /** @var int Minimum decoded secret byte length (RFC 4226 §4 mandates >= 80 bits / 10 bytes). */
    private const int MIN_SECRET_BYTES = 10;

    /** @var EncryptionServiceInterface Encryption service for secret keys. */
    private EncryptionServiceInterface $encryptionService;

    /** @var NtpTimeSyncServiceInterface NTP time synchronization service. */
    private NtpTimeSyncServiceInterface $timeService;

    /**
     * MfaTotpService constructor.
     *
     * @param EncryptionServiceInterface|null $encryptionService Optional encryption service.
     * @param NtpTimeSyncServiceInterface|null $timeService Optional NTP time sync service.
     */
    public function __construct(
        ?EncryptionServiceInterface $encryptionService = null,
        ?NtpTimeSyncServiceInterface $timeService = null
    ) {
        $this->encryptionService = $encryptionService ?? new AesGcmEncryptionService();
        $this->timeService = $timeService ?? new NtpTimeSyncService();
    }

    /** {@inheritdoc} */
    public function generateSecret(int $byteLength = 20): string
    {
        if ($byteLength < 16) {
            throw new InvalidArgumentException('TOTP secret length must be at least 16 bytes for security.');
        }

        try {
            $randomBytes = random_bytes($byteLength);
        } catch (RandomException $e) {
            throw new InvalidArgumentException('Cryptographically secure RNG failed: ' . $e->getMessage(), 0, $e);
        }

        return $this->base32Encode($randomBytes);
    }

    /** {@inheritdoc} */
    public function calculateCode(
        string $secret,
        ?int $timestamp = null,
        int $digits = 6,
        int $period = 30,
        string $algorithm = 'sha1'
    ): string {
        $this->assertSupportedParameters($period, $algorithm);
        $cleanSecret = $this->sanitizeSecret($secret);
        $secretBytes = $this->base32Decode($cleanSecret);
        if (strlen($secretBytes) < self::MIN_SECRET_BYTES) {
            throw new InvalidArgumentException(
                'TOTP secret must decode to at least ' . self::MIN_SECRET_BYTES . ' bytes.'
            );
        }
        $time = $timestamp ?? $this->timeService->getAdjustedTimestamp();
        $step = intdiv($time, $period);

        return $this->calculateStepCode($secretBytes, $step, $digits, strtolower($algorithm));
    }

    /** {@inheritdoc} */
    public function verifyCode(
        string $code,
        string $secret,
        ?int $lastUsedStep = null,
        int $window = 1,
        int $period = 30,
        string $algorithm = 'sha1',
        int $digits = 6
    ): ?int {
        $cleanCode = preg_replace('/\s+/', '', $code) ?? '';
        $lowerAlgorithm = strtolower($algorithm);
        $secretBytes = $this->isValidVerificationInput($cleanCode, $digits, $period, $lowerAlgorithm)
            ? $this->tryDecodeValidSecret($secret)
            : null;
        if ($secretBytes === null) {
            return null;
        }

        $now = $this->timeService->getAdjustedTimestamp();
        $currentStep = intdiv($now, $period);

        for ($offset = -$window; $offset <= $window; $offset++) {
            $targetStep = $currentStep + $offset;
            if ($lastUsedStep !== null && $targetStep <= $lastUsedStep) {
                continue;
            }

            $expectedCode = $this->calculateStepCode($secretBytes, $targetStep, $digits, $lowerAlgorithm);
            if (hash_equals($expectedCode, $cleanCode)) {
                return $targetStep;
            }
        }

        return null;
    }

    private function tryDecodeValidSecret(string $secret): ?string
    {
        $cleanSecret = $this->sanitizeSecret($secret);
        try {
            $secretBytes = $this->base32Decode($cleanSecret);
        } catch (InvalidArgumentException) {
            return null;
        }

        return strlen($secretBytes) >= self::MIN_SECRET_BYTES ? $secretBytes : null;
    }

    private function isValidVerificationInput(
        string $cleanCode,
        int $digits,
        int $period,
        string $lowerAlgorithm
    ): bool {
        return $cleanCode !== ''
            && ctype_digit($cleanCode)
            && strlen($cleanCode) === $digits
            && $digits >= 6
            && $digits <= 8
            && $period >= 1
            && in_array($lowerAlgorithm, self::SUPPORTED_ALGORITHMS, true);
    }

    /** {@inheritdoc} */
    public function buildOtpAuthUri(
        string $accountName,
        string $secret,
        string $issuer = 'Ammonly',
        int $digits = 6,
        int $period = 30,
        string $algorithm = 'sha1'
    ): string {
        $encodedLabel = rawurlencode($issuer . ':' . $accountName);
        $cleanSecret = $this->sanitizeSecret($secret);

        $params = [
            'secret'    => $cleanSecret,
            'issuer'    => $issuer,
            'algorithm' => strtoupper($algorithm),
            'digits'    => (string) $digits,
            'period'    => (string) $period,
        ];

        return 'otpauth://totp/' . $encodedLabel . '?' . http_build_query($params);
    }

    /** {@inheritdoc} */
    public function generateRecoveryCodes(int $count = 8): array
    {
        $rawHexLen = \App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver::getInt(
            'auth.mfa_recovery_code_hex_length', null, null, 32
        );
        $hexLen = max(16, min(32, $rawHexLen));
        if ($hexLen % 2 !== 0) {
            $hexLen++;
        }
        $byteLen = intdiv($hexLen, 2);
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $raw = strtoupper(bin2hex(random_bytes($byteLen)));
            $codes[] = implode('-', str_split($raw, 4));
        }

        return $codes;
    }

    /** {@inheritdoc} */
    public function encryptSecret(string $secret): string
    {
        return $this->encryptionService->encrypt($this->sanitizeSecret($secret));
    }

    /** {@inheritdoc} */
    public function decryptSecret(string $encrypted): string
    {
        return $this->encryptionService->decrypt($encrypted);
    }

    /**
     * Rejects TOTP parameters outside RFC 6238 (non-positive period, unsupported HMAC algorithm).
     *
     * @throws InvalidArgumentException When the period or algorithm is not supported.
     */
    private function assertSupportedParameters(int $period, string $algorithm): void
    {
        if ($period < 1) {
            throw new InvalidArgumentException('TOTP period must be a positive number of seconds.');
        }
        if (!in_array(strtolower($algorithm), self::SUPPORTED_ALGORITHMS, true)) {
            throw new InvalidArgumentException("Unsupported TOTP algorithm '{$algorithm}'.");
        }
    }

    /**
     * Calculates TOTP code for single time step via HMAC and dynamic truncation (RFC 4226).
     *
     * @param string $secretBytes Raw binary secret key.
     * @param int $step Discrete time step.
     * @param int $digits Output digits count.
     * @param string $algorithm Hash algorithm.
     * @return string Formatted TOTP code.
     */
    private function calculateStepCode(string $secretBytes, int $step, int $digits, string $algorithm): string
    {
        $packedStep = pack('J', $step);
        $hash = hash_hmac($algorithm, $packedStep, $secretBytes, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;

        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        $modulo = 10 ** $digits;
        $code = $binary % $modulo;

        return str_pad((string) $code, $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Sanitizes Base32 secret string.
     *
     * @param string $secret Raw secret.
     * @return string Normalized uppercase Base32 secret without spaces or padding.
     */
    private function sanitizeSecret(string $secret): string
    {
        $upper = strtoupper(trim($secret));
        return str_replace([' ', '-', '='], '', $upper);
    }

    /**
     * Encodes binary data into Base32 string (RFC 4648).
     *
     * @param string $data Binary string.
     * @return string Base32 encoded string.
     */
    private function base32Encode(string $data): string
    {
        if ($data === '') {
            return '';
        }

        $alphabet = self::BASE32_ALPHABET;
        $output = '';
        $buffer = 0;
        $bitsLeft = 0;

        $length = strlen($data);
        for ($i = 0; $i < $length; $i++) {
            $buffer = ($buffer << 8) | ord($data[$i]);
            $bitsLeft += 8;
            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $output .= $alphabet[($buffer >> $bitsLeft) & 0x1F];
            }
        }

        if ($bitsLeft > 0) {
            $output .= $alphabet[($buffer << (5 - $bitsLeft)) & 0x1F];
        }

        return $output;
    }

    /**
     * Decodes Base32 string into binary data (RFC 4648).
     *
     * @param string $base32 Base32 string.
     * @return string Binary string.
     * @throws InvalidArgumentException On invalid Base32 characters.
     */
    private function base32Decode(string $base32): string
    {
        $clean = strtoupper(str_replace([' ', '-', '='], '', $base32));
        if ($clean === '') {
            return '';
        }

        $alphabet = self::BASE32_ALPHABET;
        $lookup = [];
        for ($i = 0; $i < 32; $i++) {
            $lookup[$alphabet[$i]] = $i;
        }

        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        $length = strlen($clean);
        for ($i = 0; $i < $length; $i++) {
            $char = $clean[$i];
            if (!isset($lookup[$char])) {
                throw new InvalidArgumentException("Invalid Base32 character encountered: '{$char}'");
            }

            $buffer = ($buffer << 5) | $lookup[$char];
            $bitsLeft += 5;

            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }
}
