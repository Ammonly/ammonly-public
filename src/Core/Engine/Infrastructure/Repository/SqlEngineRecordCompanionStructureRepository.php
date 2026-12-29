<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionStructureRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use Exception;
use PDO;
use PDOException;

/**
 * PDO-backed implementation of {@see EngineRecordCompanionStructureRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineRecordCompanionStructureRepository implements
    EngineRecordCompanionStructureRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function fetchUserStructureIds(string $prefix, int $userId): array
    {
        try {
            $relTable = SqlIdentifierValidator::quote($prefix . 'rel_users_structure');
            $stmt = $this->pdo->prepare(
                "SELECT `structure_id` FROM {$relTable} WHERE `user_id` = :uid ORDER BY `structure_id` ASC"
            );
            $stmt->execute([':uid' => $userId]);
            /** @var list<int|string> $structCol */
            $structCol = $stmt->fetchAll(PDO::FETCH_COLUMN);

            return array_map('intval', $structCol);
        } catch (Exception $e) {
            error_log('[SqlEngineRecordCompanionStructureRepository] fetchUserStructureIds: ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function syncUserStructureMemberships(string $prefix, int $userId, array $targetIds): void
    {
        $relTable = SqlIdentifierValidator::quote($prefix . 'rel_users_structure');
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $this->applyStructureMembershipDelta($relTable, $userId, $targetIds);
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[SqlEngineRecordCompanionStructureRepository] syncUserStructures: ' . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function countStructureDependencies(string $prefix, int $structureId): array
    {
        $structTable = SqlIdentifierValidator::quote($prefix . 'mod_structure_records');
        $relTable = SqlIdentifierValidator::quote($prefix . 'rel_users_structure');
        $coTable = SqlIdentifierValidator::quote($prefix . 'core_record_co_owners');

        $stmtChild = $this->pdo->prepare("SELECT COUNT(*) FROM {$structTable} WHERE `parent_id` = :sid");
        $stmtChild->execute([':sid' => $structureId]);
        $children = (int) $stmtChild->fetchColumn();

        $stmtUsers = $this->pdo->prepare("SELECT COUNT(*) FROM {$relTable} WHERE `structure_id` = :sid");
        $stmtUsers->execute([':sid' => $structureId]);
        $users = (int) $stmtUsers->fetchColumn();

        $stmtCo = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$coTable} WHERE `owner_type` = 'structure' AND `structure_id` = :sid"
        );
        $stmtCo->execute([':sid' => $structureId]);
        $records = (int) $stmtCo->fetchColumn();

        return [
            'children' => $children,
            'users'    => $users,
            'records'  => $records,
        ];
    }

    /** {@inheritdoc} */
    public function countUserCoOwnedRecords(string $prefix, int $userId): int
    {
        $coTable = SqlIdentifierValidator::quote($prefix . 'core_record_co_owners');
        $stmtCo = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$coTable} "
            . "WHERE (`owner_type` = 'user' OR `owner_type` IS NULL) AND `user_id` = :uid"
        );
        $stmtCo->execute([':uid' => $userId]);

        return (int) $stmtCo->fetchColumn();
    }

    /** {@inheritdoc} */
    public function cleanupModuleFilterFieldReferences(string $prefix, int $moduleId, string $fieldKey): void
    {
        $filterTable = SqlIdentifierValidator::quote($prefix . 'core_filter_records');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `visible_fields`, `conditions` FROM {$filterTable} WHERE `module_id` = :mod_id"
        );
        $stmt->execute([':mod_id' => $moduleId]);
        /** @var array<int, array{id: int, visible_fields: string|null, conditions: string|null}> $filters */
        $filters = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $updFilter = $this->pdo->prepare(
            "UPDATE {$filterTable} SET `visible_fields` = :vis, `conditions` = :cond WHERE `id` = :id"
        );
        foreach ($filters as $flt) {
            $vis = $this->decodeJsonArray($flt['visible_fields']);
            $conds = $this->decodeJsonArray($flt['conditions']);
            $changed = false;

            if (in_array($fieldKey, $vis, true)) {
                $vis = array_values(array_filter($vis, static fn(mixed $k): bool => $k !== $fieldKey));
                $changed = true;
            }
            $filteredConds = array_values(array_filter(
                $conds,
                static fn(mixed $c): bool => is_array($c) && ($c['field'] ?? '') !== $fieldKey
            ));
            if (count($filteredConds) !== count($conds)) {
                $conds = $filteredConds;
                $changed = true;
            }
            if ($changed) {
                $updFilter->execute([
                    ':vis'  => (string) json_encode($vis),
                    ':cond' => (string) json_encode($conds),
                    ':id'   => $flt['id'],
                ]);
            }
        }
    }

    /** {@inheritdoc} */
    public function cleanupModuleRelationMmFieldReferences(string $prefix, int $moduleId, string $fieldKey): void
    {
        $mmTable = SqlIdentifierValidator::quote($prefix . 'core_relation_mm_records');
        $mmRels = $this->fetchTargetRelationMmRows($mmTable, $moduleId);
        $updMm = $this->pdo->prepare("UPDATE {$mmTable} SET `visible_fields` = :vis WHERE `id` = :id");
        foreach ($mmRels as $rel) {
            $vis = $this->decodeJsonArray($rel['visible_fields']);
            if (in_array($fieldKey, $vis, true)) {
                $vis = array_values(array_filter($vis, static fn(mixed $k): bool => $k !== $fieldKey));
                $updMm->execute([
                    ':vis' => (string) json_encode($vis),
                    ':id'  => $rel['id'],
                ]);
            }
        }
    }

    /** {@inheritdoc} */
    public function fetchModuleDependencyRules(string $table, int $moduleId, string $moduleName): array
    {
        $cols = SqlIdentifierValidator::isValid($table)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($cols === []) {
            return [];
        }
        [$whereSql, $params] = $this->buildRulesWhere($cols, $moduleId, $moduleName);
        $orderSql = isset($cols['id']) ? ' ORDER BY `id` ASC' : '';
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($cols)));
        $quotedTable = SqlIdentifierValidator::quote($table);

        try {
            $stmt = $this->pdo->prepare("SELECT {$colList} FROM {$quotedTable}{$whereSql}{$orderSql} LIMIT 500");
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (PDOException $e) {
            error_log('[SqlEngineRecordCompanionStructureRepository] Rule query skipped: ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function hasActiveModulePdfTemplates(string $tablePrefix, string $moduleName): bool
    {
        $tbl = $tablePrefix . 'mod_pdf_template_records';
        $cols = ($tablePrefix !== '' && $moduleName !== '' && SqlIdentifierValidator::isValid($tablePrefix))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $tbl)
            : [];
        $modCol = $this->resolvePdfTemplateModuleColumn($cols);
        if ($modCol === null) {
            return false;
        }
        $where = [SqlIdentifierValidator::quote($modCol) . ' = :mod'];
        if (isset($cols['status'])) {
            $where[] = "`status` = 'active'";
        }
        if (isset($cols['is_active'])) {
            $where[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $where[] = '`special_access` = 1';
        }
        try {
            $sql = 'SELECT 1 FROM ' . SqlIdentifierValidator::quote($tbl)
                . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':mod' => $moduleName]);

            return $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            error_log('[SqlEngineRecordCompanionStructureRepository] PDF lookup skipped: ' . $e->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $cols */
    private function resolvePdfTemplateModuleColumn(array $cols): ?string
    {
        if (isset($cols['target_module'])) {
            return 'target_module';
        }

        return isset($cols['module_name']) ? 'module_name' : null;
    }

    /** @param list<int> $targetIds */
    private function applyStructureMembershipDelta(string $relTable, int $userId, array $targetIds): void
    {
        $stmtCur = $this->pdo->prepare("SELECT `structure_id` FROM {$relTable} WHERE `user_id` = :uid");
        $stmtCur->execute([':uid' => $userId]);
        $currentIds = array_map('intval', $stmtCur->fetchAll(PDO::FETCH_COLUMN));

        $toRemove = array_diff($currentIds, $targetIds);
        if ($toRemove !== []) {
            $delStmt = $this->pdo->prepare("DELETE FROM {$relTable} WHERE `user_id` = :uid AND `structure_id` = :sid");
            foreach ($toRemove as $remSid) {
                $delStmt->execute([':uid' => $userId, ':sid' => $remSid]);
            }
        }

        $toAdd = array_diff($targetIds, $currentIds);
        if ($toAdd !== []) {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
            $insStmt = $this->pdo->prepare(
                "{$verb} {$relTable} (`user_id`, `structure_id`, `created_at`) VALUES (:uid, :sid, :created_at)"
            );
            $now = date('Y-m-d H:i:s');
            foreach ($toAdd as $addSid) {
                $insStmt->execute([':uid' => $userId, ':sid' => $addSid, ':created_at' => $now]);
            }
        }
    }

    /** @return array<int, array{id: int, visible_fields: string|null}> */
    private function fetchTargetRelationMmRows(string $mmTable, int $moduleId): array
    {
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $stmt = $this->pdo->query("SELECT `id`, `target_module_ids`, `visible_fields` FROM {$mmTable}");
            $allRows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $matched = [];
            foreach ($allRows as $row) {
                $targetIds = array_map(
                    'intval',
                    $this->decodeJsonArray(isset($row['target_module_ids']) ? (string) $row['target_module_ids'] : null)
                );
                if (in_array($moduleId, $targetIds, true)) {
                    $matched[] = [
                        'id'             => (int) $row['id'],
                        'visible_fields' => isset($row['visible_fields']) ? (string) $row['visible_fields'] : null,
                    ];
                }
            }

            return $matched;
        }

        $stmtMm = $this->pdo->prepare(
            "SELECT `id`, `visible_fields` FROM {$mmTable} WHERE JSON_CONTAINS(`target_module_ids`, :mod_id)"
        );
        $stmtMm->execute([':mod_id' => (string) json_encode($moduleId)]);

        /** @var array<int, array{id: int, visible_fields: string|null}> */
        return $stmtMm->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<mixed> */
    private function decodeJsonArray(?string $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function buildRulesWhere(array $cols, int $moduleId, string $moduleName): array
    {
        $whereParts = [];
        $params = [];
        if (isset($cols['module_id'], $cols['module_name']) && $moduleId > 0 && $moduleName !== '') {
            $whereParts[] = '(`module_id` = :mid OR `module_name` = :mname)';
            $params = [':mid' => $moduleId, ':mname' => $moduleName];
        } elseif (isset($cols['module_id']) && $moduleId > 0) {
            $whereParts[] = '`module_id` = :mid';
            $params[':mid'] = $moduleId;
        } elseif (isset($cols['module_name']) && $moduleName !== '') {
            $whereParts[] = '`module_name` = :mname';
            $params[':mname'] = $moduleName;
        }
        if (isset($cols['is_active'])) {
            $whereParts[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $whereParts[] = '`special_access` = 1';
        }

        return [$whereParts !== [] ? (' WHERE ' . implode(' AND ', $whereParts)) : '', $params];
    }
}
