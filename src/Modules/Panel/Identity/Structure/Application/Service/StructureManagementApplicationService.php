<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureMembershipRepositoryInterface;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureRepositoryInterface;
use InvalidArgumentException;

/**
 * Application service orchestrating organizational structure API queries, membership sync, and BOLA subjects.
 *
 * @package App\Modules\Panel\Identity\Structure\Application\Service
 */
final readonly class StructureManagementApplicationService
{
    public function __construct(
        private StructureMembershipRepositoryInterface $membershipRepo,
        private StructureTreeBuilderInterface $treeBuilder,
        private StructureReassignmentServiceInterface $reassignmentService,
        private ?StructureRepositoryInterface $structureRepo = null,
    ) {
    }

    public static function fromControllerArgs(
        object $membershipSource,
        ?StructureTreeBuilderInterface $treeBuilder = null,
        ?StructureReassignmentServiceInterface $reassignmentService = null,
        ?object $structureSource = null,
    ): self {
        if ($membershipSource instanceof self) {
            return $membershipSource;
        }
        if (!$membershipSource instanceof StructureMembershipRepositoryInterface
            || $treeBuilder === null
            || $reassignmentService === null
        ) {
            throw new InvalidArgumentException(
                'Valid structure membership, tree builder, and reassignment services are required.'
            );
        }
        $resolvedStructure = $structureSource instanceof StructureRepositoryInterface ? $structureSource : null;

        return new self($membershipSource, $treeBuilder, $reassignmentService, $resolvedStructure);
    }

    public function forPrefix(string $prefix): self
    {
        $mem = method_exists($this->membershipRepo, 'forPrefix')
            ? $this->membershipRepo->forPrefix($prefix)
            : $this->membershipRepo;
        $str = ($this->structureRepo !== null && method_exists($this->structureRepo, 'forPrefix'))
            ? $this->structureRepo->forPrefix($prefix)
            : $this->structureRepo;
        $tree = $str !== null ? new StructureTreeBuilder($str) : $this->treeBuilder;
        $reassign = method_exists($this->reassignmentService, 'forPrefix')
            ? $this->reassignmentService->forPrefix($prefix)
            : $this->reassignmentService;

        return new self($mem, $tree, $reassign, $str);
    }

    public function hasStructureRepository(): bool
    {
        return $this->structureRepo !== null;
    }

    /**
     * @return array<string, mixed>|null Null when structure repository is configured and node is missing/unavailable.
     */
    public function resolveAuthorizableNodeSubject(int $nodeId): ?array
    {
        if ($this->structureRepo === null) {
            return null;
        }
        $node = $this->structureRepo->findById($nodeId);
        if ($node === null || $node->getSpecialAccess() !== 1) {
            return null;
        }

        return [
            'id'             => $nodeId,
            'module'         => 'structure',
            'module_name'    => 'structure',
            'owner'          => $node->getOwner(),
            'co_owners'      => $node->getCoOwners(),
            'special_access' => $node->getSpecialAccess(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function buildTree(): array
    {
        return $this->treeBuilder->buildTree();
    }

    /** @return array{can_delete: bool, record_count: int, user_count: int, child_count: int} */
    public function canDeleteStructure(int $structureId): array
    {
        return $this->reassignmentService->canDeleteStructure($structureId);
    }

    public function reassignAndRemoveStructure(int $sourceId, int $targetId): void
    {
        $this->reassignmentService->reassignAndRemoveStructure($sourceId, $targetId);
    }

    /** @return list<array<string, mixed>> */
    public function getStructureUsers(int $structureId): array
    {
        return $this->membershipRepo->getStructureUsers($structureId);
    }

    /** @param list<int> $userIds */
    public function syncStructureUsers(int $structureId, array $userIds): void
    {
        $this->membershipRepo->syncStructureUsers($structureId, $userIds);
    }

    /** @return list<array<string, mixed>> */
    public function collectMapPoints(int $currentId): array
    {
        if ($this->structureRepo === null) {
            return [];
        }

        return (new StructureMapPointFormatter())->collectActiveMapPoints(
            $this->structureRepo->findAllActive(),
            $currentId
        );
    }
}
