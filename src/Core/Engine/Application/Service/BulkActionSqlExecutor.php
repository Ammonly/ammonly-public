<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;

/** Executes low-level SQL updates, status mutations, and hard deletes for bulk operations. */
final class BulkActionSqlExecutor
{
    public const int DEFAULT_BULK_LIMIT = 100;

    /** @var list<string> Security-sensitive and system columns forbidden in mass `bulk_edit` dictionaries. */
    public const array PROTECTED_BULK_COLUMNS = [
        'id', 'created_at', 'created_by', 'updated_at', 'updated_by', 'is_system',
        'owner', 'co_owners', 'is_locked',
        'is_superuser', 'password_hash', 'mfa_secret', 'mfa_backup_codes',
        'profile_id', 'access_id', 'tier_id', 'company_id', 'special_access',
        'record_status', 'session_token', 'remember_token', 'api_key', 'key_hash',
    ];

    /** @var array<string, array<string, bool>> Cache of existing columns per table. */
    private static array $columnsCache = [];

    private string $tablePrefix;

    /** @param PDO|null $pdo @param string|null $tablePrefix */
    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** Clears table column cache. */
    public static function clearCache(): void
    {
        self::$columnsCache = [];
    }

    /** Resolves configured default bulk edit limit from settings table. */
    public function getBulkEditLimit(): int
    {
        if ($this->pdo === null) {
            return self::DEFAULT_BULK_LIMIT;
        }

        try {
            $table = $this->tablePrefix . 'core_settings_records';
            $sql = sprintf('SELECT `setting_value` FROM `%s` WHERE `setting_key` = :k LIMIT 1', $table);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':k' => 'bulk_edit_limit']);
            $val = $stmt->fetchColumn();

            return ($val !== false && is_numeric($val) && (int) $val > 0)
                ? (int) $val
                : self::DEFAULT_BULK_LIMIT;
        } catch (Exception $e) {
            error_log('Failed to fetch bulk edit limit: ' . $e->getMessage());
            return self::DEFAULT_BULK_LIMIT;
        }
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
     * @param array<int, string> $setClauses @param array<int, mixed> $params
     * @param array<int, int|string> $targetIds @param array<int, mixed> $securityParams
     */
    private function executeBulkUpdate(
        string $tableName, array $setClauses, array $params, array $targetIds,
        string $securityWhere = '', array $securityParams = []
    ): int {
        if ($setClauses === [] || $this->pdo === null) { return 0; }
        if ($this->hasColumn($tableName, 'updated_at')) {
            $setClauses[] = '`updated_at` = ?';
            $params[] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        }
        $placeholders = implode(',', array_fill(0, count($targetIds), '?'));
        $extraWhere = $this->hasColumn($tableName, 'is_system') ? ' AND (`is_system` IS NULL OR `is_system` != 1)' : '';
        $sql = sprintf(
            'UPDATE `%s` SET %s WHERE `id` IN (%s)%s%s',
            $tableName, implode(', ', $setClauses), $placeholders, $extraWhere, $securityWhere
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([...$params, ...$targetIds, ...$securityParams]);
        return $stmt->rowCount();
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

    /**
     * Builds Helpdesk company isolation and private owner-scope SQL predicates for mass mutations.
     *
     * @param array<int, mixed> $securityParams
     */
    private function buildSecurityScopeClause(
        string $tableName,
        ?PermissionContext $context,
        ?ModuleMetadata $module,
        ?PermissionGuard $guard,
        array &$securityParams
    ): string {
        if ($context === null) {
            return '';
        }
        $clauses = [];
        if ($guard === null
            || !$this->appendHelpdeskScopeClause($tableName, $context, $module, $guard, $clauses, $securityParams)
        ) {
            return ' AND 1 = 0';
        }
        $applyOwner = $module !== null
            ? $guard->shouldApplyOwnerScope($module, $context)
            : ($context->ownerScopeEnabled && !$guard->canTool($context, 'bypass_owner_scope'));
        if ($applyOwner && $this->hasColumn($tableName, 'owner')) {
            $clauses[] = $this->buildOwnerAndCoOwnersPredicate($tableName, $context, $module, $securityParams);
        }

        return $clauses !== [] ? ' AND ' . implode(' AND ', $clauses) : '';
    }

    /**
     * @param list<string>      $clauses
     * @param array<int, mixed> $securityParams
     */
    private function appendHelpdeskScopeClause(
        string $tableName,
        PermissionContext $context,
        ?ModuleMetadata $module,
        PermissionGuard $guard,
        array &$clauses,
        array &$securityParams
    ): bool {
        $modName = $module !== null ? $module->name : '';
        $viewTarget = $modName !== '' ? $modName : 'helpdesk';
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $guard->canView($context, 'all_companies', $viewTarget)
        ) {
            return true;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return false;
        }
        $tenantCol = \App\Core\Engine\Application\Security\Support\HelpdeskTenantKeyPolicy::tenantColumn(
            $modName,
            $this->hasColumn($tableName, 'company_id')
        );
        if ($tenantCol !== null) {
            $clauses[] = SqlIdentifierValidator::quote($tenantCol) . ' = ?';
            $securityParams[] = $context->actorCompanyId;
        }

        return true;
    }

    /** @param array<int, mixed> $securityParams */
    private function buildOwnerAndCoOwnersPredicate(
        string $tableName,
        PermissionContext $context,
        ?ModuleMetadata $module,
        array &$securityParams
    ): string {
        $orParts = [];
        if ($this->hasColumn($tableName, 'owner_type') && $context->actorStructureIds !== []) {
            $structPh = implode(',', array_fill(0, count($context->actorStructureIds), '?'));
            $orParts[] = sprintf(
                '(((`owner_type` IS NULL OR `owner_type` = \'user\') AND `owner` = ?) '
                . 'OR (`owner_type` = \'structure\' AND `owner` IN (%s)))',
                $structPh
            );
            $securityParams[] = $context->actorUserId;
            array_push($securityParams, ...$context->actorStructureIds);
        } else {
            $orParts[] = '`owner` = ?';
            $securityParams[] = $context->actorUserId;
        }

        $coTablePred = $this->buildDedicatedCoOwnerTablePredicate($tableName, $context, $module, $securityParams);
        if ($coTablePred !== null) {
            $orParts[] = $coTablePred;
        }

        return '(' . implode(' OR ', $orParts) . ')';
    }

    /** @param array<int, mixed> $securityParams */
    private function buildDedicatedCoOwnerTablePredicate(
        string $tableName,
        PermissionContext $context,
        ?ModuleMetadata $module,
        array &$securityParams
    ): ?string {
        if ($this->pdo === null || $module === null) {
            return null;
        }
        $coTable = (new \App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder($this->pdo))
            ->resolveTable($module);
        if (!SqlIdentifierValidator::isValid($coTable) || !$this->hasColumn($coTable, 'record_id')) {
            return null;
        }
        $modSql = '';
        if (str_ends_with($coTable, 'core_record_co_owners')) {
            $modSql = '`_co_b`.`module_name` = ? AND ';
            $securityParams[] = $module->name;
        }
        $securityParams[] = $context->actorUserId;

        return sprintf(
            'EXISTS (SELECT 1 FROM `%s` AS `_co_b` WHERE %s`_co_b`.`record_id` = `%s`.`id` '
            . 'AND (`_co_b`.`owner_type` = \'user\' OR `_co_b`.`owner_type` IS NULL) AND `_co_b`.`user_id` = ?)',
            $coTable,
            $modSql,
            $tableName
        );
    }

    /** @param array<int, int|string> $targetIds @param array<int, mixed> $securityParams */
    private function executeHardDelete(
        string $tableName,
        array $targetIds,
        string $securityWhere = '',
        array $securityParams = []
    ): int {
        if ($this->pdo === null) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($targetIds), '?'));
        $extraWhere = $this->hasColumn($tableName, 'is_system')
            ? ' AND (`is_system` IS NULL OR `is_system` != 1)'
            : '';

        $sql = sprintf(
            'DELETE FROM `%s` WHERE `id` IN (%s)%s%s',
            $tableName, $placeholders, $extraWhere, $securityWhere
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([...$targetIds, ...$securityParams]);
        return $stmt->rowCount();
    }

    /** Checks if a column exists in the target table. */
    public function hasColumn(string $tableName, string $columnName): bool
    {
        $normalizedCol = strtolower($columnName);
        if (isset(self::$columnsCache[$tableName][$normalizedCol])) {
            return self::$columnsCache[$tableName][$normalizedCol];
        }

        if (!SqlIdentifierValidator::isValid($tableName) || $this->pdo === null) {
            return false;
        }

        self::$columnsCache[$tableName] = $this->loadTableColumns($tableName);

        return self::$columnsCache[$tableName][$normalizedCol] ?? false;
    }

    /** @return array<string, bool> */
    private function loadTableColumns(string $tableName): array
    {
        if ($this->pdo === null) {
            return [];
        }

        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $query = $driver === 'sqlite'
                ? sprintf('PRAGMA table_info(`%s`)', $tableName)
                : sprintf('SHOW COLUMNS FROM `%s`', $tableName);

            $stmt = $this->pdo->query($query);
            if ($stmt !== false) {
                /** @var array<int, array<string, mixed>> $rows */
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $columns = [];
                foreach ($rows as $row) {
                    $name = (string) ($driver === 'sqlite' ? ($row['name'] ?? '') : ($row['Field'] ?? ''));
                    if ($name !== '') {
                        $columns[strtolower($name)] = true;
                    }
                }

                return $columns;
            }
        } catch (Exception $e) {
            error_log('Failed to load table columns: ' . $e->getMessage());
        }

        return [];
    }
}
