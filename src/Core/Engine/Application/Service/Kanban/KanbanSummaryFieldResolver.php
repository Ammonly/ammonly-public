<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\EngineKanbanBoardRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineKanbanBoardRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Resolves summary fields to display on Kanban cards for a given module.
 *
 * @package App\Core\Engine\Application\Service\Kanban
 */
final readonly class KanbanSummaryFieldResolver
{
    private EngineKanbanBoardRepositoryInterface $repository;
    private string $tablePrefix;

    public function __construct(
        PDO|EngineKanbanBoardRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        ?EngineKanbanBoardRepositoryInterface $repository = null,
    ) {
        $this->repository = $repository
            ?? ($pdo instanceof EngineKanbanBoardRepositoryInterface
                ? $pdo
                : new SqlEngineKanbanBoardRepository($pdo));
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Resolves summary fields to display on Kanban cards.
     *
     * @param array<string, mixed> $config Module configuration.
     * @return list<array<string, mixed>> Summary field definitions.
     */
    public function resolveSummaryFields(array $config): array
    {
        $moduleId = (int) ($config['mod_id'] ?? 0);
        $statusCol = (string) $config['status_col'];
        $nameCol = (string) $config['name_col'];

        if ($moduleId <= 0) {
            return [];
        }

        try {
            $fields = $this->repository->fetchModuleSummaryFields($this->tablePrefix, $moduleId);
            $selected = !empty($fields) ? $fields : $this->fetchFirstFilterVisibleFields($moduleId, $statusCol);
            if (!empty($selected)) {
                return $this->filterExcludedSummaryFields($selected, $nameCol, $statusCol);
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return [];
    }

    /**
     * Filters out fields that already have dedicated display zones on the Kanban card.
     *
     * @param list<array<string, mixed>> $fields    Candidate fields.
     * @param string                     $nameCol   Name column.
     * @param string                     $statusCol Status column.
     * @return list<array<string, mixed>> Filtered summary fields.
     */
    public function filterExcludedSummaryFields(array $fields, string $nameCol, string $statusCol): array
    {
        $excluded = [
            $nameCol,
            $statusCol,
            'id',
            'priority',
            'owner',
            'assigned_to',
            'user_id',
            'progress',
            'resolution_due',
            'target_end_date',
            'end_date',
            'due_date',
            'actual_end_date',
            'start_date',
            'ticket_no',
            'project_no',
            'task_no',
            'created_by',
            'created_at',
            'updated_at',
            'special_access',
            'record_status',
            'is_favorite',
            'is_pinned',
            'is_active',
            'co_owners',
        ];

        return array_values(array_filter($fields, static function (array $f) use ($excluded): bool {
            return !in_array((string) ($f['field_key'] ?? ''), $excluded, true);
        }));
    }

    /**
     * Fetches first filter visible fields as fallback summary fields.
     *
     * @param int    $moduleId  Module ID.
     * @param string $statusCol Status column key to exclude.
     * @return list<array<string, mixed>> Filtered field definitions.
     */
    public function fetchFirstFilterVisibleFields(int $moduleId, string $statusCol): array
    {
        $keys = $this->repository->fetchFirstFilterVisibleFieldKeys($this->tablePrefix, $moduleId);
        if ($keys === []) {
            return [];
        }

        $excluded = [
            'id', 'special_access', 'record_status', 'is_favorite', 'is_pinned', 'created_by', 'created_at',
            'updated_at', 'co_owners', $statusCol,
        ];
        $targetKeys = array_values(array_diff($keys, $excluded));
        $slice = array_slice($targetKeys, 0, 5);
        if ($slice === []) {
            return [];
        }

        return $this->repository->fetchSummaryFieldsByKeys($this->tablePrefix, $moduleId, $slice);
    }
}
