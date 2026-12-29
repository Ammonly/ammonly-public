<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Metadata;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Cached database-driven reader for `*_core_relation_1m_records` and `*_core_relation_mm_records`
 * so Kanban/Calendar engines resolve parent foreign keys and junction tables without hardcoded columns.
 */
final class SqlRelationCatalogReader implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 256;

    /** @var array<string, string> */
    private static array $fk1mCache = [];

    /** @var array<string, string> */
    private static array $mmTableCache = [];

    public static function resetMemoryState(): void
    {
        self::$fk1mCache = [];
        self::$mmTableCache = [];
    }

    /**
     * Resolves the target foreign-key column from `{prefix}core_relation_1m_records` for a parent/target pair.
     */
    public static function resolveRelation1mParentFk(
        ?PDO $pdo,
        string $prefix,
        string $parentModule,
        string $targetModule
    ): ?string {
        if (!self::canQueryRelations($pdo, $parentModule, $targetModule)) {
            return null;
        }
        /** @var PDO $pdo */
        $safePrefix = self::normalizePrefix($prefix);
        $cacheKey = spl_object_id($pdo) . ':' . $safePrefix . ':1m:' . $parentModule . ':' . $targetModule;
        if (BoundedLruMap::has(self::$fk1mCache, $cacheKey)) {
            $val = (string) BoundedLruMap::get(self::$fk1mCache, $cacheKey, '');

            return $val !== '' ? $val : null;
        }

        $relTable = $safePrefix . 'core_relation_1m_records';
        $modTable = $safePrefix . 'core_module_records';
        $relCols = SqlTableSchemaHelper::getTableColumns($pdo, $relTable);
        $modCols = SqlTableSchemaHelper::getTableColumns($pdo, $modTable);
        $resolved = isset($relCols['target_field_key'], $modCols['name'], $modCols['id'])
            ? self::queryRelation1mFk($pdo, $relTable, $modTable, $parentModule, $targetModule)
            : null;
        BoundedLruMap::put(self::$fk1mCache, $cacheKey, $resolved ?? '', self::MAX_CACHE_ENTRIES, self::class);

        return $resolved;
    }

    /**
     * Resolves the physical junction table name from `{prefix}core_relation_mm_records` for two modules.
     */
    public static function resolveRelationMmJunctionTable(
        ?PDO $pdo,
        string $prefix,
        string $parentModule,
        string $targetModule
    ): ?string {
        if (!self::canQueryRelations($pdo, $parentModule, $targetModule)) {
            return null;
        }
        /** @var PDO $pdo */
        $safePrefix = self::normalizePrefix($prefix);
        $cacheKey = spl_object_id($pdo) . ':' . $safePrefix . ':mm:' . $parentModule . ':' . $targetModule;
        if (BoundedLruMap::has(self::$mmTableCache, $cacheKey)) {
            $val = (string) BoundedLruMap::get(self::$mmTableCache, $cacheKey, '');

            return $val !== '' ? $val : null;
        }

        $relTable = $safePrefix . 'core_relation_mm_records';
        $modTable = $safePrefix . 'core_module_records';
        $relCols = SqlTableSchemaHelper::getTableColumns($pdo, $relTable);
        $modCols = SqlTableSchemaHelper::getTableColumns($pdo, $modTable);
        $resolved = isset($relCols['intermediate_table'], $modCols['name'], $modCols['id'])
            ? self::queryRelationMmJunction($pdo, $relTable, $modTable, $parentModule, $targetModule)
            : null;
        BoundedLruMap::put(self::$mmTableCache, $cacheKey, $resolved ?? '', self::MAX_CACHE_ENTRIES, self::class);

        return $resolved;
    }

    /**
     * Resolves polymorphic reference field keys (UIType `7008`) declared for a module in `{prefix}core_field_records`.
     *
     * @return list<string>
     */
    public static function resolvePolymorphicFieldKeys(?PDO $pdo, string $prefix, int $moduleId): array
    {
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo) || $moduleId <= 0) {
            return [];
        }
        $fTable = self::normalizePrefix($prefix) . 'core_field_records';
        $fCols = SqlTableSchemaHelper::getTableColumns($pdo, $fTable);
        if (!isset($fCols['module_id'], $fCols['field_key'], $fCols['uitype_id'])) {
            return [];
        }
        $valid = [];
        try {
            $polyId = UiTypeId::RelationPolymorphic->value;
            $stmt = $pdo->prepare(
                'SELECT `field_key` FROM ' . SqlIdentifierValidator::quote($fTable)
                . " WHERE `module_id` = :m AND `uitype_id` = {$polyId} ORDER BY `sort_order` ASC, `id` ASC"
            );
            $stmt->execute([':m' => $moduleId]);
            foreach (($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) as $raw) {
                $key = is_string($raw) ? trim($raw) : '';
                if ($key !== '' && SqlIdentifierValidator::isValid($key)) {
                    $valid[] = $key;
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRelationCatalogReader::resolvePolymorphicFieldKeys] ' . $e->getMessage());
        }

        return $valid;
    }

    private static function canQueryRelations(?PDO $pdo, string $parentModule, string $targetModule): bool
    {
        return $pdo !== null
            && SqlModuleCatalogReader::isRealDriver($pdo)
            && trim($parentModule) !== ''
            && trim($targetModule) !== '';
    }

    private static function queryRelation1mFk(
        PDO $pdo,
        string $relTable,
        string $modTable,
        string $parentModule,
        string $targetModule
    ): ?string {
        try {
            $stmt = $pdo->prepare(
                "SELECT r.`target_field_key` FROM `{$relTable}` r "
                . "INNER JOIN `{$modTable}` sm ON sm.`id` = r.`source_module_id` "
                . "INNER JOIN `{$modTable}` tm ON tm.`id` = r.`target_module_id` "
                . 'WHERE sm.`name` = :p AND tm.`name` = :t AND r.`is_active` = 1 '
                . 'ORDER BY r.`sort_order` ASC, r.`id` ASC LIMIT 1'
            );
            $stmt->execute([':p' => $parentModule, ':t' => $targetModule]);
            $fk = $stmt->fetchColumn();

            return is_string($fk) && trim($fk) !== ''
                ? SqlIdentifierValidator::assertIdentifier(trim($fk))
                : null;
        } catch (PDOException|\InvalidArgumentException $e) {
            error_log('[SqlRelationCatalogReader::queryRelation1mFk] ' . $e->getMessage());

            return null;
        }
    }

    private static function queryRelationMmJunction(
        PDO $pdo,
        string $relTable,
        string $modTable,
        string $parentModule,
        string $targetModule
    ): ?string {
        try {
            $parentIds = self::fetchModuleIds($pdo, $modTable, $parentModule);
            $targetIds = self::fetchModuleIds($pdo, $modTable, $targetModule);
            $stmt = ($parentIds !== [] && $targetIds !== [])
                ? $pdo->query(
                    'SELECT `source_module_ids`, `target_module_ids`, `intermediate_table` '
                    . "FROM `{$relTable}` WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC"
                )
                : false;
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            return self::matchMmRow($rows, $parentIds, $targetIds);
        } catch (PDOException|\InvalidArgumentException $e) {
            error_log('[SqlRelationCatalogReader::queryRelationMmJunction] ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<int, mixed> $rows
     * @param list<int>         $parentIds
     * @param list<int>         $targetIds
     */
    private static function matchMmRow(array $rows, array $parentIds, array $targetIds): ?string
    {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $src = self::decodeIdList($row['source_module_ids'] ?? null);
            $tgt = self::decodeIdList($row['target_module_ids'] ?? null);
            $matches = (array_intersect($parentIds, $src) !== [] && array_intersect($targetIds, $tgt) !== [])
                || (array_intersect($targetIds, $src) !== [] && array_intersect($parentIds, $tgt) !== []);
            $table = trim((string) ($row['intermediate_table'] ?? ''));
            if ($matches && $table !== '') {
                return SqlIdentifierValidator::assertIdentifier($table);
            }
        }

        return null;
    }

    /** @return list<int> */
    private static function fetchModuleIds(PDO $pdo, string $modTable, string $moduleName): array
    {
        $stmt = $pdo->prepare("SELECT `id` FROM `{$modTable}` WHERE `name` = :n AND `is_active` = 1");
        $stmt->execute([':n' => $moduleName]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_map('intval', $rows));
    }

    /** @return list<int> */
    private static function decodeIdList(mixed $raw): array
    {
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? array_values(array_map('intval', $decoded)) : [];
    }

    private static function normalizePrefix(string $prefix): string
    {
        $trimmed = trim($prefix);
        $fallback = AppTier::controlPlane()->prefix();
        $candidate = $trimmed !== '' ? rtrim($trimmed, '_') . '_' : $fallback;

        return TierRegistry::isValidPrefix($candidate) ? $candidate : $fallback;
    }
}
