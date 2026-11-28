<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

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
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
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
            $fTable = $this->resolveTable('core_field_records');
            $uTable = $this->resolveTable('core_uitype_records');
            $sql = "SELECT f.`field_key`, f.`label`, COALESCE(u.`name`, 'string_input') AS `uitype_name`, "
                . "f.`picklist_id`, f.`relation_module`, f.`relation_table`, "
                . "f.`relation_key`, f.`relation_label` "
                . "FROM `{$fTable}` f "
                . "LEFT JOIN `{$uTable}` u ON u.`id` = f.`uitype_id` "
                . "WHERE f.`module_id` = :mid AND f.`is_summary` = 1 AND f.`special_access` = 1 "
                . "ORDER BY f.`sort_order` ASC, f.`id` ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':mid' => $moduleId]);
            $fields = $stmt->fetchAll(PDO::FETCH_ASSOC);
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
        $filterTable = $this->resolveTable('core_filter_records');
        $sql = "SELECT `visible_fields` FROM `{$filterTable}` "
            . "WHERE `module_id` = :mid "
            . "ORDER BY `is_default` DESC, `id` ASC LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':mid' => $moduleId]);
        $raw = $stmt->fetchColumn();

        $keys = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
        if (!is_array($keys)) {
            return [];
        }

        $excluded = [
            'id', 'special_access', 'record_status', 'is_favorite', 'is_pinned', 'created_by', 'created_at',
            'updated_at', 'co_owners', $statusCol,
        ];
        $targetKeys = array_values(array_diff($keys, $excluded));
        $slice = array_slice($targetKeys, 0, 5);

        if (empty($slice)) {
            return [];
        }

        $inClause = implode(',', array_fill(0, count($slice), '?'));
        $fTable = $this->resolveTable('core_field_records');
        $uTable = $this->resolveTable('core_uitype_records');
        $fSql = "SELECT f.`field_key`, f.`label`, COALESCE(u.`name`, 'string_input') AS `uitype_name`, "
            . "f.`picklist_id`, f.`relation_module`, f.`relation_table`, "
            . "f.`relation_key`, f.`relation_label` "
            . "FROM `{$fTable}` f "
            . "LEFT JOIN `{$uTable}` u ON u.`id` = f.`uitype_id` "
            . "WHERE f.`module_id` = ? AND f.`field_key` IN ({$inClause}) AND f.`special_access` = 1 "
            . "ORDER BY f.`sort_order` ASC, f.`id` ASC";
        $stmtF = $this->pdo->prepare($fSql);
        $stmtF->execute(array_merge([$moduleId], $slice));

        return $stmtF->fetchAll(PDO::FETCH_ASSOC);
    }

    private function resolveTable(string $suffix): string
    {
        return $this->tablePrefix . $suffix;
    }
}
