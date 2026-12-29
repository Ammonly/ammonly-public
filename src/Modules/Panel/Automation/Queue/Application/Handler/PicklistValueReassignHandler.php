<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Panel\Automation\Queue\Domain\Repository\PicklistReassignmentRepositoryInterface;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlPicklistReassignmentRepository;
use DateTimeImmutable;
use PDO;

/**
 * Picklist Value Asynchronous Reassignment and Deletion Handler.
 *
 * Scans all database modules and fields associated with the picklist,
 * atomically updates existing records within the active tier, and deletes the old picklist value.
 *
 * @package App\Modules\Panel\Automation\Queue\Application\Handler
 */
final readonly class PicklistValueReassignHandler implements JobHandlerInterface
{
    public const string JOB_TYPE = 'picklist_value_reassign';

    private PicklistReassignmentRepositoryInterface $reassignmentRepository;

    public function __construct(
        PDO|PicklistReassignmentRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $raw = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $validatedPrefix = SqlIdentifierValidator::assertIdentifier($raw);
        $this->reassignmentRepository = $pdo instanceof PicklistReassignmentRepositoryInterface
            ? $pdo
            : new SqlPicklistReassignmentRepository($pdo, $validatedPrefix);
    }

    /** {@inheritdoc} */
    public function supports(): string
    {
        return self::JOB_TYPE;
    }

    /** {@inheritdoc} */
    public function handle(QueueJob $job, QueueRepositoryInterface $queueRepository): string
    {
        $payload = $job->getPayload();
        if (!$this->isAuthorized($job, $payload)) {
            return 'Access denied for picklist value reassignment.';
        }
        $picklistId = (int) ($payload['picklist_id'] ?? 0);
        $oldValueId = (int) ($payload['old_value_id'] ?? 0);
        $newValueId = isset($payload['new_value_id']) ? (int) $payload['new_value_id'] : null;
        $oldValCode = isset($payload['old_value_code']) ? (string) $payload['old_value_code'] : null;
        $newValCode = isset($payload['new_value_code']) ? (string) $payload['new_value_code'] : null;

        $targetFields = $this->reassignmentRepository->findReferencingFields($picklistId);
        $totalFields = count($targetFields);
        $progressTotal = max(1, $totalFields);
        $queueRepository->updateProgress($job->getId(), 0, $progressTotal, new DateTimeImmutable());

        $totalUpdatedRows = $this->reassignmentRepository->reassignAndDeleteAtomically(
            $targetFields,
            $oldValueId,
            $newValueId,
            $oldValCode,
            $newValCode,
            static function (int $processedCount) use ($queueRepository, $job, $progressTotal): void {
                $queueRepository->updateProgress(
                    $job->getId(),
                    $processedCount,
                    $progressTotal,
                    new DateTimeImmutable()
                );
            }
        );

        return sprintf(
            'Reassigned %d records across %d tables and deleted picklist value #%d.',
            $totalUpdatedRows,
            $totalFields,
            $oldValueId
        );
    }

    /** @param array<string, mixed> $payload */
    private function isAuthorized(QueueJob $job, array $payload): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }
        $ctx = $payload['permission_context'] ?? null;
        if (!$ctx instanceof PermissionContext) {
            $actorId = (int) ($payload['actor_user_id'] ?? $payload['user_id'] ?? $job->createdBy);
            if ($actorId <= 0) {
                return false;
            }
            $ctx = new PermissionContext($actorId, '127.0.0.1', false, true);
        }

        return $this->permissionGuard->canAction($ctx, 'edit', 'picklists');
    }
}
