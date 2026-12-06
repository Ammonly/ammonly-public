<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Copies co-owners that exist only in the legacy `co_owners` JSON column into the co-owner table.
 *
 * The co-owner table is the source of truth for access decisions. Records written by code that filled only the
 * JSON column would lose their co-owners once the JSON column stops being read, so every update runs this step.
 * It only adds missing rows (it never removes access) and is idempotent.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final class CoOwnerTableBackfillService
{
    private const int CHUNK_SIZE = 500;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Backfills every CRUD module of one tier and returns the number of inserted co-owner rows.
     */
    public function backfillTier(string $prefix): int
    {
        $catalog = $prefix . 'core_module_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $catalog, 'table_name')) {
            return 0;
        }
        $stmt = $this->pdo->query(
            'SELECT `name`, `table_name` FROM ' . SqlIdentifierValidator::quote($catalog)
            . " WHERE `type` = 'crud' AND `table_name` <> '' ORDER BY `id` ASC"
        );
        $resolver = new CoOwnerTableResolver($this->pdo, $prefix);
        $inserted = 0;
        /** @var array{name: string, table_name: string} $module */
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $module) {
            $table = (string) $module['table_name'];
            $columns = str_starts_with($table, $prefix) && SqlIdentifierValidator::isValid($table)
                ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
                : [];
            if (isset($columns['id'], $columns['co_owners'])) {
                $inserted += $this->backfillModule($resolver, (string) $module['name'], $table);
            }
        }

        return $inserted;
    }

    private function backfillModule(CoOwnerTableResolver $resolver, string $moduleName, string $recordsTable): int
    {
        $dedicated = $recordsTable . '_co_owners';
        $target = $resolver->tableExists($dedicated)
            ? ['table' => $dedicated, 'isDedicated' => true]
            : $resolver->resolveTarget($moduleName);
        if ($target['table'] === null || !$resolver->hasColumn($target['table'], 'user_id')) {
            return 0;
        }
        $select = $this->pdo->prepare(
            'SELECT `id`, `co_owners` FROM ' . SqlIdentifierValidator::quote($recordsTable)
            . " WHERE `id` > :last AND `co_owners` IS NOT NULL AND `co_owners` NOT IN ('', '[]', 'null') "
            . 'ORDER BY `id` ASC LIMIT ' . self::CHUNK_SIZE
        );
        $insert = $this->pdo->prepare($resolver->buildInsertSql($target['table'], $target['isDedicated'], false));
        $repository = new SqlRecordCoOwnerRepository($this->pdo, $resolver);
        $inserted = 0;
        $lastId = 0;
        do {
            $select->execute([':last' => $lastId]);
            /** @var array<int, string> $wanted Record ID => raw JSON. */
            $wanted = $select->fetchAll(PDO::FETCH_KEY_PAIR);
            $existing = $this->loadExistingPairs($target, $moduleName, array_keys($wanted));
            $moduleParam = $target['isDedicated'] ? [] : [':module_name' => $moduleName];
            foreach ($wanted as $recordId => $json) {
                $coOwners = RecordCapabilityEvaluator::extractCoOwnerNamespaces($json);
                $missing = array_filter(
                    $coOwners['users'],
                    static fn(int $userId): bool => !isset($existing[$recordId . ':' . $userId])
                );
                foreach ($missing as $userId) {
                    $insert->execute([':record_id' => (int) $recordId, ':user_id' => $userId] + $moduleParam);
                    $inserted += $insert->rowCount();
                }
                $inserted += $this->addStructures($repository, $moduleName, (int) $recordId, $coOwners['structures']);
                $lastId = (int) $recordId;
            }
        } while (count($wanted) === self::CHUNK_SIZE);

        return $inserted;
    }

    /**
     * Adds the co-owner structures that are missing in the table; structures already there are kept.
     *
     * @param list<int> $structureIds
     */
    private function addStructures(
        SqlRecordCoOwnerRepository $repository,
        string $moduleName,
        int $recordId,
        array $structureIds,
    ): int {
        if ($structureIds === []) {
            return 0;
        }
        $current = $repository->findCoOwnerStructureIds($moduleName, $recordId);
        $missing = array_diff($structureIds, $current);
        if ($missing !== []) {
            $repository->syncStructureCoOwners($moduleName, $recordId, [...$current, ...$missing]);
        }

        return count($missing);
    }

    /**
     * @param array{table: string|null, isDedicated: bool} $target
     * @param list<int|string>                              $recordIds
     * @return array<string, true> Existing `recordId:userId` pairs.
     */
    private function loadExistingPairs(array $target, string $moduleName, array $recordIds): array
    {
        if ($recordIds === [] || $target['table'] === null) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($recordIds), '?'));
        $moduleSql = $target['isDedicated'] ? '' : '`module_name` = ? AND ';
        $stmt = $this->pdo->prepare(
            'SELECT `record_id`, `user_id` FROM ' . SqlIdentifierValidator::quote($target['table'])
            . " WHERE {$moduleSql}`user_id` IS NOT NULL AND `record_id` IN ({$marks})"
        );
        $stmt->execute($target['isDedicated'] ? array_values($recordIds) : [$moduleName, ...$recordIds]);
        $pairs = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$recordId, $userId]) {
            $pairs[$recordId . ':' . $userId] = true;
        }

        return $pairs;
    }
}
