<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\ModuleBuilder\Domain\Service\UiTypeMetadataCatalog;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Loads `*_core_uitype_records` (`icon_class`, `is_searchable_type`, `supports_placeholder`)
 * from the active database tier and hydrates {@see UiTypeMetadataCatalog}.
 */
final class SqlUiTypeCatalogLoader implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 32;

    /** @var array<string, list<array<string, mixed>>> */
    private static array $rowsCache = [];

    public static function resetMemoryState(): void
    {
        self::$rowsCache = [];
    }

    /**
     * Queries `{prefix}core_uitype_records` (or `p_core_uitype_records`) and merges rows into
     * {@see UiTypeMetadataCatalog}. Returns the flat list of hydrated UI types for frontend serialization.
     *
     * @return list<array<string, mixed>>
     */
    public static function loadAndHydrate(?PDO $pdo = null, ?string $prefix = null): array
    {
        $effectivePdo = SqlModuleCatalogReader::resolveEffectivePdo($pdo);
        if ($effectivePdo !== null) {
            $rows = self::fetchRows($effectivePdo, $prefix);
            if ($rows !== []) {
                UiTypeMetadataCatalog::hydrateDatabaseRows($rows);
            }
        }

        return UiTypeMetadataCatalog::getAllUiTypes();
    }

    /** @return list<array<string, mixed>> */
    public static function fetchRows(PDO $pdo, ?string $prefix = null): array
    {
        $panelCoreUitypeRecordsTable = AppTier::controlPlane()->coreTable('uitype_records');
        $safePrefix = self::normalizePrefix($prefix);
        $cacheKey = spl_object_id($pdo) . ':' . $safePrefix;
        $cached = BoundedLruMap::get(self::$rowsCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $tables = array_values(array_unique([$safePrefix . 'core_uitype_records', $panelCoreUitypeRecordsTable]));
        $rows = [];
        foreach ($tables as $table) {
            $rows = self::queryTable($pdo, $table);
            if ($rows !== []) {
                break;
            }
        }

        BoundedLruMap::put(self::$rowsCache, $cacheKey, $rows, self::MAX_CACHE_ENTRIES, self::class);

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private static function queryTable(PDO $pdo, string $table): array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTable);
        if (!isset($cols['id'], $cols['name'], $cols['category'], $cols['label'], $cols['db_type'])) {
            return [];
        }

        $select = ['`id`', '`category`', '`name`', '`label`', '`db_type`'];
        foreach (['example', 'description', 'icon_class', 'is_searchable_type', 'supports_placeholder'] as $opt) {
            if (isset($cols[$opt])) {
                $select[] = "`{$opt}`";
            }
        }
        $where = isset($cols['special_access']) ? 'WHERE `special_access` = 1' : '';

        try {
            $stmt = $pdo->query(
                'SELECT ' . implode(', ', $select) . " FROM `{$safeTable}` {$where} ORDER BY `id` ASC"
            );

            return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[SqlUiTypeCatalogLoader] ' . $e->getMessage());

            return [];
        }
    }

    private static function normalizePrefix(?string $prefix): string
    {
        $trimmed = trim((string) ($prefix ?? ''));
        if ($trimmed === '') {
            return (new TierPrefixResolver())->resolvePrefix();
        }
        $candidate = rtrim($trimmed, '_') . '_';

        return TierRegistry::isValidPrefix($candidate) ? $candidate : AppTier::controlPlane()->prefix();
    }
}
