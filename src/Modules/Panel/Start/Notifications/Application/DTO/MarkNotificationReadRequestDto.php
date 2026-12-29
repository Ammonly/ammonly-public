<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Start\Notifications\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated Yii3 Hydrator/Validator DTO for marking a single user Bell notification as read.
 */
final readonly class MarkNotificationReadRequestDto
{
    public function __construct(
        #[Required]
        #[Integer(min: 1)]
        public int|string $notificationId = 0,
    ) {
    }

    public function resolvedNotificationId(): int
    {
        return is_numeric($this->notificationId) ? (int) $this->notificationId : 0;
    }
}
