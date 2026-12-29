<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract hydrating full record snapshots for workflow lifecycle triggers.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Repository
 */
interface WorkflowRecordHydratorRepositoryInterface
{
    /**
     * Loads the full database row for an updated record when available.
     *
     * @return array<string, mixed>
     */
    public function loadFullRecordRow(string $moduleName, int $recordId): array;
}
