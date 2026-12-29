<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Structure\Domain\Model\StructureNode;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureMembershipRepositoryInterface;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureReassignmentRepositoryInterface;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureRepositoryInterface;
use App\Modules\Panel\Identity\Structure\Infrastructure\Repository\SqlStructureReassignmentRepository;
use InvalidArgumentException;
use PDO;

/**
 * Structure Reassignment Application Service.
 *
 * Implements Rule 2 Reassign Flow: prevents deletion of structure nodes or users with
 * active dependencies and handles atomic reassignment of records, memberships, and subtrees.
 *
 * @package App\Modules\Panel\Identity\Structure\Application\Service
 */
final readonly class StructureReassignmentService implements StructureReassignmentServiceInterface
{
    private string $tablePrefix;
    private StructureReassignmentRepositoryInterface $reassignmentRepo;

    public function __construct(
        PDO|StructureReassignmentRepositoryInterface $pdo,
        private StructureRepositoryInterface $structureRepo,
        private StructureMembershipRepositoryInterface $membershipRepo,
        ?string $tablePrefix = null,
        ?StructureReassignmentRepositoryInterface $reassignmentRepo = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (AppTier::tryFromPrefix($resolved) === null) {
            throw new InvalidArgumentException("Invalid tier prefix: {$resolved}");
        }
        $this->tablePrefix = $resolved;
        $this->reassignmentRepo = $reassignmentRepo
            ?? self::resolveReassignmentRepository($pdo, $tablePrefix, $this->tablePrefix);
    }

    private static function resolveReassignmentRepository(
        PDO|StructureReassignmentRepositoryInterface $source,
        ?string $explicitPrefix,
        string $resolvedPrefix,
    ): StructureReassignmentRepositoryInterface {
        if ($source instanceof StructureReassignmentRepositoryInterface) {
            return $explicitPrefix !== null ? $source->forPrefix($resolvedPrefix) : $source;
        }

        return new SqlStructureReassignmentRepository($source, $resolvedPrefix);
    }

    public function forPrefix(string $prefix): self
    {
        $repo = method_exists($this->structureRepo, 'forPrefix')
            ? $this->structureRepo->forPrefix($prefix)
            : $this->structureRepo;
        $mem = method_exists($this->membershipRepo, 'forPrefix')
            ? $this->membershipRepo->forPrefix($prefix)
            : $this->membershipRepo;
        $mut = $this->reassignmentRepo->forPrefix($prefix);

        return new self($mut, $repo, $mem, $prefix, $mut);
    }

    public function forTier(AppTier $tier): self
    {
        return $this->forPrefix($tier->prefix());
    }

    /**
     * @return array{can_delete: bool, record_count: int, user_count: int, child_count: int}
     */
    public function canDeleteStructure(int $structureId): array
    {
        $records = $this->structureRepo->countAssignedRecords($structureId);
        $users = $this->membershipRepo->countUsersInStructure($structureId);
        $children = $this->structureRepo->countChildNodes($structureId);

        return [
            'can_delete'   => ($records === 0 && $users === 0 && $children === 0),
            'record_count' => $records,
            'user_count'   => $users,
            'child_count'  => $children,
        ];
    }

    public function reassignAndRemoveStructure(int $sourceStructureId, int $targetStructureId): void
    {
        if ($sourceStructureId <= 0 || $targetStructureId <= 0 || $sourceStructureId === $targetStructureId) {
            throw new InvalidArgumentException('Invalid source or target structure node ID for reassignment.');
        }

        $targetNode = $this->structureRepo->findById($targetStructureId);
        if ($targetNode === null) {
            throw new InvalidArgumentException(sprintf('Target structure ID %d does not exist.', $targetStructureId));
        }
        $this->assertNotDescendantTarget($sourceStructureId, $targetNode);

        $this->reassignmentRepo->executeInTransaction(function () use ($sourceStructureId, $targetStructureId): void {
            $this->reassignmentRepo->reparentChildStructures($sourceStructureId, $targetStructureId);

            foreach ($this->membershipRepo->getStructureUserIds($sourceStructureId) as $uid) {
                $this->membershipRepo->assignUser($uid, $targetStructureId);
            }
            $this->membershipRepo->syncStructureUsers($sourceStructureId, []);

            $this->reassignmentRepo->reassignStructureCoOwners($sourceStructureId, $targetStructureId);
            $this->reassignmentRepo->reassignModuleRecordsFromStructure($sourceStructureId, $targetStructureId);
            $this->structureRepo->delete($sourceStructureId);
        });
    }

    /**
     * @return array{can_delete: bool, record_count: int}
     */
    public function canDeleteUser(int $userId): array
    {
        $records = $this->reassignmentRepo->countUserOwnedRecords($userId);

        return [
            'can_delete'   => ($records === 0),
            'record_count' => $records,
        ];
    }

    /**
     * @param (callable(int): void)|null $onUserDeleted
     */
    public function reassignAndRemoveUser(
        int $sourceUserId,
        int $targetUserId,
        ?callable $onUserDeleted = null,
    ): void {
        if ($sourceUserId <= 0 || $targetUserId <= 0 || $sourceUserId === $targetUserId) {
            throw new InvalidArgumentException('Invalid source or target user ID for reassignment.');
        }

        if (!$this->reassignmentRepo->isTargetUserAvailable($targetUserId)) {
            throw new InvalidArgumentException('Target user for reassignment does not exist or is unavailable.');
        }

        $this->reassignmentRepo->executeInTransaction(function () use ($sourceUserId, $targetUserId): void {
            $this->reassignmentRepo->reassignUserOwnedModuleRecords($sourceUserId, $targetUserId);
            $this->reassignmentRepo->reassignUserCoOwners($sourceUserId, $targetUserId);
            $this->membershipRepo->syncUserStructures($sourceUserId, []);
            $this->reassignmentRepo->markUserDeleted($sourceUserId);
        });

        if ($onUserDeleted !== null) {
            $onUserDeleted($sourceUserId);
        }
    }

    private function assertNotDescendantTarget(int $sourceStructureId, StructureNode $targetNode): void
    {
        $visited = [$sourceStructureId => true];
        $cursor = $targetNode;
        while ($cursor->getParentId() !== null) {
            $parentId = $cursor->getParentId();
            if ($parentId === $sourceStructureId) {
                throw new InvalidArgumentException('Cannot reassign a structure node into its own descendant.');
            }
            if (isset($visited[$parentId])) {
                break;
            }
            $visited[$parentId] = true;
            $parent = $this->structureRepo->findById($parentId);
            if ($parent === null) {
                break;
            }
            $cursor = $parent;
        }
    }
}
