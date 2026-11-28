<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /api/v1/cron/unlock/{id}`.
 *
 * @package App\Core\Cron\Application\Dto
 */
final readonly class CronUnlockDto
{
    public function __construct(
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
            lessThanMinMessage: 'Duration must be >= 0 ms.',
            greaterThanMaxMessage: 'Duration cannot exceed 86400000 ms.'
        )]
        public int $durationMs = 0,
        #[Regex(
            pattern: '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            message: 'next_run_at must match Y-m-d H:i:s format.',
            skipOnEmpty: true
        )]
        public ?string $nextRunAt = null,
    ) {
    }
}
