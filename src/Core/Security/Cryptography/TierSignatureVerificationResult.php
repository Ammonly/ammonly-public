<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Result object for cryptographic request signature verification.
 *
 * @package App\Core\Security\Cryptography
 */
final readonly class TierSignatureVerificationResult
{
    private function __construct(
        public bool $isValid,
        public string $status,
        public string $errorMessage = '',
        public int $httpStatus = 200
    ) {
    }

    public static function valid(): self
    {
        return new self(true, 'VALID', '', 200);
    }

    public static function missingHeaders(string $message): self
    {
        return new self(false, 'MISSING_HEADERS', $message, 400);
    }

    public static function expired(string $message): self
    {
        return new self(false, 'TIMESTAMP_EXPIRED', $message, 401);
    }

    public static function futureTimestamp(string $message): self
    {
        return new self(false, 'TIMESTAMP_FUTURE', $message, 401);
    }

    public static function duplicateNonce(string $message): self
    {
        return new self(false, 'DUPLICATE_NONCE', $message, 409);
    }

    public static function invalidSignature(string $message): self
    {
        return new self(false, 'INVALID_SIGNATURE', $message, 401);
    }
}
