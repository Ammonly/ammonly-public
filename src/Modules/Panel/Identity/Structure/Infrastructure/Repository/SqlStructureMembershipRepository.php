<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use InvalidArgumentException;
use PDO;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureMembershipRepositoryInterface;

/**
 * SQL Implementation of Structure Membership Repository with PDO-scoped bounded LRU and APCu caches.
 */
final class SqlStructureMembershipRepository implements StructureMembershipRepositoryInterface, ResettableCacheInterface
{
    private const string INSERT_VALUES_CLAUSE = 'VALUES (:user_id, :structure_id)';
    private const string WHERE_MEMBERSHIP_CLAUSE = 'WHERE `user_id` = :user_id AND `structure_id` = :structure_id';
    private const int MAX_CACHE_ENTRIES = 256;
    private const int APCU_TTL_SECONDS = 300;
    private const string APCU_EPOCH_KEY = 'ammonly_struct_membership_epoch_v1';

    private ?string $resolvedTableName = null;
    private static int $localEpoch = 1;

    /** @var array<string, string> */
    private static array $resolvedTablesCache = [];
    /** @var array<string, string> */
    private static array $resolvedUserTablesCache = [];
    /** @var array<string, list<array<string, mixed>>> */
    private static array $structureUsersCache = [];
    /** @var array<int|string, list<int>> */
    private static array $userStructureIdsCache = [];
    /** @var array<int|string, list<int>> */
    private static array $structureUserIdsCache = [];

    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (AppTier::tryFromPrefix($resolved) === null) {
            throw new InvalidArgumentException("Invalid tier prefix: {$resolved}");
        }
        $this->tablePrefix = $resolved;
    }

    public static function clearMembershipCache(): void
    {
        self::$structureUsersCache = [];
        self::$userStructureIdsCache = [];
        self::$structureUserIdsCache = [];
        ++self::$localEpoch;
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
            $cur = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
            apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
        }
    }

    public static function clearCache(): void
    {
        self::$resolvedTablesCache = [];
        self::$resolvedUserTablesCache = [];
        self::clearMembershipCache();
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix());
    }

    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, $prefix);
    }

    private function scopeKey(string $suffix = ''): string
    {
        $base = self::$localEpoch . ':' . spl_object_id($this->pdo) . ':' . $this->tablePrefix;

        return $suffix === '' ? $base : $base . ':' . $suffix;
    }

    private function resolveApcuKey(string $suffix): ?string
    {
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (PHP_SAPI === 'cli' || $driver !== 'mysql' || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return "ammonly_struct_mem_v1:{$driver}:{$this->tablePrefix}:{$epoch}:{$suffix}";
    }

    private function getTableName(): string
    {
        $key = spl_object_id($this->pdo) . ':' . $this->tablePrefix;
        if (isset(self::$resolvedTablesCache[$key])) {
            return self::$resolvedTablesCache[$key];
        }
        $primary = $this->tablePrefix . 'rel_users_structure';
        $table = $this->resolvedTableName ?? $this->probeFirstExistingTable($primary, [
            $primary,
            AppTier::from('workspace')->relationTable('users_structure'),
            AppTier::from('panel')->relationTable('users_structure'),
        ]);
        $this->resolvedTableName = $table;
        BoundedLruMap::put(self::$resolvedTablesCache, $key, $table, 64, self::class);

        return $table;
    }

    private function getUserTableName(): string
    {
        $key = spl_object_id($this->pdo) . ':' . $this->tablePrefix;
        if (isset(self::$resolvedUserTablesCache[$key])) {
            return self::$resolvedUserTablesCache[$key];
        }
        $primary = AppTier::tryFromPrefix($this->tablePrefix)?->usersTable()
            ?? ($this->tablePrefix . 'mod_users_records');
        $fallback = $this->tablePrefix . 'mod_users_records';
        $resolved = $this->probeFirstExistingTable($primary, [$primary, ...AppTier::allUsersTables(true)], $fallback);
        BoundedLruMap::put(self::$resolvedUserTablesCache, $key, $resolved, 64, self::class);

        return $resolved;
    }

    /** @param list<string> $candidates */
    private function probeFirstExistingTable(string $mysqlPrimary, array $candidates, ?string $fallback = null): string
    {
        if (strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql') {
            return $mysqlPrimary;
        }
        foreach (array_unique($candidates) as $table) {
            try {
                $stmt = $this->pdo->query("SELECT 1 FROM `{$table}` LIMIT 1");
                if ($stmt !== false) {
                    $stmt->closeCursor();

                    return $table;
                }
            } catch (Exception $e) {
                error_log('[SqlStructureMembershipRepository] table probe notice: ' . $e->getMessage());
            }
        }

        return $fallback ?? $mysqlPrimary;
    }

    /**
     * @param array<int|string, list<int>> $bucket
     * @param callable(): list<int>        $loader
     * @return list<int>
     */
    private function rememberIntList(array &$bucket, string $cacheKey, string $apcuSuffix, callable $loader): array
    {
        $cached = BoundedLruMap::get($bucket, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $apcuKey = $this->resolveApcuKey($apcuSuffix);
        $hit = false;
        $apcuVal = ($apcuKey !== null && function_exists('apcu_fetch')) ? apcu_fetch($apcuKey, $hit) : null;
        $ids = ($hit && is_array($apcuVal)) ? array_values(array_map('intval', $apcuVal)) : $loader();
        BoundedLruMap::put($bucket, $cacheKey, $ids, self::MAX_CACHE_ENTRIES, self::class);
        if (!$hit && $apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $ids, self::APCU_TTL_SECONDS);
        }

        return $ids;
    }

    public function getUserStructureIds(int $userId): array
    {
        return $this->rememberIntList(
            self::$userStructureIdsCache,
            $this->scopeKey((string) $userId),
            'uid:' . $userId,
            function () use ($userId): array {
                try {
                    $tableName = $this->getTableName();
                    $sql = "SELECT `structure_id` FROM `{$tableName}` "
                        . 'WHERE `user_id` = :uid ORDER BY `structure_id` ASC';
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->execute([':uid' => $userId]);
                    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
                    $stmt->closeCursor();

                    return $ids;
                } catch (Exception $e) {
                    error_log('SqlStructureMembershipRepository: getUserStructureIds failed: ' . $e->getMessage());

                    return [];
                }
            }
        );
    }

    public function getStructureUserIds(int $structureId): array
    {
        return $this->rememberIntList(
            self::$structureUserIdsCache,
            $this->scopeKey((string) $structureId),
            'sid:' . $structureId,
            function () use ($structureId): array {
                try {
                    $tableName = $this->getTableName();
                    $sql = "SELECT `user_id` FROM `{$tableName}` WHERE `structure_id` = :sid ORDER BY `user_id` ASC";
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->execute([':sid' => $structureId]);
                    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
                    $stmt->closeCursor();

                    return $ids;
                } catch (Exception $e) {
                    error_log('SqlStructureMembershipRepository: getStructureUserIds failed: ' . $e->getMessage());

                    return [];
                }
            }
        );
    }

    public function getStructureUsers(int $structureId): array
    {
        $cacheKey = $this->scopeKey((string) $structureId);
        $cached = BoundedLruMap::get(self::$structureUsersCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $relTable = $this->getTableName();
            $userTable = $this->getUserTableName();
            $sql = "SELECT u.id, u.username, u.email,
                           COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name, ''), ' ',
                           COALESCE(u.last_name, ''))), ''), u.username) AS full_name
                    FROM `{$userTable}` AS u
                    INNER JOIN `{$relTable}` AS rel ON rel.user_id = u.id
                    WHERE rel.structure_id = :sid AND u.status = 'active'
                      AND u.special_access = " . SpecialAccess::AVAILABLE . '
                    ORDER BY u.id ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':sid' => $structureId]);
            $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            BoundedLruMap::put(self::$structureUsersCache, $cacheKey, $result, 64, self::class);

            return $result;
        } catch (Exception $e) {
            error_log('SqlStructureMembershipRepository: getStructureUsers failed: ' . $e->getMessage());

            return [];
        }
    }

    public function countUsersInStructure(int $structureId): int
    {
        try {
            $tableName = $this->getTableName();
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$tableName}` WHERE `structure_id` = :sid");
            $stmt->execute([':sid' => $structureId]);
            $count = (int) $stmt->fetchColumn();
            $stmt->closeCursor();

            return $count;
        } catch (Exception) {
            return 0;
        }
    }

    public function assignUser(int $userId, int $structureId): void
    {
        if ($userId <= 0 || $structureId <= 0) {
            return;
        }

        $tableName = SqlIdentifierValidator::quote($this->getTableName());
        $verb = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';
        $stmt = $this->pdo->prepare("{$verb} {$tableName} (`user_id`, `structure_id`) " . self::INSERT_VALUES_CLAUSE);
        $stmt->execute([':user_id' => $userId, ':structure_id' => $structureId]);
        $stmt->closeCursor();
        self::clearMembershipCache();
    }

    public function removeUser(int $userId, int $structureId): void
    {
        $tableName = SqlIdentifierValidator::quote($this->getTableName());
        $stmt = $this->pdo->prepare("DELETE FROM {$tableName} " . self::WHERE_MEMBERSHIP_CLAUSE);
        $stmt->execute([':user_id' => $userId, ':structure_id' => $structureId]);
        $stmt->closeCursor();
        self::clearMembershipCache();
    }

    public function syncUserStructures(int $userId, array $structureIds): void
    {
        if ($userId <= 0) {
            return;
        }
        $current = $this->getUserStructureIds($userId);
        $target = $this->normalizePositiveIds($structureIds);
        $this->executeDiffSync(
            array_diff($target, $current),
            array_diff($current, $target),
            static fn(int $sid): array => [':user_id' => $userId, ':structure_id' => $sid]
        );
    }

    public function syncStructureUsers(int $structureId, array $userIds): void
    {
        if ($structureId <= 0) {
            return;
        }
        $current = $this->getStructureUserIds($structureId);
        $target = $this->normalizePositiveIds($userIds);
        $this->executeDiffSync(
            array_diff($target, $current),
            array_diff($current, $target),
            static fn(int $uid): array => [':user_id' => $uid, ':structure_id' => $structureId]
        );
    }

    /**
     * @param array<int, mixed> $ids
     * @return list<int>
     */
    private function normalizePositiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn(int $id): bool => $id > 0
        )));
    }

    /**
     * @param array<int, int>                   $toAdd
     * @param array<int, int>                   $toRemove
     * @param callable(int): array<string, int> $buildParams
     */
    private function executeDiffSync(array $toAdd, array $toRemove, callable $buildParams): void
    {
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $tableName = SqlIdentifierValidator::quote($this->getTableName());
            if ($toRemove !== []) {
                $delStmt = $this->pdo->prepare("DELETE FROM {$tableName} " . self::WHERE_MEMBERSHIP_CLAUSE);
                foreach ($toRemove as $id) {
                    $delStmt->execute($buildParams($id));
                }
                $delStmt->closeCursor();
            }
            if ($toAdd !== []) {
                $verb = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite'
                    ? 'INSERT OR IGNORE INTO'
                    : 'INSERT IGNORE INTO';
                $insStmt = $this->pdo->prepare(
                    "{$verb} {$tableName} (`user_id`, `structure_id`) " . self::INSERT_VALUES_CLAUSE
                );
                foreach ($toAdd as $id) {
                    $insStmt->execute($buildParams($id));
                }
                $insStmt->closeCursor();
            }
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            self::clearMembershipCache();
        } catch (Exception $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
