<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Identity\Profiles\Domain\Model\FieldPermissionType;
use App\Modules\Panel\Identity\Profiles\Domain\Model\ProfileFieldPermission;
use PDO;

/**
 * SQL Repository for querying and modifying profile field-level access permissions.
 *
 * @package App\Modules\Panel\Identity\Profiles\Infrastructure\Repository
 */
final class SqlProfileFieldPermissionRepository implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 128;
    private const string SQL_UPDATE_TS = '`updated_at` = CURRENT_TIMESTAMP(6)';

    /** @var array<string, array<string, ProfileFieldPermission>> */
    private static array $preloadedFieldsCache = [];

    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public static function clearCache(): void
    {
        self::$preloadedFieldsCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /**
     * Retrieves field permissions for a profile, optionally scoped to a module.
     *
     * @return array<string, ProfileFieldPermission>
     */
    public function getFieldPermissions(int $profileId, ?string $moduleName = null): array
    {
        $table = $this->tablePrefix . 'core_profile_fields';
        $isFullProfile = $moduleName === null || $moduleName === '';
        $cacheKey = spl_object_id($this->pdo) . ":{$table}:{$profileId}";
        if ($isFullProfile && BoundedLruMap::has(self::$preloadedFieldsCache, $cacheKey)) {
            /** @var array<string, ProfileFieldPermission> */
            return BoundedLruMap::get(self::$preloadedFieldsCache, $cacheKey);
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasTierCol = SqlProfileMfaPermissionHelper::hasTierIdColumn($this->pdo, $table);
        $preferredTierId = $hasTierCol ? (new TierPrefixResolver())->resolveTier($this->tablePrefix)->tierId() : null;
        $tierSelect = $hasTierCol ? ', `tier_id`' : '';
        $sql = "SELECT `profile_id`, `module_name`, `field_key`, `permission`{$tierSelect} "
            . "FROM {$quotedTable} WHERE `profile_id` = :pid";
        $params = [':pid' => $profileId];
        if (!$isFullProfile) {
            $sql .= ' AND `module_name` = :mod';
            $params[':mod'] = $moduleName;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        $matchedTier = [];
        foreach ($rows as $row) {
            $key = $row['module_name'] . '.' . $row['field_key'];
            $isNativeTier = $preferredTierId !== null && (int) ($row['tier_id'] ?? 0) === $preferredTierId;
            if (($matchedTier[$key] ?? false) && !$isNativeTier) {
                continue;
            }
            if ($isNativeTier) {
                $matchedTier[$key] = true;
            }
            $permType = FieldPermissionType::tryFrom((string) $row['permission']) ?? FieldPermissionType::HIDE;
            $result[$key] = new ProfileFieldPermission(
                profileId: (int) $row['profile_id'],
                moduleName: (string) $row['module_name'],
                fieldKey: (string) $row['field_key'],
                permission: $permType,
            );
        }
        if ($isFullProfile) {
            BoundedLruMap::put(self::$preloadedFieldsCache, $cacheKey, $result, self::MAX_CACHE_ENTRIES, self::class);
        }

        return $result;
    }

    /**
     * Retrieves a single field permission type, serving from preloaded memory map when warm.
     */
    public function getFieldPermission(int $profileId, string $moduleName, string $fieldKey): FieldPermissionType
    {
        $table = $this->tablePrefix . 'core_profile_fields';
        $cacheKey = spl_object_id($this->pdo) . ":{$table}:{$profileId}";
        if (BoundedLruMap::has(self::$preloadedFieldsCache, $cacheKey)) {
            /** @var array<string, ProfileFieldPermission> $map */
            $map = BoundedLruMap::get(self::$preloadedFieldsCache, $cacheKey);
            $entry = $map["{$moduleName}.{$fieldKey}"] ?? null;
            return $entry !== null ? $entry->permission : FieldPermissionType::HIDE;
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasTierCol = SqlProfileMfaPermissionHelper::hasTierIdColumn($this->pdo, $table);
        $sql = $hasTierCol
            ? "SELECT `permission` FROM {$quotedTable} WHERE `profile_id` = :pid AND `module_name` = :mod "
                . 'AND `field_key` = :fld ORDER BY CASE WHEN `tier_id` = :tid THEN 0 ELSE 1 END ASC LIMIT 1'
            : "SELECT `permission` FROM {$quotedTable} "
                . 'WHERE `profile_id` = :pid AND `module_name` = :mod AND `field_key` = :fld LIMIT 1';
        $params = $hasTierCol
            ? [
                ':pid' => $profileId,
                ':mod' => $moduleName,
                ':fld' => $fieldKey,
                ':tid' => (new TierPrefixResolver())->resolveTier($this->tablePrefix)->tierId(),
            ]
            : [':pid' => $profileId, ':mod' => $moduleName, ':fld' => $fieldKey];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $val = $stmt->fetchColumn();

        return is_string($val)
            ? (FieldPermissionType::tryFrom($val) ?? FieldPermissionType::HIDE)
            : FieldPermissionType::HIDE;
    }

    /**
     * Sets permission for a specific field.
     */
    public function setFieldPermission(
        int                 $profileId,
        string              $moduleName,
        string              $fieldKey,
        FieldPermissionType $permission
    ): void {
        self::clearCache();
        $tierId = (new TierPrefixResolver())->resolveTier($this->tablePrefix)->tierId();
        $quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_profile_fields');
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $cols = '(`profile_id`, `tier_id`, `module_name`, `field_key`, `permission`)';
        $sql = $isSqlite
            ? "INSERT OR REPLACE INTO {$quotedTable} {$cols} VALUES (:pid, :tid, :mod, :fld, :perm)"
            : "INSERT INTO {$quotedTable} {$cols} VALUES (:pid, :tid, :mod, :fld, :perm) "
                . 'ON DUPLICATE KEY UPDATE `permission` = VALUES(`permission`), ' . self::SQL_UPDATE_TS;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':pid'  => $profileId,
            ':tid'  => $tierId,
            ':mod'  => $moduleName,
            ':fld'  => $fieldKey,
            ':perm' => $permission->value,
        ]);
    }

    /**
     * Sets uniform permission for all active fields in a module.
     */
    public function bulkSetFieldPermissions(
        int                 $profileId,
        string              $moduleName,
        FieldPermissionType $permission
    ): void {
        self::clearCache();
        $tierId = (new TierPrefixResolver())->resolveTier($this->tablePrefix)->tierId();
        $fieldsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_profile_fields');
        $coreFieldsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $modulesTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');

        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        $sql = "{$verb} {$fieldsTable} (`profile_id`, `tier_id`, `module_name`, `field_key`, `permission`) "
            . 'SELECT :pid, :tid, :mod, f.`field_key`, :perm '
            . "FROM {$coreFieldsTable} f "
            . "JOIN {$modulesTable} m ON m.`id` = f.`module_id` "
            . 'WHERE m.`name` = :mod2 AND f.`special_access` = 1'
            . ($isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `permission` = VALUES(`permission`), ' . self::SQL_UPDATE_TS);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':pid'  => $profileId,
            ':tid'  => $tierId,
            ':mod'  => $moduleName,
            ':perm' => $permission->value,
            ':mod2' => $moduleName,
        ]);
    }
}
