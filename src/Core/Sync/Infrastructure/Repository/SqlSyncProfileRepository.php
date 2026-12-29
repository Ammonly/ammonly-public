<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Model\ConflictResolution;
use App\Core\Sync\Domain\Model\SyncDirection;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Tier\Domain\Model\TierResidencyMode;
use PDO;
use PDOException;
use Yiisoft\Cache\CacheInterface;

/**
 * SQL Implementation of SyncProfileRepositoryInterface.
 *
 * Hydrates full `source_tier` / `target_tier` metadata and batch-loads module field mappings
 * in O(1) queries backed by Yii3 CacheInterface.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlSyncProfileRepository implements SyncProfileRepositoryInterface
{
    private const string TABLE_PROFILES = 'mod_sync_profiles_records';

    /** @var list<string> */
    private const array BASE_PROFILE_COLUMNS = [
        'id',
        'name',
        'direction',
        'conflict_resolution',
        'sync_interval_minutes',
        'description',
    ];

    public function __construct(
        private PDO $pdo,
        private ?CacheInterface $cache = null,
    ) {
    }

    public function findById(int $id): ?SyncProfile
    {
        if ($this->cache === null) {
            return $this->fetchProfileById($id);
        }

        return $this->cache->getOrSet(
            'sync_profile_' . $id,
            fn(): ?SyncProfile => $this->fetchProfileById($id),
            3600
        );
    }

    public function findDefaultProfile(): ?SyncProfile
    {
        if ($this->cache === null) {
            return $this->fetchDefaultProfile();
        }

        return $this->cache->getOrSet(
            'sync_profile_default',
            fn(): ?SyncProfile => $this->fetchDefaultProfile(),
            3600
        );
    }

    public function findAllActive(): array
    {
        if ($this->cache === null) {
            return $this->fetchAllActive();
        }

        return $this->cache->getOrSet(
            'sync_profiles_all_active',
            fn(): array => $this->fetchAllActive(),
            3600
        );
    }

    public function invalidateCache(?int $profileId = null): void
    {
        if ($this->cache === null) {
            return;
        }

        if ($profileId !== null) {
            $this->cache->remove('sync_profile_' . $profileId);
        }
        $this->cache->remove('sync_profile_default');
        $this->cache->remove('sync_profiles_all_active');
    }

    private function fetchProfileById(int $id): ?SyncProfile
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_PROFILES);
        $row = false;
        if ($table !== null) {
            try {
                $activeCond = $this->resolveActiveFilterClause($table);
                $sql = $this->buildProfileSelectSql($table, "WHERE `id` = :id AND {$activeCond} LIMIT 1");
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':id' => $id]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                error_log('[SqlSyncProfileRepository] fetchProfileById failed: ' . $e->getMessage());
            }
        }

        return is_array($row) ? $this->hydrateProfile($row) : null;
    }

    private function fetchDefaultProfile(): ?SyncProfile
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_PROFILES);
        $row = false;
        if ($table !== null) {
            try {
                $activeCond = $this->resolveActiveFilterClause($table);
                $sql = $this->buildProfileSelectSql($table, "WHERE {$activeCond} ORDER BY `id` ASC LIMIT 1");
                $stmt = $this->pdo->query($sql);
                $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            } catch (PDOException $e) {
                error_log('[SqlSyncProfileRepository] fetchDefaultProfile failed: ' . $e->getMessage());
            }
        }

        return is_array($row) ? $this->hydrateProfile($row) : null;
    }

    /**
     * @return list<SyncProfile>
     */
    private function fetchAllActive(): array
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_PROFILES);
        if ($table === null) {
            return [];
        }

        try {
            $activeCond = $this->resolveActiveFilterClause($table);
            $sql = $this->buildProfileSelectSql($table, "WHERE {$activeCond} ORDER BY `id` ASC");
            $stmt = $this->pdo->query($sql);
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            return array_map($this->hydrateProfile(...), $rows);
        } catch (PDOException $e) {
            error_log('[SqlSyncProfileRepository] fetchAllActive failed: ' . $e->getMessage());

            return [];
        }
    }

    private function resolveActiveFilterClause(string $table): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')
            ? '`special_access` = 1'
            : '`is_active` = 1';
    }

    private function buildProfileSelectSql(string $table, string $clause): string
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $existingCols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
        $columns = self::BASE_PROFILE_COLUMNS;
        $optionalCols = [
            'source_tier',
            'target_tier',
            'owner',
            'special_access',
            'is_active',
            'residency_mode',
            'hydration_circuit_breaker_per_min',
        ];
        foreach ($optionalCols as $optCol) {
            if (in_array($optCol, $existingCols, true)) {
                $columns[] = $optCol;
            }
        }

        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $columns));

        return "SELECT {$colSql} FROM {$quotedTable} {$clause}";
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateProfile(array $row): SyncProfile
    {
        $profileId = (int) $row['id'];
        $modules = $this->loadModulesForProfile($profileId);
        $sourceTier = trim((string) ($row['source_tier'] ?? ''));
        $targetTier = trim((string) ($row['target_tier'] ?? ''));

        $specialAccess = !empty($row['is_active'] ?? true) ? 1 : 0;
        if (isset($row['special_access'])) {
            $specialAccess = (int) $row['special_access'];
        }

        return new SyncProfile(
            id: $profileId,
            name: (string) ($row['name'] ?? ''),
            direction: SyncDirection::tryFrom((string) ($row['direction'] ?? '')) ?? SyncDirection::BIDIRECTIONAL,
            conflictResolution: ConflictResolution::tryFrom((string) ($row['conflict_resolution'] ?? ''))
                ?? ConflictResolution::WORKSPACE_WINS,
            isActive: $specialAccess === 1,
            syncIntervalMinutes: (int) ($row['sync_interval_minutes'] ?? 15),
            description: isset($row['description']) ? (string) $row['description'] : null,
            modules: $modules,
            sourceTier: $sourceTier !== '' ? strtolower($sourceTier) : 'workspace',
            targetTier: $targetTier !== '' ? strtolower($targetTier) : 'cms',
            owner: isset($row['owner']) ? max(1, (int) $row['owner']) : 1,
            specialAccess: $specialAccess,
            residencyMode: TierResidencyMode::fromRaw(
                isset($row['residency_mode']) ? (string) $row['residency_mode'] : null,
                TierResidencyMode::Persistent
            ),
            hydrationCircuitBreakerPerMin: isset($row['hydration_circuit_breaker_per_min'])
                ? max(1, (int) $row['hydration_circuit_breaker_per_min'])
                : 30,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadModulesForProfile(int $profileId): array
    {
        $modTable = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_profile_modules');
        if ($modTable === null) {
            return [];
        }

        $quotedModTable = SqlIdentifierValidator::quote($modTable);
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable));
        $colSql = $cols !== []
            ? implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols))
            : '`id`, `profile_id`';
        $activeCond = in_array('special_access', $cols, true) ? '`special_access` = 1' : '`is_active` = 1';
        $sql = "SELECT {$colSql} FROM {$quotedModTable} WHERE `profile_id` = :pid AND {$activeCond}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':pid' => $profileId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $moduleIds = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $moduleIds[] = $id;
            }
        }
        $fieldsByModuleId = $this->loadFieldsByModuleIds($moduleIds);

        $modules = [];
        foreach ($rows as $row) {
            $moduleId = (int) ($row['id'] ?? 0);
            $row['fields'] = $fieldsByModuleId[$moduleId] ?? [];
            $modules[] = $row;
        }

        return $modules;
    }

    /**
     * Batch-loads all field mappings for the given profile module IDs in a single query (zero N+1).
     *
     * @param list<int> $profileModuleIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function loadFieldsByModuleIds(array $profileModuleIds): array
    {
        $uniqueIds = array_values(array_unique($profileModuleIds));
        if ($uniqueIds === []) {
            return [];
        }

        $fieldsTable = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_profile_fields');
        if ($fieldsTable === null) {
            return [];
        }

        $quotedFieldsTable = SqlIdentifierValidator::quote($fieldsTable);
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $fieldsTable));
        $colSql = $cols !== []
            ? implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols))
            : '`id`, `profile_module_id`';
        $placeholders = implode(', ', array_fill(0, count($uniqueIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT {$colSql} FROM {$quotedFieldsTable} WHERE `profile_module_id` IN ({$placeholders})"
        );
        $stmt->execute($uniqueIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $grouped = [];
        foreach ($rows as $row) {
            $modId = (int) ($row['profile_module_id'] ?? 0);
            $grouped[$modId][] = $row;
        }

        return $grouped;
    }
}
