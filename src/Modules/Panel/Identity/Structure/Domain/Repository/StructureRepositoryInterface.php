<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Structure\Domain\Model\StructureNode;

/**
 * Structure Repository Domain Contract.
 *
 * Provides persistence abstraction for organizational structure nodes.
 *
 * @package App\Modules\Panel\Identity\Structure\Domain\Repository
 */
interface StructureRepositoryInterface
{
    /**
     * Finds structure node by primary ID.
     *
     * @param int $id Node ID.
     * @return StructureNode|null Node entity or null if not found.
     */
    public function findById(int $id): ?StructureNode;

    /**
     * Finds structure node by unique code identifier.
     *
     * @param string $code Node unique code.
     * @return StructureNode|null Node entity or null if not found.
     */
    public function findByCode(string $code): ?StructureNode;

    /**
     * Retrieves all active structure nodes as flat list.
     *
     * @return array<int, StructureNode> List of structure nodes.
     */
    public function findAllActive(): array;

    /**
     * Retrieves all active structure nodes assembled as hierarchical tree.
     *
     * @return array<int, StructureNode> Root level tree nodes with children.
     */
    public function getTree(): array;

    /**
     * Persists a structure node.
     *
     * @param StructureNode $node Node entity.
     * @return int Persisted node ID.
     */
    public function save(StructureNode $node): int;

    /**
     * Deletes a structure node by ID.
     *
     * @param int $id Node ID.
     * @return bool True on success.
     */
    public function delete(int $id): bool;

    /**
     * Counts direct child nodes of given structure node.
     *
     * @param int $structureId Structure ID.
     * @return int Count of child nodes.
     */
    public function countChildNodes(int $structureId): int;

    /**
     * Counts how many records across all modules have this structure node as owner or co-owner.
     *
     * @param int $structureId Structure node ID.
     * @return int Total records count.
     */
    public function countAssignedRecords(int $structureId): int;

    /**
     * Finds logo of the highest node in organizational hierarchy.
     *
     * Resolves root node (parent_id IS NULL) with configured logo, or falls back to the highest
     * active node in hierarchy that has a non-empty logo specified.
     *
     * @return string|null Logo relative asset path or URL, or null if not found.
     */
    public function findHighestHierarchyLogo(): ?string;
}
