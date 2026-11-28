<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for module-specific cascading progress rollup hooks upon Kanban card status transitions.
 *
 * Enforces Dependency Inversion Principle (DIP): Core Engine delegates module-specific
 * hierarchy recalculations (e.g. project tasks -> stages -> project) without direct coupling.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface KanbanCascadeRollupInterface
{
    /**
     * Determines whether this rollup hook supports the given module.
     *
     * @param string $module Module machine name.
     * @return bool True if this hook handles rollup for the module.
     */
    public function supports(string $module): bool;

    /**
     * Executes cascading progress rollup for the updated record.
     *
     * @param int $recordId Record primary key identifier.
     * @return array<string, mixed> Rollup execution details and updated metrics.
     */
    public function cascadeRollup(int $recordId): array;
}
