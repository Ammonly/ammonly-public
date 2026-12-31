<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\RecordView\Domain\Repository\Relation360CatalogRepositoryInterface;
use App\Core\RecordView\Infrastructure\Repository\SqlRelation360CatalogRepository;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use WeakMap;

/**
 * Reads active module, `1:M`, and `M:M` relation catalog metadata for 360° Record Views.
 */
final class Relation360CatalogLoader implements ResettableCacheInterface
{
    /** @var WeakMap<PDO, array<string, list<array<string, mixed>>>>|null */
    private static ?WeakMap $moduleRows = null;

    /** @var WeakMap<PDO, array<string, list<array<string, mixed>>>>|null */
    private static ?WeakMap $mmRelationRows = null;

    /** @var WeakMap<PDO, array<string, list<array<string, mixed>>>>|null */
    private static ?WeakMap $rel1mRows = null;

    private readonly ?Relation360CatalogRepositoryInterface $repository;

    public function __construct(PDO|Relation360CatalogRepositoryInterface|null $repository = null)
    {
        $this->repository = $repository instanceof PDO
            ? new SqlRelation360CatalogRepository($repository)
            : $repository;
    }

    public static function resetMemoryState(): void
    {
        self::$moduleRows = null;
        self::$mmRelationRows = null;
        self::$rel1mRows = null;
    }

    /**
     * Extracts decoded `view_defaults_json` entries from an already-loaded active module catalog cache
     * so `ModuleViewDefaultsCacheService` executes 0 extra SQL SELECTs when 360° catalog rows are warm.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public static function tryExtractCachedViewDefaultsMap(PDO $pdo, string $prefix): ?array
    {
        $rows = self::$moduleRows !== null ? ((self::$moduleRows[$pdo] ?? [])[$prefix] ?? null) : null;
        if (!is_array($rows)) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            if (!array_key_exists('view_defaults_json', $row)) {
                return null;
            }
            self::appendDecodedRowDefaults($out, $row);
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $out
     * @param array<string, mixed> $row
     */
    private static function appendDecodedRowDefaults(array &$out, array $row): void
    {
        $raw = $row['view_defaults_json'] ?? null;
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded) || $decoded === []) {
            return;
        }
        /** @var array<string, mixed> $typedDecoded */
        $typedDecoded = $decoded;
        foreach (['name', 'system_key'] as $col) {
            $key = strtolower(trim((string) ($row[$col] ?? '')));
            if ($key !== '') {
                $out[$key] = $typedDecoded;
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function findActiveModuleRow(PDO $pdo, string $prefix, string $moduleName): ?array
    {
        foreach ($this->activeModuleRows($pdo, $prefix) as $row) {
            if ((string) $row['name'] === $moduleName) {
                return $row;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function findActiveModuleRowById(PDO $pdo, string $prefix, int $moduleId): ?array
    {
        foreach ($this->activeModuleRows($pdo, $prefix) as $row) {
            if ((int) $row['id'] === $moduleId) {
                return $row;
            }
        }

        return null;
    }

    /** @return array<string, array<string, mixed>> */
    public function findActiveModulesByName(PDO $pdo, string $prefix): array
    {
        $map = [];
        foreach ($this->activeModuleRows($pdo, $prefix) as $row) {
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            if ($name !== '') {
                $map[$name] = $row;
            }
        }

        return $map;
    }

    /**
     * Active module rows of one tier, read once per connection and request: a 360 view resolves the source
     * module, every relation target and every parent link, which used to cost one catalog query each.
     *
     * @return list<array<string, mixed>>
     */
    private function activeModuleRows(PDO $pdo, string $prefix): array
    {
        self::$moduleRows ??= new WeakMap();
        $byPrefix = self::$moduleRows[$pdo] ?? [];
        if (!isset($byPrefix[$prefix])) {
            $byPrefix[$prefix] = $this->resolveRepository($pdo)->queryActiveModuleRows($prefix);
            self::$moduleRows[$pdo] = $byPrefix;
        }

        return $byPrefix[$prefix];
    }

    /** @param array<string, mixed>|null $modRow */
    public function resolvePhysicalTable(PDO $pdo, string $prefix, string $modName, ?array $modRow): ?string
    {
        $rawTable = (string) ($modRow['table_name'] ?? $modRow['target_table'] ?? '');
        $candidates = [];
        if ($rawTable !== '') {
            $candidates[] = TierRegistry::replaceTablePrefix($rawTable, $prefix);
        }
        $candidates[] = $prefix . 'mod_' . $modName . '_records';
        foreach (array_unique($candidates) as $cand) {
            if (SqlIdentifierValidator::isValid($cand) && SqlTableSchemaHelper::getTableColumns($pdo, $cand) !== []) {
                return $cand;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function load1mDefinitions(PDO $pdo, string $prefix, int $srcModuleId): array
    {
        self::$rel1mRows ??= new WeakMap();
        $cacheKey = $prefix . ':' . $srcModuleId;
        $byKey = self::$rel1mRows[$pdo] ?? [];
        if (!isset($byKey[$cacheKey])) {
            $byKey[$cacheKey] = $this->resolveRepository($pdo)->query1mDefinitions($prefix, $srcModuleId);
            self::$rel1mRows[$pdo] = $byKey;
        }

        return $byKey[$cacheKey];
    }

    /** @return list<array<string, mixed>> */
    public function loadMmDefinitions(PDO $pdo, string $prefix, int $srcModuleId): array
    {
        $matched = [];
        foreach ($this->activeMmRelationRows($pdo, $prefix) as $row) {
            $rawSrc = json_decode((string) ($row['source_module_ids'] ?? '[]'), true);
            $rawTgt = json_decode((string) ($row['target_module_ids'] ?? '[]'), true);
            $srcIds = is_array($rawSrc) ? array_map('intval', $rawSrc) : [];
            $tgtIds = is_array($rawTgt) ? array_map('intval', $rawTgt) : [];
            $inSrc = in_array($srcModuleId, $srcIds, true);
            $inTgt = in_array($srcModuleId, $tgtIds, true);
            if ($inSrc || $inTgt) {
                $peerIds = $inSrc ? $tgtIds : $srcIds;
                if ($inSrc && $inTgt) {
                    $peerIds = array_values(array_unique([...$tgtIds, ...$srcIds]));
                }
                $row['_peer_module_ids'] = $peerIds;
                $matched[] = $row;
            }
        }

        return $matched;
    }

    /** @return list<array<string, mixed>> */
    private function activeMmRelationRows(PDO $pdo, string $prefix): array
    {
        self::$mmRelationRows ??= new WeakMap();
        $byPrefix = self::$mmRelationRows[$pdo] ?? [];
        if (!isset($byPrefix[$prefix])) {
            $byPrefix[$prefix] = $this->resolveRepository($pdo)->queryActiveMmRelationRows($prefix);
            self::$mmRelationRows[$pdo] = $byPrefix;
        }

        return $byPrefix[$prefix];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function safeFetch(PDO $pdo, string $sql, array $params): array
    {
        if (trim($sql) === '') {
            return [];
        }

        return $this->resolveRepository($pdo)->fetchRows($sql, $params);
    }

    private function resolveRepository(PDO $pdo): Relation360CatalogRepositoryInterface
    {
        return $this->repository ?? new SqlRelation360CatalogRepository($pdo);
    }
}
