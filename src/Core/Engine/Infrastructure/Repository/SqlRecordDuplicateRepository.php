<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Infrastructure SQL repository executing duplicate-detection read queries strictly within the active tier.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlRecordDuplicateRepository
{

    private string $defaultPrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
    ) {
        $this->defaultPrefix = TierPrefixResolver::explicitOrActive($defaultPrefix);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveModuleRow(?string $prefix, string $mod): ?array
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $modTable = $resolvedPrefix . 'core_module_records';
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable) === []) {
            return null;
        }

        try {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable);
            $selectLabel = isset($cols['label']) ? ', `label`' : '';
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `table_name`{$selectLabel} FROM " . SqlIdentifierValidator::quote($modTable)
                . ' WHERE `name` = :m LIMIT 1'
            );
            if ($stmt !== false) {
                $stmt->execute([':m' => $mod]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $table = is_array($row) ? trim((string) ($row['table_name'] ?? '')) : '';
                if (is_array($row) && $table !== '' && str_starts_with($table, $resolvedPrefix)) {
                    return $row;
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::resolveModuleRow] ' . $e->getMessage());
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function fetchUniqueFieldKeys(?string $prefix, int $moduleId): array
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $fldTable = $resolvedPrefix . 'core_field_records';
        if ($this->pdo === null
            || $moduleId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable) === []
        ) {
            return [];
        }
        $keys = [];

        try {
            $stmt = $this->pdo->prepare(
                'SELECT `field_key` FROM ' . SqlIdentifierValidator::quote($fldTable)
                . ' WHERE `module_id` = :mid AND (`is_unique` = 1 OR `uitype_id` IN (1003, 1004))'
            );
            if ($stmt !== false) {
                $stmt->execute([':mid' => $moduleId]);
                $keys = array_values(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN), 'is_string'));
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::fetchUniqueFieldKeys] ' . $e->getMessage());
        }

        return $keys;
    }

    /**
     * Loads optional tenant/tier-configured duplicate identifier keys from `*_core_settings_records`.
     *
     * @return list<string>|null
     */
    public function fetchConfiguredDuplicateKeys(?string $prefix): ?array
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $setTable = $resolvedPrefix . 'core_settings_records';
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $setTable) === []) {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT `setting_value` FROM ' . SqlIdentifierValidator::quote($setTable)
                . " WHERE `setting_key` = 'engine.duplicate_candidate_keys' LIMIT 1"
            );
            if ($stmt !== false) {
                $stmt->execute();
                $raw = trim((string) $stmt->fetchColumn());
                if ($raw !== '') {
                    $decoded = json_decode($raw, true);
                    $items = is_array($decoded) ? $decoded : explode(',', $raw);

                    return array_values(array_filter(array_map('trim', array_map('strval', $items))));
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::fetchConfiguredDuplicateKeys] ' . $e->getMessage());
        }

        return null;
    }

    /**
     * @param array<string, mixed>  $cols
     * @param array<string, string> $matchFields
     * @return list<array<string, mixed>>
     */
    public function queryMatchingSiblingRows(
        string $table,
        array $cols,
        int $recordId,
        array $matchFields,
        ?string $titleCol,
    ): array {
        if ($this->pdo === null || $matchFields === []) {
            return [];
        }
        $orParts = [];
        $params = [':self_id' => $recordId];
        $idx = 0;
        foreach ($matchFields as $col => $val) {
            $pKey = ':m_' . $idx++;
            $orParts[] = 'LOWER(' . SqlIdentifierValidator::quote($col) . ') = LOWER(' . $pKey . ')';
            $params[$pKey] = $val;
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $table, $safeTable);
        $wanted = array_values(array_unique(array_filter([
            'id', $titleCol, ...RecordSecurityRowReader::SECURITY_COLUMNS, ...array_keys($matchFields),
        ])));
        $exprs = [];
        foreach ($wanted as $c) {
            if ($c === CoOwnerSnapshotColumn::COLUMN && $coExpr !== null) {
                $exprs[] = $coExpr;
            } elseif (isset($cols[$c])) {
                $exprs[] = SqlIdentifierValidator::quote($c);
            }
        }
        $colSql = implode(', ', $exprs);
        $saClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $sql = "SELECT {$colSql} FROM {$safeTable}"
             . ' WHERE `id` != :self_id' . $saClause . ' AND (' . implode(' OR ', $orParts) . ') '
             . 'ORDER BY `id` ASC LIMIT 10';

        $rows = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::queryMatchingSiblingRows] ' . $e->getMessage());
        }

        return $rows;
    }

    /**
     * Loads hydrated `FieldMetadata` joined with `{prefix}core_uitype_records` for a single field key.
     */
    public function loadFieldMetadata(?string $prefix, int $moduleId, string $fieldKey): ?FieldMetadata
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $fTable = $resolvedPrefix . 'core_field_records';
        if (
            $this->pdo === null
            || $moduleId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $fTable) === []
        ) {
            return null;
        }
        $uTable = $resolvedPrefix . 'core_uitype_records';
        $hasUiTypes = SqlTableSchemaHelper::getTableColumns($this->pdo, $uTable) !== [];
        $qf = SqlIdentifierValidator::quote($fTable);
        $meta = null;

        try {
            $sql = $hasUiTypes
                ? "SELECT `f`.*, `u`.`name` AS `uitype_name` FROM {$qf} `f` "
                    . 'LEFT JOIN ' . SqlIdentifierValidator::quote($uTable) . ' `u` ON `u`.`id` = `f`.`uitype_id` '
                    . 'WHERE `f`.`module_id` = :mid AND `f`.`field_key` = :fk LIMIT 1'
                : "SELECT `f`.*, 'string_input' AS `uitype_name` FROM {$qf} `f` "
                    . 'WHERE `f`.`module_id` = :mid AND `f`.`field_key` = :fk LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute([':mid' => $moduleId, ':fk' => $fieldKey]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    $row['column_expression'] ??= (string) ($row['field_key'] ?? 'id');
                    $meta = FieldMetadata::fromRow($row);
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::loadFieldMetadata] ' . $e->getMessage());
        }

        return $meta;
    }

    /**
     * Resolves canonical `uitype_name` from `{prefix}core_uitype_records` by numeric UiType ID.
     */
    public function resolveUiTypeName(?string $prefix, int $uitypeId): ?string
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        if ($this->pdo === null || $uitypeId <= 0) {
            return null;
        }
        $resolved = null;

        try {
            $table = SqlIdentifierValidator::quote($resolvedPrefix . 'core_uitype_records');
            $stmt = $this->pdo->prepare("SELECT `name` FROM {$table} WHERE `id` = :id LIMIT 1");
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([':id' => $uitypeId]);
                $name = $stmt->fetchColumn();
                $resolved = is_string($name) && $name !== '' ? $name : null;
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::resolveUiTypeName] ' . $e->getMessage());
        }

        return $resolved;
    }

    private function resolvePrefix(?string $prefix): string
    {
        $candidate = $prefix !== null ? trim($prefix) : '';

        return TierRegistry::isValidPrefix($candidate) ? $candidate : $this->defaultPrefix;
    }
}
