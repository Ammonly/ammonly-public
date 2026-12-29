<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Merge;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\EngineRecordMergeRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordMergeRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Relinks 1:M, M:M, self-hierarchy, common module foreign keys, and co-owner tables
 * from merged source records onto the master record.
 */
final readonly class RecordMergeRelationRelinker
{
    private EngineRecordMergeRepositoryInterface $repository;

    public function __construct(PDO|EngineRecordMergeRepositoryInterface $pdo)
    {
        $this->repository = $pdo instanceof EngineRecordMergeRepositoryInterface
            ? $pdo
            : new SqlEngineRecordMergeRepository($pdo);
    }

    public function relinkAllForSource(
        string $moduleName,
        string $tableName,
        string $tierPrefix,
        int $moduleId,
        int $masterId,
        int $sourceId
    ): int {
        $workspacePrefix = AppTier::workspace()->prefix();
        $fallbackPrefix = TierRegistry::extractTablePrefix(strtolower($tableName)) ?? $workspacePrefix;
        $activePrefix = TierRegistry::isValidPrefix($tierPrefix) ? $tierPrefix : $fallbackPrefix;
        $count = $this->repository->relinkSelfHierarchy($tableName, $masterId, $sourceId);
        if ($moduleId > 0) {
            $count += $this->relinkOneToManyRelations($moduleId, $activePrefix, $masterId, $sourceId);
            $count += $this->relinkManyToManyRelations($moduleId, $moduleName, $activePrefix, $masterId, $sourceId);
        }
        $count += $this->relinkCommonModuleForeignKeys($moduleName, $activePrefix, $masterId, $sourceId);
        $count += $this->repository->relinkCoOwnersTable($tableName, $masterId, $sourceId);

        return $count;
    }

    public function resolveModuleId(string $moduleName, string $tableName): int
    {
        return $this->repository->resolveModuleId($moduleName, $tableName);
    }

    private function relinkOneToManyRelations(int $moduleId, string $tierPrefix, int $masterId, int $sourceId): int
    {
        $count = 0;
        foreach ($this->repository->fetchActiveOneToManyRelations($moduleId) as $rel) {
            $t = $rel['table_name'];
            $fk = $rel['target_field_key'];
            if ($t === '' || $fk === '') {
                continue;
            }
            $scopedTable = TierRegistry::replaceTablePrefix($t, $tierPrefix);
            if (str_starts_with($scopedTable, $tierPrefix)) {
                $count += $this->repository->relinkForeignKeyColumn($scopedTable, $fk, $masterId, $sourceId);
            }
        }

        return $count;
    }

    private function relinkManyToManyRelations(
        int $moduleId,
        string $moduleName,
        string $tierPrefix,
        int $masterId,
        int $sourceId
    ): int {
        $count = 0;
        foreach ($this->repository->fetchActiveManyToManyRelations() as $row) {
            $srcIds = JsonArrayHelper::toIntList($row['source_module_ids'] ?? []);
            $dstIds = JsonArrayHelper::toIntList($row['target_module_ids'] ?? []);
            $isSource = in_array($moduleId, $srcIds, true);
            $isTarget = in_array($moduleId, $dstIds, true);
            if ($isSource || $isTarget) {
                $rawPivot = (string) ($row['intermediate_table'] ?? '');
                $scopedPivot = TierRegistry::replaceTablePrefix($rawPivot, $tierPrefix);
                if (str_starts_with($scopedPivot, $tierPrefix)) {
                    $count += $this->repository->relinkPivotTable(
                        $scopedPivot,
                        $moduleName,
                        $isSource,
                        $masterId,
                        $sourceId
                    );
                }
            }
        }

        return $count;
    }

    private function relinkCommonModuleForeignKeys(string $mod, string $prefix, int $masterId, int $sourceId): int
    {
        $fk = match ($mod) {
            'tickets' => 'ticket_id',
            'companies' => 'company_id',
            'contacts' => 'contact_id',
            'contracts' => 'contract_id',
            'projects' => 'project_id',
            'project_tasks' => 'task_id',
            'opportunities' => 'opportunity_id',
            'quotes' => 'quote_id',
            'orders' => 'order_id',
            'products' => 'product_id',
            'services' => 'service_id',
            'digitals' => 'digital_id',
            'sold_items' => 'sold_item_id',
            default => '',
        };
        if ($fk === '') {
            return 0;
        }
        $p = $prefix !== '' ? $prefix : AppTier::workspace()->prefix();
        $count = 0;
        $suffixes = [
            'mod_comments_records', 'mod_documents_records', 'mod_work_time_records', 'mod_emails_records',
            'mod_tickets_records', 'mod_sold_items_records', 'mod_quote_items_records', 'mod_order_items_records',
        ];
        foreach ($suffixes as $suffix) {
            $tbl = $p . $suffix;
            $count += $this->repository->relinkForeignKeyColumn($tbl, $fk, $masterId, $sourceId);
            $this->repository->relinkPolymorphicTargetRecord($tbl, $mod, $masterId, $sourceId);
        }

        return $count + ($mod === 'tickets'
            ? $this->repository->relinkPivotTable(
                $p . 'rel_tickets_contacts_records',
                'tickets',
                true,
                $masterId,
                $sourceId
            )
            : 0);
    }
}
