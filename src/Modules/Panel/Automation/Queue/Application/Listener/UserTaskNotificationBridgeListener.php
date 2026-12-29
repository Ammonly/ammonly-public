<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Application\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Queue\Application\Service\UserTaskNotificationBridgeService;
use App\Modules\Panel\Automation\Queue\Domain\Event\QueueJobFinishedEvent;

/**
 * Yii3 PSR-14 event listener bridging completed or failed user background tasks into Bell notifications.
 */
final readonly class UserTaskNotificationBridgeListener
{
    public function __construct(
        private UserTaskNotificationBridgeService $notificationBridge,
    ) {
    }

    public function __invoke(QueueJobFinishedEvent $event): void
    {
        $this->notificationBridge->notifyJobFinished($event);
    }
}
