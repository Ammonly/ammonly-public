<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sharing\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Sharing\Domain\Model\SharingFieldPolicy;
use App\Core\Sharing\Domain\Repository\SharingFieldPolicyRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;
use PDOStatement;

/**
 * SQL implementation of `SharingFieldPolicyRepositoryInterface` backed by `{prefix}core_sharing_field_policies`.
 *
 * @package App\Core\Sharing\Infrastructure\Repository
 */
final class SqlSharingFieldPolicyRepository implements SharingFieldPolicyRepositoryInterface, ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 64;

    /** @var array<string, array<string, SharingFieldPolicy>> */
    private static array $tierPoliciesCache = [];

    /** @var array<int, array<string, bool>> */
    private static array $tableExistsCache = [];

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public static function clearCache(): void
    {
        self::$tierPoliciesCache = [];
        self::$tableExistsCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /** {@inheritdoc} */
    public function findPolicy(int $tierId, string $moduleName): ?SharingFieldPolicy
    {
        $cleanName = trim($moduleName);
        if ($cleanName === '') {
            return null;
        }

        $policies = $this->findPoliciesForTier($tierId);

        return $policies[$cleanName] ?? null;
    }

    /** {@inheritdoc} */
    public function findPoliciesForTier(int $tierId): array
    {
        $safeTierId = AppTier::tryFromTierId($tierId)?->tierId() ?? 1;
        $cacheKey = spl_object_id($this->pdo) . ':' . $safeTierId;
        $cached = BoundedLruMap::get(self::$tierPoliciesCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $table = $this->resolvePolicyTable($safeTierId);
        if ($table === null) {
            return [];
        }

        $policies = $this->queryTierPolicies($table, $safeTierId);
        BoundedLruMap::put(self::$tierPoliciesCache, $cacheKey, $policies, self::MAX_CACHE_ENTRIES, self::class);

        return $policies;
    }

    /** {@inheritdoc} */
    public function fetchCrudModulesForTier(int $tierId): array
    {
        $panelCoreModuleRecordsTable = AppTier::panel()->coreTable('module_records');
        $safeTierId = AppTier::tryFromTierId($tierId)?->tierId() ?? 1;
        $prefix = (AppTier::tryFromTierId($safeTierId) ?? AppTier::from('panel'))->prefix();
        $candidates = array_values(array_unique([$prefix . 'core_module_records', $panelCoreModuleRecordsTable]));

        foreach ($candidates as $modTable) {
            if (!$this->isTablePresent($modTable)) {
                continue;
            }
            $filterByTier = $modTable === AppTier::panel()->coreTable('module_records') && $safeTierId !== 1;
            $rows = $this->queryCrudModuleRows($modTable, $safeTierId, $filterByTier);
            if ($rows !== []) {
                return $rows;
            }
        }

        return [];
    }

    /** {@inheritdoc} */
    public function upsertPolicy(SharingFieldPolicy $policy, ?int $updatedBy = null): void
    {
        $table = $this->resolvePolicyTable($policy->tierId);
        if ($table === null || trim($policy->moduleName) === '') {
            return;
        }

        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "INSERT INTO `{$table}` "
                . '(`tier_id`, `module_id`, `module_name`, `enable_owner`, `enable_co_owners`, '
                . '`enable_shared_with`, `updated_by`, `updated_at`) '
                . 'VALUES (:tid, :mid, :mname, :own, :co, :sh, :uby, CURRENT_TIMESTAMP) '
                . 'ON CONFLICT(`tier_id`, `module_name`) DO UPDATE SET '
                . '`module_id` = excluded.`module_id`, `enable_owner` = excluded.`enable_owner`, '
                . '`enable_co_owners` = excluded.`enable_co_owners`, '
                . '`enable_shared_with` = excluded.`enable_shared_with`, `updated_by` = excluded.`updated_by`, '
                . '`updated_at` = CURRENT_TIMESTAMP'
            : "INSERT INTO `{$table}` "
                . '(`tier_id`, `module_id`, `module_name`, `enable_owner`, `enable_co_owners`, '
                . '`enable_shared_with`, `updated_by`) '
                . 'VALUES (:tid, :mid, :mname, :own, :co, :sh, :uby) '
                . 'ON DUPLICATE KEY UPDATE '
                . '`module_id` = VALUES(`module_id`), `enable_owner` = VALUES(`enable_owner`), '
                . '`enable_co_owners` = VALUES(`enable_co_owners`), '
                . '`enable_shared_with` = VALUES(`enable_shared_with`), `updated_by` = VALUES(`updated_by`)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':tid'   => $policy->tierId,
            ':mid'   => $policy->moduleId,
            ':mname' => $policy->moduleName,
            ':own'   => $policy->enableOwner ? 1 : 0,
            ':co'    => $policy->enableCoOwners ? 1 : 0,
            ':sh'    => $policy->enableSharedWith ? 1 : 0,
            ':uby'   => $updatedBy,
        ]);

        unset(self::$tierPoliciesCache[spl_object_id($this->pdo) . ':' . $policy->tierId]);
    }

    /** {@inheritdoc} */
    public function bulkUpdateColumn(
        int $tierId,
        array $moduleNames,
        string $fieldKey,
        bool $enabled,
        ?int $updatedBy = null
    ): int {
        if (!SharingFieldPolicy::isGovernedField($fieldKey) || $moduleNames === []) {
            return 0;
        }

        $existing = $this->findPoliciesForTier($tierId);
        $updated = 0;
        foreach ($moduleNames as $rawName) {
            $name = trim($rawName);
            if ($name === '' || preg_match('/^[a-z0-9_]{1,64}$/', $name) !== 1) {
                continue;
            }
            $base = $existing[$name] ?? SharingFieldPolicy::defaultForTier($tierId, $name);
            $this->upsertPolicy($base->withFieldToggled($fieldKey, $enabled), $updatedBy);
            $updated++;
        }

        return $updated;
    }

    /** @return array<string, SharingFieldPolicy> */
    private function queryTierPolicies(string $table, int $tierId): array
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `tier_id`, `module_id`, `module_name`, `enable_owner`, `enable_co_owners`, "
                . "`enable_shared_with` FROM `{$table}` WHERE `tier_id` = :tid"
            );
            if (!$stmt instanceof PDOStatement) {
                return [];
            }
            $stmt->execute([':tid' => $tierId]);
            $map = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $name = trim((string) ($row['module_name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $map[$name] = new SharingFieldPolicy(
                    tierId:           (int) ($row['tier_id'] ?? $tierId),
                    moduleId:         (int) ($row['module_id'] ?? 0),
                    moduleName:       $name,
                    enableOwner:      (int) ($row['enable_owner'] ?? 1) === 1,
                    enableCoOwners:   (int) ($row['enable_co_owners'] ?? 1) === 1,
                    enableSharedWith: (int) ($row['enable_shared_with'] ?? 1) === 1,
                );
            }

            return $map;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return [];
        }
    }

    /** @return list<array{id: int, name: string, label: string, icon_class: string}> */
    private function queryCrudModuleRows(string $modTable, int $tierId, bool $filterByTierColumn): array
    {
        $whereTier = $filterByTierColumn ? ' AND `tier_id` = :tid' : '';
        $sql = "SELECT `id`, `name`, `label`, `icon_class` FROM `{$modTable}` "
            . "WHERE `type` = 'crud' AND `is_active` = 1 AND `name` != 'system_sharing'{$whereTier} "
            . 'ORDER BY `label` ASC, `id` ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            if (!$stmt instanceof PDOStatement) {
                return [];
            }
            $stmt->execute($filterByTierColumn ? [':tid' => $tierId] : []);
            $seen = [];
            $out = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '' || isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $out[] = [
                    'id'         => (int) ($row['id'] ?? 0),
                    'name'       => $name,
                    'label'      => (string) ($row['label'] ?? $name),
                    'icon_class' => (string) ($row['icon_class'] ?? 'bi bi-box'),
                ];
            }

            return $out;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return [];
        }
    }

    private function resolvePolicyTable(int $tierId): ?string
    {
        $prefix = (AppTier::tryFromTierId($tierId) ?? AppTier::from('panel'))->prefix();
        $candidates = array_values(array_unique([
            $prefix . 'core_sharing_field_policies',
            AppTier::panel()->coreTable('sharing_field_policies'),
        ]));

        foreach ($candidates as $candidate) {
            if ($this->isTablePresent($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function isTablePresent(string $tableName): bool
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!SqlIdentifierValidator::isValid($tableName) || $driver === '') {
            return false;
        }

        $pdoKey = spl_object_id($this->pdo);
        if (!isset(self::$tableExistsCache[$pdoKey][$tableName])) {
            if (count(self::$tableExistsCache) >= 16 && !isset(self::$tableExistsCache[$pdoKey])) {
                array_shift(self::$tableExistsCache);
            }
            $sql = $driver === 'sqlite'
                ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
                : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1';
            try {
                $stmt = $this->pdo->prepare($sql);
                $exists = $stmt instanceof PDOStatement
                    && $stmt->execute([':t' => $tableName])
                    && $stmt->fetchColumn() !== false;
            } catch (PDOException $e) {
                error_log($e->getMessage());
                $exists = false;
            }
            self::$tableExistsCache[$pdoKey][$tableName] = $exists;
        }

        return self::$tableExistsCache[$pdoKey][$tableName];
    }
}
