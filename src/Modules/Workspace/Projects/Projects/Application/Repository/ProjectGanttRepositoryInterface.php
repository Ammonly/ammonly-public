<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Application\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Projects\Projects\Domain\Model\Project;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectStage;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectTask;

/**
 * Application repository contract for authorized Project Gantt read queries and hydration.
 *
 * @package App\Modules\Workspace\Projects\Projects\Application\Repository
 */
interface ProjectGanttRepositoryInterface
{
    /** @return array<string, mixed>|null */
    public function fetchProjectRow(
        int $id,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): ?array;

    /** @return list<array<string, mixed>> */
    public function fetchProjectStages(
        int $projectId,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): array;

    /** @return list<array<string, mixed>> */
    public function fetchProjectTasks(
        int $projectId,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): array;

    /** @return array<string, mixed>|null */
    public function fetchStageRow(
        int $id,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): ?array;

    /** @return list<array<string, mixed>> */
    public function fetchStageTasks(
        int $stageId,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): array;

    /** @return list<array<string, mixed>> */
    public function fetchAllActiveProjects(
        int $limit = 50,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): array;

    /**
     * @param list<int> $projectIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function fetchStagesByProjectIds(
        array $projectIds,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): array;

    /**
     * @param list<int> $projectIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function fetchTasksByProjectIds(
        array $projectIds,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): array;

    /** @param array<string, mixed> $row */
    public function hydrateProject(array $row): Project;

    /** @param array<string, mixed> $row */
    public function hydrateStage(array $row): ProjectStage;

    /** @param array<string, mixed> $row */
    public function hydrateTask(array $row): ProjectTask;
}
