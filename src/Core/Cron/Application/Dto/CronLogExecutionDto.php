<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `POST /api/v1/cron/log`.
 *
 * @package App\Core\Cron\Application\Dto
 */
final readonly class CronLogExecutionDto
{
    public function __construct(
        #[Integer(min: 1, max: 2_147_483_647, lessThanMinMessage: 'job_id must be a positive integer.')]
        public int $jobId = 0,
        #[Integer(
            min: 0,
            max: 1,
            lessThanMinMessage: 'Status must be 0 or 1.',
            greaterThanMaxMessage: 'Status must be 0 or 1.'
        )]
        public int $status = 0,
        #[Integer(
            min: 0,
            max: 86_400_000,
            lessThanMinMessage: 'duration_ms must be >= 0.',
            greaterThanMaxMessage: 'duration_ms cannot exceed 86400000.'
        )]
        public int $durationMs = 0,
        #[Integer(
            min: 0,
            max: 10_737_418_240,
            lessThanMinMessage: 'memory_peak_bytes must be >= 0.',
            greaterThanMaxMessage: 'memory_peak_bytes exceeds maximum allowed value.'
        )]
        public int $memoryPeakBytes = 0,
        #[Length(
            max: 65_535,
            greaterThanMaxMessage: 'output_log cannot exceed 65535 characters.',
            skipOnEmpty: true
        )]
        public ?string $outputLog = null,
        #[Length(
            max: 65_535,
            greaterThanMaxMessage: 'error_message cannot exceed 65535 characters.',
            skipOnEmpty: true
        )]
        public ?string $errorMessage = null,
    ) {
    }
}
