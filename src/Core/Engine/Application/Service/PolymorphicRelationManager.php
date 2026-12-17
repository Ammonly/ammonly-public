<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Repository\RecordCompanionTableResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Utils\JsonArrayHelper;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOStatement;

/**
 * Manages dedicated per-module polymorphic relation tables (`{records_table}_relations`).
 */
final class PolymorphicRelationManager implements ResettableCacheInterface
{
    /** @var array<int, array<string, list<array<string, mixed>>>> */
    private static array $polyCatalogCache = [];

    private readonly ?string $tablePrefix;

    public function __construct(?string $tablePrefix = null)
    {
        if ($tablePrefix !== null && !TierRegistry::isValidPrefix($tablePrefix)) {
            throw new InvalidArgumentException(sprintf('Unsupported tier prefix "%s".', $tablePrefix));
        }
        $this->tablePrefix = $tablePrefix;
    }

    public static function clearCache(): void
    {
        self::$polyCatalogCache = [];
        RecordCompanionTableResolver::clearCache();
    }

    public static function resetMemoryState(): void { self::clearCache(); }

    /**
     * @param array{tier?: string|null, module_name?: string|null, records_table?: string|null}|string|null $tierOrScope
     */
    public function saveRelation(
        PDO $pdo, int $sourceModuleId, int $sourceRecordId, string $relationKey,
        int $targetModuleId, int $targetRecordId, array|string|null $tierOrScope = null,
    ): void {
        if ($sourceModuleId <= 0 || $sourceRecordId <= 0 || $relationKey === ''
            || $targetModuleId <= 0 || $targetRecordId <= 0) {
            return;
        }
        [$tierContext, $sourceModuleName, $sourceRecordsTable] = $this->unpackScope($tierOrScope);
        $prefix = $this->resolveActivePrefix($tierContext);
        $table = RecordCompanionTableResolver::resolveRelationsTable(
            $pdo, $prefix, $sourceModuleId, $sourceModuleName, $sourceRecordsTable, true
        );
        if ($table === null) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $keyCol = $this->resolveKeyColumnName($pdo, $table);
        $isSqlite = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $sql = $isSqlite
            ? sprintf(
                'INSERT INTO %1$s (`record_id`, `%2$s`, `target_module_id`, `target_record_id`) '
                . 'VALUES (:src_rec, :rel_key, :tgt_mod, :tgt_rec) ON CONFLICT(`record_id`, `%2$s`) DO UPDATE SET '
                . '`target_module_id` = excluded.`target_module_id`, `target_record_id` = excluded.`target_record_id`',
                $quotedTable, $keyCol
            )
            : sprintf(
                'INSERT INTO %1$s (`record_id`, `%2$s`, `target_module_id`, `target_record_id`) '
                . 'VALUES (:src_rec, :rel_key, :tgt_mod, :tgt_rec) ON DUPLICATE KEY UPDATE '
                . '`target_module_id` = VALUES(`target_module_id`), `target_record_id` = VALUES(`target_record_id`)',
                $quotedTable, $keyCol
            );
        $stmt = $pdo->prepare($sql);
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([
                ':src_rec' => $sourceRecordId, ':rel_key' => $relationKey,
                ':tgt_mod' => $targetModuleId, ':tgt_rec' => $targetRecordId,
            ]);
        }
    }

    public function removeRelation(
        PDO $pdo, int $sourceModuleId, int $sourceRecordId, string $relationKey,
        ?string $tierContext = null, ?string $sourceModuleName = null, ?string $sourceRecordsTable = null,
    ): void {
        if ($sourceModuleId <= 0 || $sourceRecordId <= 0 || $relationKey === '') {
            return;
        }
        $table = RecordCompanionTableResolver::resolveRelationsTable(
            $pdo, $this->resolveActivePrefix($tierContext),
            $sourceModuleId, $sourceModuleName, $sourceRecordsTable, false
        );
        if ($table === null) {
            return;
        }
        $sql = sprintf(
            'DELETE FROM %s WHERE `record_id` = :src_rec AND `%s` = :rel_key',
            SqlIdentifierValidator::quote($table), $this->resolveKeyColumnName($pdo, $table)
        );
        $stmt = $pdo->prepare($sql);
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([':src_rec' => $sourceRecordId, ':rel_key' => $relationKey]);
        }
    }

    public function removeAllForRecord(
        PDO $pdo, int $sourceModuleId, int $sourceRecordId,
        ?string $tierContext = null, ?string $sourceModuleName = null, ?string $sourceRecordsTable = null,
    ): void {
        if ($sourceModuleId <= 0 || $sourceRecordId <= 0) {
            return;
        }
        $table = RecordCompanionTableResolver::resolveRelationsTable(
            $pdo, $this->resolveActivePrefix($tierContext),
            $sourceModuleId, $sourceModuleName, $sourceRecordsTable, false
        );
        if ($table !== null) {
            $stmt = $pdo->prepare('DELETE FROM ' . SqlIdentifierValidator::quote($table) . ' WHERE `record_id` = :r');
            if ($stmt instanceof PDOStatement) {
                $stmt->execute([':r' => $sourceRecordId]);
            }
        }
    }

    /**
     * Batch-fetches polymorphic relations for multiple records of a single module from its `_relations` table.
     *
     * @param list<int> $sourceRecordIds
     * @return array<int, array<string, array{target_module_id: int, target_record_id: int}>>
     */
    public function batchFetchRelations(
        PDO $pdo, int $sourceModuleId, array $sourceRecordIds,
        ?string $tierContext = null, ?string $sourceModuleName = null, ?string $sourceRecordsTable = null,
    ): array {
        $uniqueIds = array_unique(array_map('intval', $sourceRecordIds));
        $cleanIds = array_values(array_filter($uniqueIds, static fn(int $id): bool => $id > 0));
        $prefix = $this->resolveActivePrefix($tierContext);
        $table = ($cleanIds === [] || $sourceModuleId <= 0)
            ? null
            : RecordCompanionTableResolver::resolveRelationsTable(
                $pdo, $prefix, $sourceModuleId, $sourceModuleName, $sourceRecordsTable, false
            );
        if ($table === null) {
            return [];
        }

        $keyCol = $this->resolveKeyColumnName($pdo, $table);
        $inPlaceholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $sql = sprintf(
            'SELECT `record_id`, `%2$s` AS `rel_key`, `target_module_id`, `target_record_id` '
            . 'FROM %1$s WHERE `record_id` IN (%3$s)',
            SqlIdentifierValidator::quote($table),
            $keyCol,
            $inPlaceholders
        );

        $stmt = $pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement || !$stmt->execute($cleanIds)) {
            return [];
        }

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $recId = (int) ($row['record_id'] ?? 0);
            $relKey = (string) ($row['rel_key'] ?? '');
            if ($recId > 0 && $relKey !== '') {
                $result[$recId][$relKey] = [
                    'target_module_id' => (int) ($row['target_module_id'] ?? 0),
                    'target_record_id' => (int) ($row['target_record_id'] ?? 0),
                ];
            }
        }

        return $result;
    }

    /**
     * Discovers all active modules in `$prefix` possessing `UIType 7008` fields whose `relation_module`
     * allows `$targetModuleName` (metadata-routed reverse adjacency list — zero global scan).
     *
     * @param list<string>|null $onlySourceModules
     * @return list<array<string, mixed>>
     */
    public function discoverPolymorphicSourcesTargeting(
        PDO $pdo,
        string $targetModuleName,
        ?array $onlySourceModules = null,
        ?string $tierContext = null,
    ): array {
        $prefix = $this->resolveActivePrefix($tierContext);
        $targetSlug = strtolower(trim($targetModuleName));
        if ($targetSlug === '') {
            return [];
        }

        $catalog = $this->loadTierPolymorphicCatalog($pdo, $prefix);
        $matched = [];
        foreach ($catalog as $entry) {
            if ($onlySourceModules !== null && !in_array($entry['name'], $onlySourceModules, true)) {
                continue;
            }
            if ($entry['allowed'] !== [] && !in_array($targetSlug, $entry['allowed'], true)) {
                continue;
            }
            $relTable = $entry['table'] . '_relations';
            if (!SqlIdentifierValidator::isValid($relTable) || !SqlTableSchemaHelper::tableExists($pdo, $relTable)) {
                continue;
            }
            $matched[] = [
                'id'              => $entry['id'],
                'name'            => $entry['name'],
                'table'           => $entry['table'],
                'relations_table' => $relTable,
                'label'           => $entry['label'],
                'route'           => $entry['route'],
                'icon'            => $entry['icon'],
            ];
        }

        return $matched;
    }

    private function resolveActivePrefix(?string $tierContext = null): string
    {
        if ($tierContext !== null && trim($tierContext) !== '') {
            $resolved = (new TierPrefixResolver())->resolvePrefix($tierContext);
        } elseif ($this->tablePrefix !== null) {
            $resolved = $this->tablePrefix;
        } else {
            $resolved = (new TierPrefixResolver())->resolvePrefix();
        }

        if (!TierRegistry::isValidPrefix($resolved)) {
            throw new InvalidArgumentException(sprintf('Unsupported tier prefix "%s".', $resolved));
        }

        return $resolved;
    }

    private function resolveKeyColumnName(PDO $pdo, string $table): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);

        return isset($cols['relation_key']) && !isset($cols['field_key']) ? 'relation_key' : 'field_key';
    }

    /** @return list<array<string, mixed>> */
    private function loadTierPolymorphicCatalog(PDO $pdo, string $prefix): array
    {
        $pdoId = spl_object_id($pdo);
        if (isset(self::$polyCatalogCache[$pdoId][$prefix])) {
            return self::$polyCatalogCache[$pdoId][$prefix];
        }

        $modTable = $prefix . 'core_module_records';
        $fldTable = $prefix . 'core_field_records';
        $modCols = SqlTableSchemaHelper::getTableColumns($pdo, $modTable);
        $fldCols = SqlTableSchemaHelper::getTableColumns($pdo, $fldTable);
        if ($modCols === [] || $fldCols === []) {
            return [];
        }

        $entriesByMod = [];
        try {
            $where = $this->buildPolymorphicCatalogWhere($modCols, $fldCols);
            $rows = RecordCompanionTableResolver::fetchPolymorphicFieldRows($pdo, $fldTable, $modTable, $where);
            foreach ($rows as $row) {
                $this->accumulatePolymorphicCatalogRow($entriesByMod, $row, $prefix);
            }
        } catch (Exception $e) {
            error_log('[PolymorphicRelationManager] Catalog load skipped: ' . $e->getMessage());
        }

        self::$polyCatalogCache[$pdoId][$prefix] = array_values($entriesByMod);
        RuntimeMemoryRegistry::register(self::class);

        return self::$polyCatalogCache[$pdoId][$prefix];
    }

    /**
     * @param array<string, mixed>|string|null $tierOrScope
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private function unpackScope(array|string|null $tierOrScope): array
    {
        if (is_array($tierOrScope)) {
            return [
                is_string($tierOrScope['tier'] ?? null) ? $tierOrScope['tier'] : null,
                is_string($tierOrScope['module_name'] ?? null) ? $tierOrScope['module_name'] : null,
                is_string($tierOrScope['records_table'] ?? null) ? $tierOrScope['records_table'] : null,
            ];
        }

        return [$tierOrScope, null, null];
    }

    /**
     * @param array<string, mixed> $modCols
     * @param array<string, mixed> $fldCols
     */
    private function buildPolymorphicCatalogWhere(array $modCols, array $fldCols): string
    {
        $parts = ['f.`uitype_id` = 7008'];
        if (isset($fldCols['special_access'])) {
            $parts[] = 'COALESCE(f.`special_access`, 1) = 1';
        } elseif (isset($fldCols['is_active'])) {
            $parts[] = 'COALESCE(f.`is_active`, 1) = 1';
        }
        if (isset($modCols['is_active'])) {
            $parts[] = 'COALESCE(m.`is_active`, 1) = 1';
        } elseif (isset($modCols['special_access'])) {
            $parts[] = 'COALESCE(m.`special_access`, 1) = 1';
        }

        return implode(' AND ', $parts);
    }

    /**
     * @param array<int, array<string, mixed>> $entriesByMod
     * @param array<string, mixed>             $row
     */
    private function accumulatePolymorphicCatalogRow(array &$entriesByMod, array $row, string $prefix): void
    {
        $modId = (int) ($row['id'] ?? 0);
        $modName = strtolower(trim((string) ($row['name'] ?? '')));
        $rawTable = trim((string) ($row['table_name'] ?? ''));
        if ($modId <= 0 || $modName === '' || !SqlIdentifierValidator::isValid($rawTable)) {
            return;
        }
        $tierTable = TierRegistry::extractTablePrefix(strtolower($rawTable)) !== null
            ? TierRegistry::replaceTablePrefix($rawTable, $prefix)
            : $rawTable;
        $entriesByMod[$modId] ??= [
            'id'      => $modId,
            'name'    => $modName,
            'table'   => $tierTable,
            'label'   => (string) ($row['label'] ?? ucfirst($modName)),
            'route'   => (string) ($row['route_url'] ?? ('/' . $modName)),
            'icon'    => (string) ($row['icon_class'] ?? 'bi bi-folder2'),
            'allowed' => [],
        ];
        $merged = array_merge(
            $entriesByMod[$modId]['allowed'],
            $this->parseAllowedModules((string) ($row['relation_module'] ?? ''))
        );
        $entriesByMod[$modId]['allowed'] = array_values(array_unique($merged));
    }

    /** @return list<string> */
    private function parseAllowedModules(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }
        $list = (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']'))
            ? JsonArrayHelper::decode($trimmed)
            : explode(',', $trimmed);

        return array_values(array_filter(
            array_map(static fn(mixed $v): string => strtolower(trim((string) $v)), $list),
            static fn(string $m): bool => $m !== ''
        ));
    }
}
