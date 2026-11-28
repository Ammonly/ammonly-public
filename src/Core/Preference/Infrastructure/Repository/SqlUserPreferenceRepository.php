<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Model\UserPreference;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use JsonException;
use PDO;
use PDOStatement;

/**
 * SQL Implementation of UserPreferenceRepositoryInterface with atomic upserts.
 *
 * @package App\Core\Preference\Infrastructure\Repository
 */
final class SqlUserPreferenceRepository implements UserPreferenceRepositoryInterface
{
    private const string PARAM_USER_ID = ':user_id';
    private const string TABLE_SUFFIX = 'core_user_preference_records';

    /** @var array<string, mixed> In-memory cache map for fast per-request resolution. */
    private array $cache = [];

    /** @var array<int, bool> Tracks whether a user's preferences have been loaded in bulk. */
    private array $loadedUsers = [];

    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->tablePrefix = $resolvedPrefix;
    }

    public function clearCache(): void
    {
        $this->cache = [];
        $this->loadedUsers = [];
    }

    public function save(UserPreference $preference): void
    {
        $scope = $preference->scope;
        $jsonValue = json_encode($preference->value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $quotedTable = $this->quotedTableName();
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver !== 'sqlite' && $this->hasNonNullScopeCoordinates($scope)) {
            $this->executeUpsertInsert($quotedTable, $driver, $scope, $preference->key, $jsonValue);
        } else {
            $this->executeTransactionalUpsert($quotedTable, $driver, $scope, $preference->key, $jsonValue);
        }

        $this->cache[$this->buildCacheKey($scope, $preference->key)] = $preference->value;
    }

    public function findValue(PreferenceScope $scope, string $key): mixed
    {
        $cacheKey = $this->buildCacheKey($scope, $key);
        if (array_key_exists($cacheKey, $this->cache)) {
            return $this->cache[$cacheKey];
        }

        $this->bulkLoadForUser($scope->userId);
        if (array_key_exists($cacheKey, $this->cache)) {
            return $this->cache[$cacheKey];
        }

        $this->cache[$cacheKey] = null;

        return null;
    }

    public function findAllByUser(int $userId, ?string $moduleName = null, ?string $deviceFingerprint = null): array
    {
        $quotedTable = $this->quotedTableName();
        $sql = "SELECT `preference_key`, `preference_value` FROM {$quotedTable} WHERE `user_id` = :user_id";
        $bindings = [[self::PARAM_USER_ID, $userId, PDO::PARAM_INT]];

        if ($moduleName !== null) {
            $sql .= ' AND (`module_name` = :mod OR `module_name` IS NULL)';
            $bindings[] = [':mod', $moduleName, PDO::PARAM_STR];
        }
        if ($deviceFingerprint !== null) {
            $sql .= ' AND (`device_fingerprint` = :dev OR `device_fingerprint` IS NULL)';
            $bindings[] = [':dev', $deviceFingerprint, PDO::PARAM_STR];
        }
        $sql .= ' ORDER BY (`entity_id` IS NOT NULL) ASC, (`entity_type` IS NOT NULL) ASC, '
            . '(`device_fingerprint` IS NOT NULL) ASC, (`module_name` IS NOT NULL) ASC, `id` ASC';

        $stmt = $this->pdo->prepare($sql);
        foreach ($bindings as [$param, $val, $type]) {
            $stmt->bindValue($param, $val, $type);
        }
        $stmt->execute();

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $result[(string) $row['preference_key']] = $this->decodePreferenceValue((string) $row['preference_value']);
        }

        return $result;
    }

    public function deleteByScope(PreferenceScope $scope, ?string $key = null): int
    {
        $quotedTable = $this->quotedTableName();
        $sql = "DELETE FROM {$quotedTable} WHERE `user_id` = :user_id";
        $bindings = [[self::PARAM_USER_ID, $scope->userId, PDO::PARAM_INT]];

        $optionalFilters = [
            ['preference_key', ':key', $key, PDO::PARAM_STR],
            ['module_name', ':mod', $scope->moduleName, PDO::PARAM_STR],
            ['device_fingerprint', ':dev', $scope->deviceFingerprint, PDO::PARAM_STR],
            ['entity_type', ':etype', $scope->entityType, PDO::PARAM_STR],
            ['entity_id', ':eid', $scope->entityId, PDO::PARAM_INT],
        ];
        foreach ($optionalFilters as [$col, $param, $val, $type]) {
            if ($val !== null) {
                $sql .= " AND `{$col}` = {$param}";
                $bindings[] = [$param, $val, $type];
            }
        }

        $stmt = $this->pdo->prepare($sql);
        foreach ($bindings as [$param, $value, $type]) {
            $stmt->bindValue($param, $value, $type);
        }
        $stmt->execute();

        $this->clearCache();

        return $stmt->rowCount();
    }

    public function deleteByUserIds(array $userIds): int
    {
        $filtered = array_values(array_filter(
            $userIds,
            static fn(mixed $id): bool => is_int($id) && $id > 0
        ));
        if ($filtered === []) {
            return 0;
        }

        $quotedTable = $this->quotedTableName();
        $inPlaceholders = implode(',', array_fill(0, count($filtered), '?'));
        $stmt = $this->pdo->prepare("DELETE FROM {$quotedTable} WHERE `user_id` IN ({$inPlaceholders})");
        $stmt->execute($filtered);

        $this->clearCache();

        return $stmt->rowCount();
    }

    private function quotedTableName(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . self::TABLE_SUFFIX);
    }

    private function hasNonNullScopeCoordinates(PreferenceScope $scope): bool
    {
        return $scope->deviceFingerprint !== null
            && $scope->moduleName !== null
            && $scope->entityType !== null
            && $scope->entityId !== null;
    }

    private function executeUpsertInsert(
        string $quotedTable,
        string $driver,
        PreferenceScope $scope,
        string $key,
        string $jsonValue
    ): void {
        $nowExpr = $driver === 'sqlite' ? 'CURRENT_TIMESTAMP' : 'NOW(6)';
        $upsertTail = $driver === 'sqlite'
            ? ''
            : ' ON DUPLICATE KEY UPDATE `preference_value` = VALUES(`preference_value`), `updated_at` = NOW(6)';
        $sql = "INSERT INTO {$quotedTable} ("
            . '`user_id`, `device_fingerprint`, `module_name`, `entity_type`, `entity_id`, '
            . '`preference_key`, `preference_value`, `created_at`, `updated_at`'
            . ') VALUES ('
            . ':user_id, :device_fingerprint, :module_name, :entity_type, :entity_id, '
            . ":preference_key, :preference_value, {$nowExpr}, {$nowExpr}){$upsertTail}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(self::PARAM_USER_ID, $scope->userId, PDO::PARAM_INT);
        $this->bindNullable($stmt, ':device_fingerprint', $scope->deviceFingerprint, PDO::PARAM_STR);
        $this->bindNullable($stmt, ':module_name', $scope->moduleName, PDO::PARAM_STR);
        $this->bindNullable($stmt, ':entity_type', $scope->entityType, PDO::PARAM_STR);
        $this->bindNullable($stmt, ':entity_id', $scope->entityId, PDO::PARAM_INT);
        $stmt->bindValue(':preference_key', $key, PDO::PARAM_STR);
        $stmt->bindValue(':preference_value', $jsonValue, PDO::PARAM_STR);
        $stmt->execute();
    }

    private function executeTransactionalUpsert(
        string $quotedTable,
        string $driver,
        PreferenceScope $scope,
        string $key,
        string $jsonValue
    ): void {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $existingId = $this->findExistingScopedRowId($quotedTable, $driver, $scope, $key);
            if ($existingId !== null) {
                $nowExpr = $driver === 'sqlite' ? 'CURRENT_TIMESTAMP' : 'NOW(6)';
                $sql = "UPDATE {$quotedTable} SET `preference_value` = :val, `updated_at` = {$nowExpr} "
                    . 'WHERE `id` = :id';
                $stmt = $this->pdo->prepare($sql);
                $stmt->bindValue(':val', $jsonValue, PDO::PARAM_STR);
                $stmt->bindValue(':id', $existingId, PDO::PARAM_INT);
                $stmt->execute();
            } else {
                $this->executeUpsertInsert($quotedTable, $driver, $scope, $key, $jsonValue);
            }
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function findExistingScopedRowId(
        string $quotedTable,
        string $driver,
        PreferenceScope $scope,
        string $key
    ): ?int {
        $eqOp = $driver === 'sqlite' ? 'IS' : '<=>';
        $lockClause = $driver === 'sqlite' ? '' : ' FOR UPDATE';
        $sql = "SELECT `id` FROM {$quotedTable} "
            . 'WHERE `user_id` = :user_id AND `preference_key` = :key '
            . "AND `device_fingerprint` {$eqOp} :dev AND `module_name` {$eqOp} :mod "
            . "AND `entity_type` {$eqOp} :etype AND `entity_id` {$eqOp} :eid "
            . "ORDER BY `id` DESC LIMIT 1{$lockClause}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(self::PARAM_USER_ID, $scope->userId, PDO::PARAM_INT);
        $stmt->bindValue(':key', $key, PDO::PARAM_STR);
        $this->bindNullable($stmt, ':dev', $scope->deviceFingerprint, PDO::PARAM_STR);
        $this->bindNullable($stmt, ':mod', $scope->moduleName, PDO::PARAM_STR);
        $this->bindNullable($stmt, ':etype', $scope->entityType, PDO::PARAM_STR);
        $this->bindNullable($stmt, ':eid', $scope->entityId, PDO::PARAM_INT);
        $stmt->execute();

        $existingId = $stmt->fetchColumn();

        return ($existingId !== false && $existingId !== null) ? (int) $existingId : null;
    }

    private function bindNullable(PDOStatement $stmt, string $param, string|int|null $value, int $nonNullType): void
    {
        $stmt->bindValue($param, $value, $value === null ? PDO::PARAM_NULL : $nonNullType);
    }

    private function bulkLoadForUser(int $userId): void
    {
        if (isset($this->loadedUsers[$userId])) {
            return;
        }
        $this->loadedUsers[$userId] = true;
        if ($userId <= 0) {
            return;
        }

        try {
            $quotedTable = $this->quotedTableName();
            $sql = 'SELECT `device_fingerprint`, `module_name`, `entity_type`, `entity_id`, '
                . "`preference_key`, `preference_value` FROM {$quotedTable} "
                . 'WHERE `user_id` = :user_id ORDER BY `id` ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
            $stmt->execute();

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $this->cacheLoadedPreferenceRow($userId, $row);
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /** @param array<string, mixed> $row */
    private function cacheLoadedPreferenceRow(int $userId, array $row): void
    {
        if (!isset($row['preference_key'])) {
            return;
        }
        $key = (string) $row['preference_key'];
        $dev = ($row['device_fingerprint'] ?? null) !== null ? (string) $row['device_fingerprint'] : '_';
        $mod = ($row['module_name'] ?? null) !== null ? (string) $row['module_name'] : '_';
        $et = ($row['entity_type'] ?? null) !== null ? (string) $row['entity_type'] : '_';
        $eid = ($row['entity_id'] ?? null) !== null ? (string) $row['entity_id'] : '_';
        $this->cache["{$userId}:{$dev}:{$mod}:{$et}:{$eid}:{$key}"] = $this->decodePreferenceValue(
            (string) ($row['preference_value'] ?? '')
        );
    }

    private function decodePreferenceValue(string $rawVal): mixed
    {
        try {
            return json_decode($rawVal, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $rawVal;
        }
    }

    private function buildCacheKey(PreferenceScope $scope, string $key): string
    {
        $dev = $scope->deviceFingerprint ?? '_';
        $mod = $scope->moduleName ?? '_';
        $et = $scope->entityType ?? '_';
        $eid = (string) ($scope->entityId ?? '_');

        return "{$scope->userId}:{$dev}:{$mod}:{$et}:{$eid}:{$key}";
    }
}
