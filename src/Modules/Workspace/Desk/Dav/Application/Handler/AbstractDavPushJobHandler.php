<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Queue\Application\Handler\JobHandlerInterface;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavAccountResolver;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavAccount;
use DateTimeImmutable;

/**
 * Base abstract queue job handler for DAV synchronization push jobs.
 *
 * @package App\Modules\Workspace\Desk\Dav\Application\Handler
 */
abstract readonly class AbstractDavPushJobHandler implements JobHandlerInterface
{
    /**
     * AbstractDavPushJobHandler constructor.
     *
     * @param DavAccountResolver $accountResolver User DAV account resolver.
     */
    public function __construct(
        protected DavAccountResolver $accountResolver
    ) {
    }

    /**
     * Executes the synchronized entity push to the remote DAV server.
     *
     * @param int                  $entityId Entity identifier.
     * @param string               $action   Sync action ('create', 'update', 'delete').
     * @param DavAccount           $account  Configured user DAV account.
     * @param array<string, mixed> $snapshot Entity snapshot data.
     */
    abstract protected function executePush(
        int $entityId,
        string $action,
        DavAccount $account,
        array $snapshot
    ): void;

    /**
     * Formats the queue job completion report string.
     *
     * @param int    $entityId Entity identifier.
     * @param string $action   Executed action.
     * @return string Report string.
     */
    abstract protected function formatSuccessMessage(int $entityId, string $action): string;

    /**
     * {@inheritdoc}
     */
    public function handle(QueueJob $job, QueueRepositoryInterface $queueRepository): string
    {
        $payload = $job->payload;
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId <= 0) {
            return 'Missing DAV target user ID. Skipped.';
        }
        $account = $this->accountResolver->resolveByUserId($userId);

        if ($account === null) {
            return 'No DAV account configured for user. Skipped.';
        }

        $entityId = (int) ($payload['entity_id'] ?? 0);
        $action = (string) ($payload['action'] ?? 'update');
        $snapshot = is_array($payload['snapshot'] ?? null) ? $payload['snapshot'] : [];

        $this->executePush($entityId, $action, $account, $snapshot);
        $queueRepository->updateProgress($job->id, 1, 1, new DateTimeImmutable());

        return $this->formatSuccessMessage($entityId, $action);
    }
}
