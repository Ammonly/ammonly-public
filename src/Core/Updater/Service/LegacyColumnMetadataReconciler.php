<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use Exception;
use PDO;

/**
 * Synchronizes dynamic engine metadata (`core_field_records`, `core_module_fields`,
 * `core_filter_records`, and `core_record_view_records`) when legacy columns
 * (`nbp_table_no -> rate_table_no`, `paczkomat_code -> locker_code`) are migrated.
 */
final readonly class LegacyColumnMetadataReconciler
{
    /**
     * @var list<array{legacy: string, target: string, vendor_hint: string, label: string}>
     */
    private const array METADATA_RENAMES = [
        [
            'legacy'      => 'nbp_table_no',
            'target'      => 'rate_table_no',
            'vendor_hint' => 'nbp',
            'label'       => 'Rate Table Number',
        ],
        [
            'legacy'      => 'paczkomat_code',
            'target'      => 'locker_code',
            'vendor_hint' => 'paczkomat',
            'label'       => 'Parcel Locker Code',
        ],
    ];

    public function __construct(
        private PDO $pdo,
        private ?SchemaDriverIntrospector $introspector = null,
    ) {
    }

    /**
     * @param array<string, bool> $liveTables
     */
    public function reconcileAll(array $liveTables, string $driver): int
    {
        $updated = 0;
        foreach (array_keys($liveTables) as $tableName) {
            if (preg_match('/^(?:[a-z0-9]+_)?core_(?:field_records|module_fields)$/', $tableName) === 1) {
                $updated += $this->reconcileFieldTable($tableName, $driver);
            } elseif (preg_match('/^(?:[a-z0-9]+_)?core_filter_records$/', $tableName) === 1) {
                $updated += $this->reconcileFilterTable($tableName, $driver);
            } elseif (preg_match('/^(?:[a-z0-9]+_)?core_record_view_records$/', $tableName) === 1) {
                $updated += $this->reconcileJsonColumn($tableName, 'layout_json', $driver);
            }
        }

        return $updated;
    }

    private function reconcileFieldTable(string $tableName, string $driver): int
    {
        $cols = $this->fetchColumns($tableName, $driver);
        if (!isset($cols['id'], $cols['module_id'], $cols['field_key'])) {
            return 0;
        }
        $qTable = SqlIdentifierValidator::quote($tableName);
        $hasName = isset($cols['name']);
        $hasColExpr = isset($cols['column_expression']);
        $hasLabel = isset($cols['label']);
        $updated = 0;

        foreach (self::METADATA_RENAMES as $rule) {
            $rows = $this->findLegacyFieldRows($qTable, $rule['legacy'], $hasName, $hasColExpr, $hasLabel);
            foreach ($rows as $row) {
                $updated += $this->migrateOrDeduplicateFieldRow($qTable, $row, $rule, $hasName, $hasColExpr, $hasLabel);
            }
        }
        if (isset($cols['uitype_id'])) {
            $updated += $this->normalizeCoOwnersFieldUiType($qTable);
        }

        return $updated;
    }

    private function normalizeCoOwnersFieldUiType(string $qTable): int
    {
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE {$qTable} SET `uitype_id` = 7005 WHERE `field_key` = 'co_owners' AND `uitype_id` = 7004"
            );
            $stmt->execute();

            return $stmt->rowCount();
        } catch (Exception $e) {
            error_log('[LegacyColumnMetadataReconciler] normalizeCoOwnersFieldUiType: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findLegacyFieldRows(
        string $qTable,
        string $legacy,
        bool $hasName,
        bool $hasColExpr,
        bool $hasLabel,
    ): array {
        $selectCols = ['`id`', '`module_id`', '`field_key`'];
        if ($hasName) {
            $selectCols[] = '`name`';
        }
        if ($hasColExpr) {
            $selectCols[] = '`column_expression`';
        }
        if ($hasLabel) {
            $selectCols[] = '`label`';
        }
        $where = '`field_key` = :leg';
        $params = [':leg' => $legacy];
        if ($hasColExpr) {
            $where .= ' OR `column_expression` = :leg_exact OR `column_expression` LIKE :leg_dot';
            $params[':leg_exact'] = $legacy;
            $params[':leg_dot'] = '%.' . $legacy;
        }
        try {
            $stmt = $this->pdo->prepare('SELECT ' . implode(', ', $selectCols) . " FROM {$qTable} WHERE {$where}");
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[LegacyColumnMetadataReconciler] findLegacyFieldRows: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<string, mixed>                                                   $row
     * @param array{legacy: string, target: string, vendor_hint: string, label: string} $rule
     */
    private function migrateOrDeduplicateFieldRow(
        string $qTable,
        array $row,
        array $rule,
        bool $hasName,
        bool $hasColExpr,
        bool $hasLabel,
    ): int {
        $id = (int) ($row['id'] ?? 0);
        $moduleId = (int) ($row['module_id'] ?? 0);
        if ($id <= 0) {
            return 0;
        }
        $affected = 0;
        try {
            $dupStmt = $this->pdo->prepare(
                "SELECT `id` FROM {$qTable} WHERE `module_id` = :mid AND `field_key` = :target AND `id` != :id LIMIT 1"
            );
            $dupStmt->execute([':mid' => $moduleId, ':target' => $rule['target'], ':id' => $id]);
            if ($dupStmt->fetchColumn() !== false) {
                $del = $this->pdo->prepare("DELETE FROM {$qTable} WHERE `id` = :id");
                $del->execute([':id' => $id]);
                $affected = $del->rowCount();
            } else {
                $affected = $this->updateLegacyFieldRow($qTable, $id, $row, $rule, $hasName, $hasColExpr, $hasLabel);
            }
        } catch (Exception $e) {
            error_log('[LegacyColumnMetadataReconciler] migrateOrDeduplicateFieldRow: ' . $e->getMessage());
        }

        return $affected;
    }

    /**
     * @param array<string, mixed>                                                   $row
     * @param array{legacy: string, target: string, vendor_hint: string, label: string} $rule
     */
    private function updateLegacyFieldRow(
        string $qTable,
        int $id,
        array $row,
        array $rule,
        bool $hasName,
        bool $hasColExpr,
        bool $hasLabel,
    ): int {
        $sets = ['`field_key` = :target'];
        $params = [':target' => $rule['target'], ':id' => $id];
        if ($hasName) {
            $oldName = trim((string) ($row['name'] ?? ''));
            $sets[] = '`name` = :new_name';
            $params[':new_name'] = ($oldName === '' || $oldName === $rule['legacy']) ? $rule['target'] : $oldName;
        }
        if ($hasColExpr) {
            $sets[] = '`column_expression` = :new_expr';
            $params[':new_expr'] = $this->rewriteColumnExpression(
                (string) ($row['column_expression'] ?? ''),
                $rule['legacy'],
                $rule['target']
            );
        }
        if ($hasLabel) {
            $oldLabel = trim((string) ($row['label'] ?? ''));
            $needsNeutralLabel = $oldLabel === ''
                || strcasecmp($oldLabel, $rule['legacy']) === 0
                || stripos($oldLabel, $rule['vendor_hint']) !== false;
            $sets[] = '`label` = :new_label';
            $params[':new_label'] = $needsNeutralLabel ? $rule['label'] : $oldLabel;
        }
        $upd = $this->pdo->prepare("UPDATE {$qTable} SET " . implode(', ', $sets) . ' WHERE `id` = :id');
        $upd->execute($params);

        return $upd->rowCount();
    }

    private function rewriteColumnExpression(string $expr, string $legacy, string $target): string
    {
        $trimmed = trim($expr);
        if ($trimmed === '' || $trimmed === $legacy) {
            return $target;
        }
        if (str_ends_with($trimmed, '.' . $legacy)) {
            return substr($trimmed, 0, -strlen($legacy)) . $target;
        }

        return $trimmed;
    }

    private function reconcileFilterTable(string $tableName, string $driver): int
    {
        $cols = $this->fetchColumns($tableName, $driver);
        $qTable = SqlIdentifierValidator::quote($tableName);
        $updated = 0;

        foreach (self::METADATA_RENAMES as $rule) {
            if (isset($cols['default_sort'])) {
                $stmt = $this->pdo->prepare(
                    "UPDATE {$qTable} SET `default_sort` = :target WHERE `default_sort` = :legacy"
                );
                $stmt->execute([':target' => $rule['target'], ':legacy' => $rule['legacy']]);
                $updated += $stmt->rowCount();
            }
            foreach (['visible_fields', 'conditions'] as $jsonCol) {
                if (isset($cols[$jsonCol])) {
                    $updated += $this->replaceJsonToken($qTable, $jsonCol, $rule['legacy'], $rule['target']);
                }
            }
        }

        return $updated;
    }

    private function reconcileJsonColumn(string $tableName, string $columnName, string $driver): int
    {
        $cols = $this->fetchColumns($tableName, $driver);
        if (!isset($cols[$columnName])) {
            return 0;
        }
        $qTable = SqlIdentifierValidator::quote($tableName);
        $updated = 0;
        foreach (self::METADATA_RENAMES as $rule) {
            $updated += $this->replaceJsonToken($qTable, $columnName, $rule['legacy'], $rule['target']);
        }

        return $updated;
    }

    private function replaceJsonToken(string $qTable, string $colName, string $legacy, string $target): int
    {
        $qCol = SqlIdentifierValidator::quote($colName);
        $needle = '"' . $legacy . '"';
        $replacement = '"' . $target . '"';
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE {$qTable} SET {$qCol} = REPLACE({$qCol}, :needle, :repl) WHERE INSTR({$qCol}, :probe) > 0"
            );
            $stmt->execute([':needle' => $needle, ':repl' => $replacement, ':probe' => $needle]);

            return $stmt->rowCount();
        } catch (Exception $e) {
            error_log('[LegacyColumnMetadataReconciler] replaceJsonToken: ' . $e->getMessage());

            return 0;
        }
    }

    /** @return array<string, mixed> */
    private function fetchColumns(string $tableName, string $driver): array
    {
        $introspector = $this->introspector ?? new SchemaDriverIntrospector($this->pdo);

        return $introspector->fetchLiveColumns($tableName, $driver);
    }
}
