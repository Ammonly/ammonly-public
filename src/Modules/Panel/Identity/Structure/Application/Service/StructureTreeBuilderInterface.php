<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Structure Tree Builder Contract Interface.
 *
 * @package App\Modules\Panel\Identity\Structure\Application\Service
 */
interface StructureTreeBuilderInterface
{
    /**
     * Builds full active organizational structure hierarchy tree.
     *
     * @return array<int, array<string, mixed>> Tree array representation.
     */
    public function buildTree(): array;

    /**
     * Builds flat list with depth indentation for dropdown selects.
     *
     * @param int|null $excludeId Optional node ID to exclude (e.g. self when moving parent).
     * @return array<int, array{id: int, label: string, depth: int, disabled: bool, users_count: int}>
     */
    public function buildFlattenedTreeForSelect(?int $excludeId = null): array;
}
