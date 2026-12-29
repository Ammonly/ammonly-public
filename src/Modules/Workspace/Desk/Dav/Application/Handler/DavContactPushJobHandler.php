<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Application\Service\DavAccountResolver;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavContactSyncService;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavQueueDispatcher;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavAccount;

/**
 * Queue Job Handler for Asynchronous DAV Contact Pushing.
 *
 * @package App\Modules\Workspace\Desk\Dav\Application\Handler
 */
final readonly class DavContactPushJobHandler extends AbstractDavPushJobHandler
{
    /**
     * DavContactPushJobHandler constructor.
     *
     * @param DavContactSyncService $contactSync     Contacts CardDAV sync service.
     * @param DavAccountResolver    $accountResolver User account resolver service.
     */
    public function __construct(
        private DavContactSyncService $contactSync,
        DavAccountResolver $accountResolver
    ) {
        parent::__construct($accountResolver);
    }

    /**
     * {@inheritdoc}
     */
    public function supports(): string
    {
        return DavQueueDispatcher::JOB_CONTACT_PUSH;
    }

    /**
     * {@inheritdoc}
     */
    protected function executePush(int $entityId, string $action, DavAccount $account, array $snapshot): void
    {
        $this->contactSync->pushContact($entityId, $action, $account, $snapshot);
    }

    /**
     * {@inheritdoc}
     */
    protected function formatSuccessMessage(int $entityId, string $action): string
    {
        return sprintf('Successfully pushed contact #%d [%s] to CardDAV.', $entityId, $action);
    }
}
