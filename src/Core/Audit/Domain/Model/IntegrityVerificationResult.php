<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Audit Trail Cryptographic Integrity Verification Result.
 *
 * Represents the outcome of verifying hash chaining across audit log tables (NIST SP 800-53 AU-9).
 *
 * @package App\Core\Audit\Domain\Model
 */
final readonly class IntegrityVerificationResult
{
    /**
     * IntegrityVerificationResult constructor.
     *
     * @param bool                  $isValid        Whether the entire audit chain is valid and untampered.
     * @param string                $table          Audit table analyzed.
     * @param int                   $verifiedCount  Number of records successfully validated.
     * @param array<int, string>    $violations     List of detected corruption or tampering descriptions.
     * @param string|null           $latestHash     Cryptographic hash of the latest verified record.
     */
    public function __construct(
        public bool   $isValid,
        public string $table,
        public int    $verifiedCount,
        public array  $violations = [],
        public ?string $latestHash = null,
    ) {
    }

    /**
     * Converts verification result into an associative array for API presentation.
     *
     * @return array<string, mixed> Structured report.
     */
    public function toArray(): array
    {
        return [
            'is_valid'       => $this->isValid,
            'table'          => $this->table,
            'verified_count' => $this->verifiedCount,
            'violations'     => $this->violations,
            'latest_hash'    => $this->latestHash,
        ];
    }
}
