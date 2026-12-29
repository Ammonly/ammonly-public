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
use App\Core\Engine\Domain\Model\UiTypeId;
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

        $uniqueUiTypes = UiTypeId::EmailInput->value . ', ' . UiTypeId::IpAddress->value;
        $sql = 'SELECT `field_key` FROM ' . SqlIdentifierValidator::quote($fldTable)
            . " WHERE `module_id` = :mid AND (`is_unique` = 1 OR `uitype_id` IN ({$uniqueUiTypes})";
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable);
        $sql .= isset($cols['duplicate_mode']) ? " OR `duplicate_mode` NOT IN ('', 'none'))" : ')';

        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute([':mid' => $moduleId]);
                $keys = array_values(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN), 'is_string'));
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::fetchUniqueFieldKeys] ' . $e->getMessage());
        }

        return $keys;
    }

    /** @return list<string>|null */
    public function fetchConfiguredDuplicateKeys(?string $prefix): ?array
    {
        $raw = $this->fetchTierSetting($prefix, 'engine.duplicate_candidate_keys');
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        $items = is_array($decoded) ? $decoded : explode(',', $raw);

        return array_values(array_filter(array_map('trim', array_map('strval', $items))));
    }

    /** Reads a single tier-local `#8 settings_parameters` value strictly from `{prefix}core_settings_records`. */
    public function fetchTierSetting(?string $prefix, string $settingKey): ?string
    {
        $table = $this->resolvePrefix($prefix) . 'core_settings_records';
        $cols = ($this->pdo !== null && SqlIdentifierValidator::isValid($table))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($this->pdo === null || $cols === []) {
            return null;
        }
        $where = isset($cols['special_access'])
            ? '`setting_key` = :k AND `special_access` = 1'
            : '`setting_key` = :k';
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `setting_value` FROM ' . SqlIdentifierValidator::quote($table) . " WHERE {$where} LIMIT 1"
            );
            if ($stmt !== false) {
                $stmt->execute([':k' => $settingKey]);
                $val = $stmt->fetchColumn();
                if ($val !== false && is_scalar($val) && trim((string) $val) !== '') {
                    return trim((string) $val);
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::fetchTierSetting] ' . $e->getMessage());
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function fetchRowById(string $table, int $id): ?array
    {
        $cols = ($this->pdo !== null && $id > 0 && SqlIdentifierValidator::isValid($table))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($this->pdo === null || $cols === []) {
            return null;
        }
        $colSql = implode(', ', array_map([SqlIdentifierValidator::class, 'quote'], array_keys($cols)));
        $quotedTable = SqlIdentifierValidator::quote($table);
        try {
            $stmt = $this->pdo->prepare("SELECT {$colSql} FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
            if ($stmt !== false) {
                $stmt->execute([':id' => $id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                return is_array($row) ? $row : null;
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::fetchRowById] ' . $e->getMessage());
        }

        return null;
    }

    /**
     * @param list<string> $fieldKeys
     * @return list<array<string, mixed>>
     */
    public function fetchActiveRowsForBackfill(string $table, array $fieldKeys, int $limit = 5000): array
    {
        $cols = ($this->pdo !== null && SqlIdentifierValidator::isValid($table))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($this->pdo === null || !isset($cols['id'])) {
            return [];
        }
        $select = array_merge(['id'], isset($cols['special_access']) ? ['special_access'] : []);
        foreach ($fieldKeys as $fk) {
            if (isset($cols[$fk])) {
                $select[] = $fk;
            }
        }
        $colSql = implode(', ', array_map([SqlIdentifierValidator::class, 'quote'], array_unique($select)));
        $sql = 'SELECT ' . $colSql . ' FROM ' . SqlIdentifierValidator::quote($table)
            . (isset($cols['special_access']) ? ' WHERE `special_access` = 1' : '')
            . ' LIMIT ' . max(1, min(20000, $limit));
        $rows = [];
        try {
            $stmt = $this->pdo->query($sql);
            if ($stmt !== false) {
                /** @var list<array<string, mixed>> $fetched */
                $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $rows = $fetched;
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::fetchActiveRowsForBackfill] ' . $e->getMessage());
        }

        return $rows;
    }

    public function hasModuleFingerprints(?string $prefix, int $moduleId): bool
    {
        $fpTable = $this->resolvePrefix($prefix) . 'core_duplicate_fingerprints';
        $hasTable = $this->pdo !== null
            && $moduleId > 0
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $fpTable) !== [];
        if (!$hasTable) {
            return false;
        }
        $found = false;
        try {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM ' . SqlIdentifierValidator::quote($fpTable) . ' WHERE `module_id` = :mid LIMIT 1'
            );
            if ($stmt !== false) {
                $stmt->execute([':mid' => $moduleId]);
                $found = $stmt->fetchColumn() !== false;
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::hasModuleFingerprints] ' . $e->getMessage());
        }

        return $found;
    }

    /** @return list<array{field_key: string, token_hash: string, cnt: int}> */
    public function queryDuplicateClusters(?string $prefix, int $moduleId, int $limit): array
    {
        $fpTable = $this->resolvePrefix($prefix) . 'core_duplicate_fingerprints';
        $hasTable = $this->pdo !== null
            && $moduleId > 0
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $fpTable) !== [];
        if (!$hasTable) {
            return [];
        }
        $quotedFp = SqlIdentifierValidator::quote($fpTable);
        $sql = "SELECT `field_key`, `token_hash`, COUNT(DISTINCT `record_id`) AS `cnt` FROM {$quotedFp} "
            . 'WHERE `module_id` = :mid AND `special_access` = 1 '
            . 'GROUP BY `field_key`, `token_hash` HAVING COUNT(DISTINCT `record_id`) > 1 '
            . 'ORDER BY `cnt` DESC LIMIT ' . max(2, $limit * 2);
        $clusters = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute([':mid' => $moduleId]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                    $clusters[] = [
                        'field_key' => (string) ($r['field_key'] ?? ''),
                        'token_hash' => (string) ($r['token_hash'] ?? ''),
                        'cnt' => (int) ($r['cnt'] ?? 0),
                    ];
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::queryDuplicateClusters] ' . $e->getMessage());
        }

        return array_slice($clusters, 0, max(1, $limit));
    }

    /**
     * @param array<string, mixed>  $cols
     * @param array<string, string> $matchFields
     * @return list<array<string, mixed>>
     */
    public function queryMatchingSiblingRows(
        string $table, array $cols, int $recordId, array $matchFields, ?string $titleCol,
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
        $saClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $sql = 'SELECT ' . implode(', ', $exprs) . " FROM {$safeTable} WHERE `id` != :self_id{$saClause}"
            . ' AND (' . implode(' OR ', $orParts) . ') ORDER BY `id` ASC LIMIT 10';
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

    /** Loads hydrated `FieldMetadata` joined with `{prefix}core_uitype_records` for a single field key. */
    public function loadFieldMetadata(?string $prefix, int $moduleId, string $fieldKey): ?FieldMetadata
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $fTable = $resolvedPrefix . 'core_field_records';
        $hasTable = $this->pdo !== null
            && $moduleId > 0
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $fTable) !== [];
        if (!$hasTable) {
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
                    $fallbackKey = (string) ($row['field_key'] ?? 'id');
                    $row['column_expression'] ??= $fallbackKey;
                    $row['label'] ??= $fallbackKey;
                    $meta = FieldMetadata::fromRow($row);
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::loadFieldMetadata] ' . $e->getMessage());
        }

        return $meta;
    }

    /** Resolves canonical `uitype_name` from `{prefix}core_uitype_records` by numeric UiType ID. */
    public function resolveUiTypeName(?string $prefix, int $uitypeId): ?string
    {
        if ($this->pdo === null || $uitypeId <= 0) {
            return null;
        }
        $resolved = null;
        try {
            $table = SqlIdentifierValidator::quote($this->resolvePrefix($prefix) . 'core_uitype_records');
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
