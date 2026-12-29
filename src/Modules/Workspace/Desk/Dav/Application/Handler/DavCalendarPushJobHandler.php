<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Application\Service\DavAccountResolver;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavCalendarSyncService;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavQueueDispatcher;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavAccount;

/**
 * Queue Job Handler for Asynchronous DAV Calendar Event Pushing.
 *
 * @package App\Modules\Workspace\Desk\Dav\Application\Handler
 */
final readonly class DavCalendarPushJobHandler extends AbstractDavPushJobHandler
{
    /**
     * DavCalendarPushJobHandler constructor.
     *
     * @param DavCalendarSyncService $calendarSync    Calendar DAV sync service.
     * @param DavAccountResolver     $accountResolver User account resolver service.
     */
    public function __construct(
        private DavCalendarSyncService $calendarSync,
        DavAccountResolver $accountResolver
    ) {
        parent::__construct($accountResolver);
    }

    /**
     * {@inheritdoc}
     */
    public function supports(): string
    {
        return DavQueueDispatcher::JOB_CALENDAR_PUSH;
    }

    /**
     * {@inheritdoc}
     */
    protected function executePush(int $entityId, string $action, DavAccount $account, array $snapshot): void
    {
        $this->calendarSync->pushEvent($entityId, $action, $account, $snapshot);
    }

    /**
     * {@inheritdoc}
     */
    protected function formatSuccessMessage(int $entityId, string $action): string
    {
        return sprintf('Successfully pushed calendar event #%d [%s] to CalDAV.', $entityId, $action);
    }
}
