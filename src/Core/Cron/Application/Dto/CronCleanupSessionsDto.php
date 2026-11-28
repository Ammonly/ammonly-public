<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for `POST /api/v1/cron/tasks/cleanup-sessions`.
 *
 * @package App\Core\Cron\Application\Dto
 */
final readonly class CronCleanupSessionsDto
{
    public function __construct(
        #[Integer(
            min: 300,
            max: 2_592_000,
            lessThanMinMessage: 'lifetime_seconds must be at least 300.',
            greaterThanMaxMessage: 'lifetime_seconds cannot exceed 2592000.'
        )]
        public int $lifetimeSeconds = 7200,
    ) {
    }
}
