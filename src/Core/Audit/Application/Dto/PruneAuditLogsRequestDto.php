<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for `POST /api/v1/audit/prune`.
 *
 * Enforces safe NIST AU-4 retention window boundaries (7..3650 days) to prevent
 * destructive 1-day forensic trail erasure and integer overflow in cutoff calculations.
 *
 * @package App\Core\Audit\Application\Dto
 */
final readonly class PruneAuditLogsRequestDto
{
    public const int MIN_RETENTION_DAYS = 7;
    public const int MAX_RETENTION_DAYS = 3650;

    public function __construct(
        #[Number(
            min: self::MIN_RETENTION_DAYS,
            max: self::MAX_RETENTION_DAYS,
            lessThanMinMessage: 'audit_retention_days must be at least 7.',
            greaterThanMaxMessage: 'audit_retention_days cannot exceed 3650.'
        )]
        public int $auditRetentionDays = 180,
        #[Number(
            min: self::MIN_RETENTION_DAYS,
            max: self::MAX_RETENTION_DAYS,
            lessThanMinMessage: 'security_retention_days must be at least 7.',
            greaterThanMaxMessage: 'security_retention_days cannot exceed 3650.'
        )]
        public int $securityRetentionDays = 365,
        #[Number(
            min: self::MIN_RETENTION_DAYS,
            max: self::MAX_RETENTION_DAYS,
            lessThanMinMessage: 'auth_retention_days must be at least 7.',
            greaterThanMaxMessage: 'auth_retention_days cannot exceed 3650.'
        )]
        public int $authRetentionDays = 90,
    ) {
    }
}
