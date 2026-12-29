<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Identity\Profiles\Domain\Model\FieldPermissionType;
use App\Modules\Panel\Identity\Profiles\Domain\Model\PermissionProfile;
use App\Modules\Panel\Identity\Profiles\Domain\Model\ProfileModulePermission;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Exception;
use PDO;

/** SQL Profile Permission Repository with PDO-scoped bounded runtime caches and MFA step-up support. */
final class SqlProfilePermissionRepository implements
    ProfilePermissionRepositoryInterface,
    ProfileMfaPermissionRepositoryInterface,
    ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 128;
    private const string SQL_UPDATE_TS = '`updated_at` = CURRENT_TIMESTAMP(6)';
    private const string SQL_MODULE_COLS =
        '(`profile_id`, `tier_id`, `module_name`, `can_view`, `can_create`, `can_edit`, `can_delete`) ';

    /** @var array<string, bool> */
    private static array $actionCache = [];
    /** @var array<string, array<string, ProfileModulePermission>> */
    private static array $modulePermissionsCache = [];
    /** @var array<string, PermissionProfile|null> */
    private static array $profileCache = [];
    private static int $inProcessMutationEpoch = 0;

    public static function getInProcessMutationEpoch(): int { return self::$inProcessMutationEpoch; }

    private readonly string $tablePrefix;
    private readonly int $tierId;
    private readonly SqlProfileFieldPermissionRepository $fieldRepo;
    private readonly SqlProfileActionPermissionRepository $actionRepo;

    public function __construct(
        private readonly PDO $pdo,
        ?SqlProfileFieldPermissionRepository $fieldRepo = null,
        private readonly ?string $profilesTable = null,
        ?string $tablePrefix = null,
        ?SqlProfileActionPermissionRepository $actionRepo = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tierId = (new TierPrefixResolver())->resolveTier($this->tablePrefix)->tierId();
        $this->fieldRepo = $fieldRepo ?? new SqlProfileFieldPermissionRepository($this->pdo, $this->tablePrefix);
        $this->actionRepo = $actionRepo ?? new SqlProfileActionPermissionRepository($this->pdo, $this->tablePrefix);
    }

    public static function clearCache(): void
    {
        self::$inProcessMutationEpoch++;
        self::$actionCache = [];
        self::$modulePermissionsCache = [];
        self::$profileCache = [];
        SqlProfileFieldPermissionRepository::clearCache();
        SqlProfileActionPermissionRepository::clearCache();
    }

    public static function resetMemoryState(): void { self::clearCache(); }

    public function getProfile(int $profileId): ?PermissionProfile
    {
        $tbl = $this->resolveProfilesTable();
        $cacheKey = spl_object_id($this->pdo) . ":{$tbl}:{$profileId}";
        if (BoundedLruMap::has(self::$profileCache, $cacheKey)) {
            return BoundedLruMap::get(self::$profileCache, $cacheKey);
        }
        $quotedTbl = SqlIdentifierValidator::quote($tbl);
        $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $tbl, $quotedTbl);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `name`, `code`, `description`, `app_profile`, `status`, `special_access`, '
            . "`created_at`, `updated_at`, `created_by`, `owner`, {$coSelect} "
            . "FROM {$quotedTbl} WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $profileId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $entity = $row ? PermissionProfile::fromArray($row) : null;
        BoundedLruMap::put(self::$profileCache, $cacheKey, $entity, self::MAX_CACHE_ENTRIES, self::class);
        return $entity;
    }

    public function getAllProfiles(): array
    {
        $tbl = $this->resolveProfilesTable();
        $quotedTbl = SqlIdentifierValidator::quote($tbl);
        $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $tbl, $quotedTbl);
        $stmt = $this->pdo->query(
            'SELECT `id`, `name`, `code`, `description`, `app_profile`, `status`, `special_access`, '
            . "`created_at`, `updated_at`, `created_by`, `owner`, {$coSelect} "
            . "FROM {$quotedTbl} WHERE `status` = 'active' AND `special_access` = 1 ORDER BY `id` ASC"
        );
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return array_map(static fn(array $r): PermissionProfile => PermissionProfile::fromArray($r), $rows);
    }

    public function getModulePermissions(int $profileId): array
    {
        $table = $this->tablePrefix . 'core_profile_modules';
        $cacheKey = spl_object_id($this->pdo) . ":{$table}:{$profileId}";
        $cached = BoundedLruMap::get(self::$modulePermissionsCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $result = SqlProfileMfaPermissionHelper::fetchModulePermissions($this->pdo, $table, $profileId, $this->tierId);
        BoundedLruMap::put(self::$modulePermissionsCache, $cacheKey, $result, self::MAX_CACHE_ENTRIES, self::class);
        return $result;
    }

    public function getFieldPermissions(int $profileId, ?string $moduleName = null): array
    {
        return $this->fieldRepo->getFieldPermissions($profileId, $moduleName);
    }

    public function canViewModule(int $profileId, string $moduleName): bool
    {
        return $this->checkModuleAction($profileId, $moduleName, 'can_view');
    }
    public function canCreateInModule(int $profileId, string $moduleName): bool
    {
        return $this->checkModuleAction($profileId, $moduleName, 'can_create');
    }
    public function canEditInModule(int $profileId, string $moduleName): bool
    {
        return $this->checkModuleAction($profileId, $moduleName, 'can_edit');
    }
    public function canDeleteInModule(int $profileId, string $moduleName): bool
    {
        return $this->checkModuleAction($profileId, $moduleName, 'can_delete');
    }
    public function getFieldPermission(int $profileId, string $moduleName, string $fieldKey): FieldPermissionType
    {
        return $this->fieldRepo->getFieldPermission($profileId, $moduleName, $fieldKey);
    }

    public function setModulePermission(
        int $profileId, string $moduleName, bool $canView, bool $canCreate, bool $canEdit, bool $canDelete
    ): void {
        self::clearCache();
        $this->pdo->prepare($this->resolveModuleUpsertSql())->execute([
            ':pid' => $profileId, ':tid' => $this->tierId, ':mod' => $moduleName,
            ':v' => (int) $canView, ':c' => (int) $canCreate, ':e' => (int) $canEdit, ':d' => (int) $canDelete,
        ]);
    }

    public function setModuleMfaPermissions(
        int $profileId, string $moduleName, bool $mfaCreate, bool $mfaEdit, bool $mfaDelete
    ): void {
        self::clearCache();
        SqlProfileMfaPermissionHelper::updateModuleMfaFlags(
            $this->pdo, $this->tablePrefix . 'core_profile_modules', $profileId, $this->tierId, $moduleName,
            ['create' => $mfaCreate, 'edit' => $mfaEdit, 'delete' => $mfaDelete]
        );
    }

    public function requiresMfaForModuleOperation(int $profileId, string $moduleName, string $operation): bool
    {
        return ($this->getModulePermissions($profileId)[$moduleName] ?? null)
            ?->requiresMfaForOperation($operation) ?? false;
    }

    public function bulkSetModulePermission(int $profileId, string $action, bool $value): void
    {
        self::clearCache();
        $allowed = ['view' => 'can_view', 'create' => 'can_create', 'edit' => 'can_edit', 'delete' => 'can_delete'];
        $column = $allowed[$action] ?? 'can_view';
        $intVal = (int) $value;
        $modulesTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_profile_modules');
        $coreModulesTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');

        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $tsExpr = $isSqlite ? '`updated_at` = CURRENT_TIMESTAMP' : self::SQL_UPDATE_TS;
        $this->pdo->prepare("UPDATE {$modulesTable} SET `{$column}` = :val, {$tsExpr} WHERE `profile_id` = :pid")
            ->execute([':val' => $intVal, ':pid' => $profileId]);

        [$vDef, $cDef, $eDef, $dDef] = [
            $column === 'can_view' ? ':val' : '0', $column === 'can_create' ? ':val' : '0',
            $column === 'can_edit' ? ':val' : '0', $column === 'can_delete' ? ':val' : '0',
        ];
        $insSql = $isSqlite
            ? "INSERT OR IGNORE INTO {$modulesTable} " . self::SQL_MODULE_COLS
                . "SELECT :pid, :tid, `name`, {$vDef}, {$cDef}, {$eDef}, {$dDef} "
                . "FROM {$coreModulesTable} WHERE `is_active` = 1"
            : "INSERT INTO {$modulesTable} " . self::SQL_MODULE_COLS
                . "SELECT :pid, :tid, `name`, {$vDef}, {$cDef}, {$eDef}, {$dDef} "
                . "FROM {$coreModulesTable} WHERE `is_active` = 1 "
                . "ON DUPLICATE KEY UPDATE `{$column}` = :val2, " . self::SQL_UPDATE_TS;
        $insParams = $isSqlite
            ? [':pid' => $profileId, ':tid' => $this->tierId, ':val' => $intVal]
            : [':pid' => $profileId, ':tid' => $this->tierId, ':val' => $intVal, ':val2' => $intVal];
        $this->pdo->prepare($insSql)->execute($insParams);
    }

    public function setFieldPermission(
        int $profileId, string $moduleName, string $fieldKey, FieldPermissionType $permission
    ): void {
        self::clearCache();
        $this->fieldRepo->setFieldPermission($profileId, $moduleName, $fieldKey, $permission);
    }

    public function bulkSetFieldPermissions(int $profileId, string $moduleName, FieldPermissionType $permission): void
    {
        self::clearCache();
        $this->fieldRepo->bulkSetFieldPermissions($profileId, $moduleName, $permission);
    }

    public function getActionPermissions(int $pid): array { return $this->actionRepo->getActionPermissions($pid); }
    public function getActionMfaRequirements(int $pid): array
    {
        return $this->actionRepo->getActionMfaRequirements($pid);
    }
    public function invalidateCache(int $profileId): void { unset($profileId); self::clearCache(); }

    public function requiresMfaForAction(int $profileId, string $actionName, ?string $moduleName = null): bool
    {
        return $this->actionRepo->requiresMfaForAction($profileId, $actionName, $moduleName);
    }

    public function canActionInProfile(int $profileId, string $actionName, ?string $moduleName = null): ?bool
    {
        return $this->actionRepo->canActionInProfile($profileId, $actionName, $moduleName);
    }

    public function setActionPermission(
        int $profileId, string $actionName, ?string $moduleName, bool $isPermitted
    ): void {
        self::clearCache();
        $this->actionRepo->setActionPermission($profileId, $actionName, $moduleName, $isPermitted);
    }

    public function setActionMfaPermission(
        int $profileId, string $actionName, ?string $moduleName, bool $requireMfa
    ): void {
        self::clearCache();
        $this->actionRepo->setActionMfaPermission($profileId, $actionName, $moduleName, $requireMfa);
    }

    public function saveMatrix(int $profileId, array $modules, array $fields, array $actions = []): void
    {
        self::clearCache();
        $this->pdo->beginTransaction();
        try {
            if (!empty($modules)) {
                $modTable = $this->tablePrefix . 'core_profile_modules';
                $stmtMod = $this->pdo->prepare(
                    SqlProfileMfaPermissionHelper::buildModuleMatrixUpsertSql($this->pdo, $modTable)
                );
                foreach ($modules as $m) {
                    $stmtMod->execute(SqlProfileMfaPermissionHelper::buildModuleMatrixUpsertParams(
                        $this->pdo, $modTable, $profileId, $this->tierId, $m
                    ));
                }
            }
            if (!empty($fields)) {
                $stmtFld = $this->pdo->prepare($this->resolveFieldUpsertSql());
                foreach ($fields as $f) {
                    $perm = $f['permission'] instanceof FieldPermissionType
                        ? $f['permission']->value
                        : (string) ($f['permission'] ?? 'hide');
                    $stmtFld->execute([
                        ':pid' => $profileId, ':tid' => $this->tierId, ':mod' => (string) ($f['module_name'] ?? ''),
                        ':fld' => (string) ($f['field_key'] ?? ''), ':perm' => $perm,
                    ]);
                }
            }
            if (!empty($actions)) {
                $this->actionRepo->saveActions($profileId, $actions);
            }
            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function copyPermissions(int $sourceProfileId, int $targetProfileId): void
    {
        self::clearCache();
        $this->pdo->beginTransaction();
        try {
            $modTable = $this->tablePrefix . 'core_profile_modules';
            $copyParams = [':target_id' => $targetProfileId, ':tid' => $this->tierId, ':source_id' => $sourceProfileId];
            $this->pdo->prepare(SqlProfileMfaPermissionHelper::buildCopyModulesSql($this->pdo, $modTable))
                ->execute($copyParams);
            $fldTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_profile_fields');
            $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
            $copyFieldsSql = "{$verb} {$fldTable} (`profile_id`, `tier_id`, `module_name`, `field_key`, `permission`) "
                . "SELECT :target_id, :tid, `module_name`, `field_key`, `permission` FROM {$fldTable} "
                . 'WHERE `profile_id` = :source_id'
                . ($isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `permission` = VALUES(`permission`)');
            $this->pdo->prepare($copyFieldsSql)->execute($copyParams);
            $this->actionRepo->copyActions($sourceProfileId, $targetProfileId);
            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function checkModuleAction(int $profileId, string $moduleName, string $column): bool
    {
        $table = $this->tablePrefix . 'core_profile_modules';
        $modMapKey = spl_object_id($this->pdo) . ":{$table}:{$profileId}";
        $preloaded = BoundedLruMap::get(self::$modulePermissionsCache, $modMapKey);
        if (is_array($preloaded)) {
            $perm = $preloaded[$moduleName] ?? null;
            return $perm !== null && match ($column) {
                'can_view' => $perm->canView, 'can_create' => $perm->canCreate,
                'can_edit' => $perm->canEdit, 'can_delete' => $perm->canDelete, default => false,
            };
        }
        $cacheKey = spl_object_id($this->pdo) . ":{$this->tablePrefix}:{$profileId}:{$moduleName}:{$column}";
        if (BoundedLruMap::has(self::$actionCache, $cacheKey)) {
            return (bool) BoundedLruMap::get(self::$actionCache, $cacheKey);
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasTierCol = SqlProfileMfaPermissionHelper::hasTierIdColumn($this->pdo, $table);
        $sql = $hasTierCol
            ? "SELECT `{$column}` FROM {$quotedTable} WHERE `profile_id` = :pid AND `module_name` = :mod "
                . 'ORDER BY CASE WHEN `tier_id` = :tid THEN 0 ELSE 1 END ASC LIMIT 1'
            : "SELECT `{$column}` FROM {$quotedTable} WHERE `profile_id` = :pid AND `module_name` = :mod LIMIT 1";
        $params = $hasTierCol
            ? [':pid' => $profileId, ':mod' => $moduleName, ':tid' => $this->tierId]
            : [':pid' => $profileId, ':mod' => $moduleName];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $val = $stmt->fetchColumn();
        $stmt->closeCursor();
        $allowed = $val !== false && (bool) $val;
        BoundedLruMap::put(self::$actionCache, $cacheKey, $allowed, 512, self::class);

        return $allowed;
    }

    private function resolveModuleUpsertSql(): string
    {
        $quoted = SqlIdentifierValidator::quote($this->tablePrefix . 'core_profile_modules');
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        return $isSqlite
            ? "INSERT OR REPLACE INTO {$quoted} " . self::SQL_MODULE_COLS . 'VALUES (:pid, :tid, :mod, :v, :c, :e, :d)'
            : "INSERT INTO {$quoted} " . self::SQL_MODULE_COLS . 'VALUES (:pid, :tid, :mod, :v, :c, :e, :d) '
                . 'ON DUPLICATE KEY UPDATE `can_view` = VALUES(`can_view`), `can_create` = VALUES(`can_create`), '
                . '`can_edit` = VALUES(`can_edit`), `can_delete` = VALUES(`can_delete`), ' . self::SQL_UPDATE_TS;
    }

    private function resolveFieldUpsertSql(): string
    {
        $quoted = SqlIdentifierValidator::quote($this->tablePrefix . 'core_profile_fields');
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        return $isSqlite
            ? "INSERT OR REPLACE INTO {$quoted} (`profile_id`, `tier_id`, `module_name`, `field_key`, `permission`) "
                . 'VALUES (:pid, :tid, :mod, :fld, :perm)'
            : "INSERT INTO {$quoted} (`profile_id`, `tier_id`, `module_name`, `field_key`, `permission`) "
                . 'VALUES (:pid, :tid, :mod, :fld, :perm) ON DUPLICATE KEY UPDATE `permission` = VALUES(`permission`), '
                . self::SQL_UPDATE_TS;
    }

    private function resolveProfilesTable(): string
    {
        return ($this->profilesTable !== null && $this->profilesTable !== '')
            ? $this->profilesTable : $this->tablePrefix . 'mod_profiles_records';
    }
}
