<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for `POST /api/v1/cron/unlock-timeout/{id}`.
 *
 * @package App\Core\Cron\Application\Dto
 */
final readonly class CronUnlockTimeoutDto
{
    public function __construct(
        #[Integer(
            min: 0,
            max: 86_400_000,
            lessThanMinMessage: 'elapsed must be >= 0.',
            greaterThanMaxMessage: 'elapsed exceeds maximum allowed value.'
        )]
        public int $elapsed = 0,
        #[Integer(
            min: 1,
            max: 86_400,
            lessThanMinMessage: 'timeout_seconds must be at least 1.',
            greaterThanMaxMessage: 'timeout_seconds cannot exceed 86400.'
        )]
        public int $timeoutSeconds = 300,
    ) {
    }
}
