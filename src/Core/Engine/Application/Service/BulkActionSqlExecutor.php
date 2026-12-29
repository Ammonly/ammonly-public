<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Repository\SqlEngineBulkAndConversionRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;

/** Executes low-level SQL updates, status mutations, and hard deletes for bulk operations. */
final class BulkActionSqlExecutor implements ResettableCacheInterface
{
    public const int DEFAULT_BULK_LIMIT = 100;
    private const int MAX_COLUMN_CACHE = 256;
    private const int MAX_LIMIT_CACHE = 32;
    private const string APCU_EPOCH_KEY = 'ammonly_bulk_exec_epoch';

    /** @var list<string> Security-sensitive and system columns forbidden in mass `bulk_edit` dictionaries. */
    public const array PROTECTED_BULK_COLUMNS = [
        'id', 'created_at', 'created_by', 'updated_at', 'updated_by', 'is_system',
        'owner', 'co_owners', 'is_locked',
        'is_superuser', 'password_hash', 'mfa_secret', 'mfa_backup_codes',
        'profile_id', 'access_id', 'tier_id', 'company_id', 'special_access',
        'record_status', 'session_token', 'remember_token', 'api_key', 'key_hash',
    ];

    /** @var array<string, array<string, bool>> Bounded L1 cache of lowercase columns per table. */
    private static array $columnsCache = [];

    /** @var array<string, int> Bounded L1 cache of bulk edit limits per PDO+prefix. */
    private static array $limitCache = [];

    private string $tablePrefix;

    /** @param PDO|null $pdo @param string|null $tablePrefix */
    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** Clears table column and limit caches across L1 memory and APCu epoch. */
    public static function clearCache(): void
    {
        self::$columnsCache = [];
        self::$limitCache = [];
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $rawCur = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
            $cur = is_numeric($rawCur) && (int) $rawCur > 0 ? (int) $rawCur : 1;
            apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
        }
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /** Resolves configured default bulk edit limit from settings table with L1 + epoch-keyed APCu cache. */
    public function getBulkEditLimit(): int
    {
        if ($this->pdo === null) {
            return self::DEFAULT_BULK_LIMIT;
        }
        $l1Key = spl_object_id($this->pdo) . ':' . $this->tablePrefix;
        $apcuKey = $this->resolveApcuKey('limit:' . $this->tablePrefix);
        $cached = BoundedLruMap::get(self::$limitCache, $l1Key) ?? $this->readApcuPositiveInt($apcuKey);
        if (is_int($cached)) {
            BoundedLruMap::put(self::$limitCache, $l1Key, $cached, self::MAX_LIMIT_CACHE, self::class);

            return $cached;
        }

        $limit = (new SqlEngineBulkAndConversionRepository($this->pdo))->fetchBulkEditLimitSetting(
            $this->tablePrefix . 'core_settings_records',
            self::DEFAULT_BULK_LIMIT
        );
        BoundedLruMap::put(self::$limitCache, $l1Key, $limit, self::MAX_LIMIT_CACHE, self::class);
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $limit, 300);
        }

        return $limit;
    }

    private function readApcuPositiveInt(?string $apcuKey): ?int
    {
        if ($apcuKey === null || !function_exists('apcu_fetch')) {
            return null;
        }
        $hit = false;
        $val = apcu_fetch($apcuKey, $hit);

        return ($hit && is_int($val) && $val > 0) ? $val : null;
    }

    /** @param array<int, int|string> $targetIds @param array<string, mixed> $updates */
    public function applyActionToRecords(
        string $tableName, string $actionType, array $targetIds, array $updates,
        ?PermissionContext $context = null, ?ModuleMetadata $module = null, ?PermissionGuard $guard = null
    ): int {
        if ($this->pdo === null || $targetIds === []) { return 0; }
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $params = [];
        $setClauses = $this->resolveActionClauses($safeTable, $actionType, $updates, $params);
        $securityParams = [];
        $securityWhere = $this->buildSecurityScopeClause($safeTable, $context, $module, $guard, $securityParams);
        if ($actionType === 'bulk_restore') {
            $accessCol = $this->resolveAccessColumn($safeTable);
            if ($accessCol !== null) {
                $securityWhere .= sprintf(' AND `%s` = ?', $accessCol);
                $securityParams[] = SpecialAccess::ARCHIVED;
            }
        }
        return $setClauses === null
            ? $this->executeHardDelete($safeTable, $targetIds, $securityWhere, $securityParams)
            : $this->executeBulkUpdate($safeTable, $setClauses, $params, $targetIds, $securityWhere, $securityParams);
    }

    /**
     * @param array<int, string>     $setClauses
     * @param array<int, mixed>      $params
     * @param array<int, int|string> $ids
     * @param array<int, mixed>      $secParams
     */
    private function executeBulkUpdate(
        string $tbl, array $setClauses, array $params, array $ids, string $secWhere = '', array $secParams = []
    ): int {
        if ($setClauses === [] || $this->pdo === null) {
            return 0;
        }
        if ($this->hasColumn($tbl, 'updated_at')) {
            $setClauses[] = '`updated_at` = ?';
            $params[] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        }
        $sql = sprintf(
            'UPDATE `%s` SET %s WHERE `id` IN (%s)%s%s',
            $tbl, implode(', ', $setClauses), $this->inPlaceholders($ids), $this->nonSystemSql($tbl), $secWhere
        );

        return (new SqlEngineBulkAndConversionRepository($this->pdo))
            ->applyBulkMutationStatement($sql, array_values([...$params, ...$ids, ...$secParams]));
    }

    /** @param array<string, mixed> $updates @param array<int, mixed> $params @return array<int, string>|null */
    private function resolveActionClauses(string $tbl, string $actionType, array $updates, array &$params): ?array
    {
        $accessCol = $this->resolveAccessColumn($tbl);
        return match ($actionType) {
            'bulk_archive' => $this->resolveStatusClause($tbl, $accessCol, SpecialAccess::ARCHIVED, $params),
            'bulk_restore' => $this->resolveStatusClause($tbl, $accessCol, SpecialAccess::AVAILABLE, $params),
            'bulk_delete'  => $this->resolveDeleteClause($tbl, $accessCol, $params),
            'bulk_edit'    => $this->resolveEditClauses($tbl, $updates, $params),
            default        => throw new InvalidArgumentException(
                sprintf('Unsupported bulk action type "%s"', $actionType)
            ),
        };
    }

    private function resolveAccessColumn(string $tableName): ?string
    {
        if ($this->hasColumn($tableName, 'special_access')) { return 'special_access'; }
        return $this->hasColumn($tableName, 'record_status') ? 'record_status' : null;
    }

    /** @param array<int, mixed> $params @return array<int, string> */
    private function resolveStatusClause(string $tableName, ?string $accessCol, int $status, array &$params): array
    {
        if ($accessCol === null) {
            throw new InvalidArgumentException(sprintf(
                'Table "%s" does not support record statuses (missing special_access or record_status column).',
                $tableName
            ));
        }
        $params[] = $status;
        return ["`{$accessCol}` = ?"];
    }

    /** @param array<int, mixed> $params @return array<int, string>|null */
    private function resolveDeleteClause(string $tableName, ?string $accessCol, array &$params): ?array
    {
        if ($accessCol !== null) {
            $params[] = SpecialAccess::DELETED;
            return ["`{$accessCol}` = ?"];
        }
        if ($this->hasColumn($tableName, 'is_active')) {
            $params[] = 0;
            return ['`is_active` = ?'];
        }
        return null;
    }

    /** @param array<string, mixed> $updates @param array<int, mixed> $params @return array<int, string> */
    private function resolveEditClauses(string $tableName, array $updates, array &$params): array
    {
        $clauses = [];
        foreach ($updates as $column => $value) {
            $colName = (string) $column;
            if (!in_array(strtolower($colName), self::PROTECTED_BULK_COLUMNS, true)
                && SqlIdentifierValidator::isValid($colName) && $this->hasColumn($tableName, $colName)
            ) {
                $clauses[] = "`{$colName}` = ?";
                $params[] = $value;
            }
        }
        return $clauses;
    }

    /** @param array<int, mixed> $securityParams @param-out array<int, mixed> $securityParams */
    private function buildSecurityScopeClause(
        string $tbl, ?PermissionContext $ctx, ?ModuleMetadata $mod, ?PermissionGuard $guard, array &$securityParams
    ): string {
        if ($ctx === null) {
            return '';
        }
        $clauses = [];
        if ($guard === null || !$this->appendHelpdeskScopeClause($tbl, $ctx, $mod, $guard, $clauses, $securityParams)) {
            return ' AND 1 = 0';
        }
        $applyOwner = $mod !== null
            ? $guard->shouldApplyOwnerScope($mod, $ctx)
            : ($ctx->ownerScopeEnabled && !$guard->canTool($ctx, 'bypass_owner_scope'));
        if ($applyOwner && $this->hasColumn($tbl, 'owner')) {
            $clauses[] = $this->buildOwnerAndCoOwnersPredicate($tbl, $ctx, $mod, $securityParams);
        }

        return $clauses !== [] ? ' AND ' . implode(' AND ', $clauses) : '';
    }

    /**
     * @param list<string> $clauses
     * @param array<int, mixed> $securityParams
     * @param-out array<int, mixed> $securityParams
     */
    private function appendHelpdeskScopeClause(
        string $tbl, PermissionContext $ctx, ?ModuleMetadata $mod, PermissionGuard $guard,
        array &$clauses, array &$securityParams
    ): bool {
        $modName = $mod !== null ? $mod->name : '';
        $viewTarget = $modName !== '' ? $modName : 'helpdesk';
        $bypass = !TierAccessPolicy::hasCompanyIsolationForContext($ctx)
            || $guard->canView($ctx, 'all_companies', $viewTarget);
        if ($bypass) {
            return true;
        }
        if ($ctx->actorCompanyId === null || $ctx->actorCompanyId <= 0) {
            return false;
        }
        $tenantCol = CompanyIsolationKeyPolicy::tenantColumn($modName, $this->hasColumn($tbl, 'company_id'));
        if ($tenantCol !== null) {
            $clauses[] = SqlIdentifierValidator::quote($tenantCol) . ' = ?';
            $securityParams[] = $ctx->actorCompanyId;
        }

        return true;
    }

    /** @param array<int, mixed> $secParams @param-out array<int, mixed> $secParams */
    private function buildOwnerAndCoOwnersPredicate(
        string $tbl, PermissionContext $ctx, ?ModuleMetadata $mod, array &$secParams
    ): string {
        $orParts = [];
        $secParams[] = $ctx->actorUserId;
        if ($this->hasColumn($tbl, 'owner_type') && $ctx->actorStructureIds !== []) {
            $structPh = implode(',', array_fill(0, count($ctx->actorStructureIds), '?'));
            $orParts[] = sprintf(
                '(((`owner_type` IS NULL OR `owner_type` = \'user\') AND `owner` = ?) '
                . 'OR (`owner_type` = \'structure\' AND `owner` IN (%s)))',
                $structPh
            );
            foreach ($ctx->actorStructureIds as $sid) {
                $secParams[] = $sid;
            }
        } else {
            $orParts[] = '`owner` = ?';
        }
        $coPred = $this->buildDedicatedCoOwnerTablePredicate($tbl, $ctx, $mod, $secParams);
        return '(' . implode(' OR ', $coPred !== null ? [...$orParts, $coPred] : $orParts) . ')';
    }

    /** @param array<int, mixed> $secParams @param-out array<int, mixed> $secParams */
    private function buildDedicatedCoOwnerTablePredicate(
        string $tbl, PermissionContext $ctx, ?ModuleMetadata $mod, array &$secParams
    ): ?string {
        if ($this->pdo === null || $mod === null) {
            return null;
        }
        $coTable = (new CoOwnerClauseBuilder($this->pdo))->resolveTable($mod);
        if (!SqlIdentifierValidator::isValid($coTable) || !$this->hasColumn($coTable, 'record_id')) {
            return null;
        }
        $modSql = '';
        if (str_ends_with($coTable, 'core_record_co_owners')) {
            $modSql = '`_co_b`.`module_name` = ? AND ';
            $secParams[] = $mod->name;
        }
        $secParams[] = $ctx->actorUserId;

        return sprintf(
            'EXISTS (SELECT 1 FROM `%s` AS `_co_b` WHERE %s`_co_b`.`record_id` = `%s`.`id` '
            . 'AND (`_co_b`.`owner_type` = \'user\' OR `_co_b`.`owner_type` IS NULL) AND `_co_b`.`user_id` = ?)',
            $coTable, $modSql, $tbl
        );
    }

    /** @param array<int, int|string> $ids @param array<int, mixed> $secParams */
    private function executeHardDelete(string $tbl, array $ids, string $secWhere = '', array $secParams = []): int
    {
        if ($this->pdo === null) {
            return 0;
        }
        $sql = sprintf(
            'DELETE FROM `%s` WHERE `id` IN (%s)%s%s',
            $tbl, $this->inPlaceholders($ids), $this->nonSystemSql($tbl), $secWhere
        );

        return (new SqlEngineBulkAndConversionRepository($this->pdo))
            ->applyBulkMutationStatement($sql, array_values([...$ids, ...$secParams]));
    }

    /** @param array<int, int|string> $ids */
    private function inPlaceholders(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    private function nonSystemSql(string $tbl): string
    {
        return $this->hasColumn($tbl, 'is_system') ? ' AND (`is_system` IS NULL OR `is_system` != 1)' : '';
    }

    /** Checks if a column exists in the target table. */
    public function hasColumn(string $tableName, string $columnName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName) || $this->pdo === null) {
            return false;
        }
        $normalizedCol = strtolower($columnName);
        $cacheKey = spl_object_id($this->pdo) . ':' . $tableName;
        $cols = BoundedLruMap::get(self::$columnsCache, $cacheKey);
        if (!is_array($cols)) {
            $cols = $this->loadTableColumns($tableName);
            BoundedLruMap::put(self::$columnsCache, $cacheKey, $cols, self::MAX_COLUMN_CACHE, self::class);
        }

        return $cols[$normalizedCol] ?? false;
    }

    /** @return array<string, bool> */
    private function loadTableColumns(string $tableName): array
    {
        if ($this->pdo === null) {
            return [];
        }
        try {
            $names = array_filter(
                array_map('strtolower', array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName))),
                static fn(string $c): bool => $c !== ''
            );

            return array_fill_keys($names, true);
        } catch (Exception $e) {
            error_log('Failed to load table columns: ' . $e->getMessage());

            return [];
        }
    }

    private function resolveApcuKey(string $suffix): ?string
    {
        if (PHP_SAPI === 'cli' || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return null;
        }
        $rawEpoch = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($rawEpoch) && (int) $rawEpoch > 0 ? (int) $rawEpoch : 1;

        return "ammonly_bulk_exec_v1:{$epoch}:{$suffix}";
    }
}
