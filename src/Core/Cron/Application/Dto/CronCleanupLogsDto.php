<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for `POST /api/v1/cron/tasks/cleanup-logs`.
 *
 * @package App\Core\Cron\Application\Dto
 */
final readonly class CronCleanupLogsDto
{
    public function __construct(
        #[Integer(
            min: 1,
            max: 36_500,
            lessThanMinMessage: 'retention_days must be at least 1.',
            greaterThanMaxMessage: 'retention_days cannot exceed 36500.'
        )]
        public int $retentionDays = 30,
    ) {
    }
}
