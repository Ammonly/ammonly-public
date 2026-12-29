<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Structure\Domain\Model\StructureNode;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureRepositoryInterface;

/**
 * Structure Tree Builder Application Service.
 *
 * Assembles and formats organizational tree nodes for presentation views,
 * DataGrids and hierarchical selectors.
 *
 * @package App\Modules\Panel\Identity\Structure\Application\Service
 */
final readonly class StructureTreeBuilder implements StructureTreeBuilderInterface
{
    /**
     * StructureTreeBuilder constructor.
     *
     * @param StructureRepositoryInterface $structureRepo Repository instance.
     */
    public function __construct(
        private StructureRepositoryInterface $structureRepo
    ) {
    }

    /**
     * Builds full active organizational structure hierarchy tree.
     *
     * @return array<int, array<string, mixed>> Tree array representation.
     */
    public function buildTree(): array
    {
        $rootNodes = $this->structureRepo->getTree();

        return array_map(
            static fn(StructureNode $node): array => $node->toArray(),
            $rootNodes
        );
    }

    /**
     * Builds flat list with depth indentation for dropdown selects.
     *
     * @param int|null $excludeId Optional node ID to exclude (e.g. self when moving parent).
     * @return array<int, array{id: int, label: string, depth: int, disabled: bool, users_count: int}>
     */
    public function buildFlattenedTreeForSelect(?int $excludeId = null): array
    {
        $rootNodes = $this->structureRepo->getTree();
        $result = [];

        foreach ($rootNodes as $node) {
            $this->flattenNode($node, 0, $result, $excludeId);
        }

        return $result;
    }

    /**
     * Recursively flattens tree nodes into indented list.
     *
     * @param StructureNode $node Current node.
     * @param int $depth Indentation depth.
     * @param array<int, array<string, mixed>> $result Accumulator list.
     * @param int|null $excludeId Excluded branch ID.
     * @return void
     */
    private function flattenNode(
        StructureNode $node,
        int $depth,
        array &$result,
        ?int $excludeId
    ): void {
        $nodeId = (int)$node->getId();
        if ($excludeId !== null && $nodeId === $excludeId) {
            return;
        }

        $indent = str_repeat('— ', $depth);
        $result[] = [
            'id'          => $nodeId,
            'label'       => $indent . $node->getName(),
            'depth'       => $depth,
            'type'        => $node->getStructureType()->value,
            'type_label'  => $node->getStructureType()->label(),
            'disabled'    => !$node->hasAssignedUsers(),
            'users_count' => $node->getAssignedUsersCount(),
            'user_names'  => $node->getAssignedUserNames(),
        ];

        foreach ($node->getChildren() as $child) {
            $this->flattenNode($child, $depth + 1, $result, $excludeId);
        }
    }
}
