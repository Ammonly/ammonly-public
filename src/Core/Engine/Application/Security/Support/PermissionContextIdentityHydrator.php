<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Hydrates authoritative DB identity and organizational structure membership for PermissionContextFactory.
 */
final class PermissionContextIdentityHydrator implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 256;

    /** @var array<string, list<int>> Bounded cache for user structure IDs keyed by "{pdo}:{tier}:{userId}". */
    private static array $structureCache = [];

    /**
     * @var array<string, array<string, int|bool|string|null>> Bounded identity cache keyed by "{pdo}:{tier}:{userId}".
     */
    private static array $profileCache = [];

    public static function clearCache(): void
    {
        self::$structureCache = [];
        self::$profileCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /**
     * Loads authoritative user structure IDs for the active tier.
     *
     * @return list<int>
     */
    public function loadUserStructureIds(?PDO $pdo, AppTier $tier, int $userId): array
    {
        if ($pdo === null || $userId <= 0) {
            return [];
        }
        $cacheKey = spl_object_id($pdo) . ':' . $tier->value . ':' . $userId;
        $cached = BoundedLruMap::get(self::$structureCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $ids = $this->queryUserStructureIds($pdo, $tier, $userId);
        BoundedLruMap::put(self::$structureCache, $cacheKey, $ids, self::MAX_CACHE_ENTRIES, self::class);

        return $ids;
    }

    /**
     * Loads authoritative identity columns from the active tier's users table.
     *
     * @return array<string, int|bool|string|null>
     */
    public function loadUserIdentity(?PDO $pdo, AppTier $tier, int $userId): array
    {
        if ($pdo === null || $userId <= 0) {
            return [];
        }
        $cacheKey = spl_object_id($pdo) . ':' . $tier->value . ':' . $userId;
        $cached = BoundedLruMap::get(self::$profileCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $userData = $this->queryUserIdentity($pdo, $tier, $userId);
        if (($userData['query_failed'] ?? false) !== true) {
            BoundedLruMap::put(self::$profileCache, $cacheKey, $userData, self::MAX_CACHE_ENTRIES, self::class);
        }

        return $userData;
    }

    /** @return list<int> */
    private function queryUserStructureIds(PDO $pdo, AppTier $tier, int $userId): array
    {
        $table = SqlIdentifierValidator::quote($tier->prefix() . 'rel_users_structure');
        try {
            $stmt = $pdo->prepare("SELECT `structure_id` FROM {$table} WHERE `user_id` = :u");
            if ($stmt === false) {
                return [];
            }
            $stmt->execute([':u' => $userId]);
            /** @var array<int, int|string> $col */
            $col = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt->closeCursor();

            return array_values(array_map('intval', $col));
        } catch (\Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    /** @return array<string, int|bool|string|null> */
    private function queryUserIdentity(PDO $pdo, AppTier $tier, int $userId): array
    {
        $row = $this->fetchUserRecordRow($pdo, $tier->usersTable(), $userId);
        if ($row === false) {
            return $this->defaultUserData(true);
        }
        if ($row === null) {
            return [
                ...$this->defaultUserData(false),
                'user_missing'   => true,
                'special_access' => 0,
            ];
        }

        return $this->normalizeRow($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, int|bool|string|null>
     */
    private function normalizeRow(array $row): array
    {
        $data = [
            'found'        => true,
            'profile_id'   => $this->normalizePositiveIntOrZero($row['profile_id'] ?? null),
            'access_id'    => $this->normalizePositiveIntOrZero($row['access_id'] ?? null),
            'structure_id' => null,
            'parent_id'    => isset($row['parent_id']) && is_numeric($row['parent_id'])
                ? (int) $row['parent_id']
                : null,
            'email'        => isset($row['email']) && is_string($row['email']) ? strtolower(trim($row['email'])) : null,
            'status'       => isset($row['status']) && is_string($row['status']) ? trim($row['status']) : null,
        ];
        if (array_key_exists('is_superuser', $row)) {
            $data['is_superuser'] = (bool) $row['is_superuser'];
        }
        if (array_key_exists('special_access', $row) && $row['special_access'] !== null) {
            $data['special_access'] = (int) $row['special_access'];
        }
        if (array_key_exists('company_id', $row)) {
            $data['company_id'] = ($row['company_id'] !== null && (int) $row['company_id'] > 0)
                ? (int) $row['company_id']
                : null;
        }

        return $data;
    }

    private function normalizePositiveIntOrZero(mixed $raw): int
    {
        return ($raw !== null && is_numeric($raw) && (int) $raw > 0) ? (int) $raw : 0;
    }

    /** @return array<string, mixed>|null|false */
    private function fetchUserRecordRow(PDO $pdo, string $tableName, int $userId): array|null|false
    {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $withCompany = "SELECT `is_superuser`, `special_access`, `profile_id`, `access_id`, `company_id`, "
            . "`parent_id`, `email`, `status` FROM {$quotedTable} WHERE `id` = :u LIMIT 1";
        $withoutCompany = "SELECT `is_superuser`, `special_access`, `profile_id`, `access_id`, `parent_id`, "
            . "`email`, `status` FROM {$quotedTable} WHERE `id` = :u LIMIT 1";
        $shopWithCompany = "SELECT `is_superuser`, `special_access`, `profile_id`, `access_id`, `company_id`, "
            . "`email`, `status` FROM {$quotedTable} WHERE `id` = :u LIMIT 1";
        $shopWithoutCompany = "SELECT `is_superuser`, `special_access`, `profile_id`, `access_id`, "
            . "`email`, `status` FROM {$quotedTable} WHERE `id` = :u LIMIT 1";
        if (str_starts_with($tableName, AppTier::shop()->prefix())) {
            $queries = [$shopWithCompany, $shopWithoutCompany, $withCompany, $withoutCompany];
        } elseif (str_starts_with($tableName, AppTier::panel()->prefix())) {
            $queries = [$withoutCompany, $withCompany, $shopWithoutCompany, $shopWithCompany];
        } else {
            $queries = [$withCompany, $withoutCompany, $shopWithCompany, $shopWithoutCompany];
        }
        $queries[] = "SELECT `profile_id`, `access_id`, `parent_id`, `email`, `status` "
            . "FROM {$quotedTable} WHERE `id` = :u LIMIT 1";
        $queries[] = "SELECT `profile_id`, `access_id`, `parent_id` FROM {$quotedTable} WHERE `id` = :u LIMIT 1";
        $queries[] = "SELECT `profile_id` FROM {$quotedTable} WHERE `id` = :u LIMIT 1";

        foreach ($queries as $sql) {
            $row = $this->tryFetchRow($pdo, $sql, $userId);
            if ($row !== false) {
                return $row;
            }
        }

        return false;
    }

    /**
     * Executes one schema-adaptive SELECT query; returns `false` on schema error so fallback query can run.
     *
     * @return array<string, mixed>|null|false
     */
    private function tryFetchRow(PDO $pdo, string $sql, int $userId): array|null|false
    {
        try {
            $stmt = $pdo->prepare($sql);
            if ($stmt === false) {
                return false;
            }
            $stmt->execute([':u' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $col = $stmt->fetchColumn();
                $row = ($col !== false && $col !== null) ? ['profile_id' => $col] : null;
            }
            $stmt->closeCursor();

            return is_array($row) ? $row : null;
        } catch (\Exception $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg, '42S22') && !str_contains(strtolower($msg), 'no such column')) {
                error_log($msg);
            }

            return false;
        }
    }

    /** @return array<string, int|bool|string|null> */
    private function defaultUserData(bool $queryFailed = false): array
    {
        return [
            'found'        => false,
            'query_failed' => $queryFailed,
            'is_superuser' => false,
            'profile_id'   => 0,
            'access_id'    => 0,
            'structure_id' => null,
            'parent_id'    => null,
            'email'        => null,
            'status'       => null,
        ];
    }
}
