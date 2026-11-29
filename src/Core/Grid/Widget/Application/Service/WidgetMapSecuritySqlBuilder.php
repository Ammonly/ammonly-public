<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Engine\Application\Query\Clause\Filter\OwnerScopeAliases;
use App\Core\Engine\Application\Query\Clause\Filter\OwnerScopeClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Builds CBAC-filtered map address SQL projections and base/relational security WHERE clauses
 * enforcing `special_access = 1`, Helpdesk `company_id` isolation, and owner/co-owner scoping.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetMapSecuritySqlBuilder
{
    public const string SQL_DENY_ALL = ' AND (1 = 0)';
    private const string FIELD_LAT = 'address_latitude';
    private const string FIELD_LNG = 'address_longitude';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string COL_COMPANY_ID = 'company_id';
    private const string COL_OWNER = 'owner';

    /** @var array<string, string> */
    private const array ADDRESS_COLUMN_MAP = [
        'address_street'          => 'street',
        'address_building_number' => 'building_number',
        'address_postal_code'     => 'postal_code',
        'address_city'            => 'city',
        'address_country'         => 'country',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Checks whether both latitude and longitude fields are readable for the actor.
     */
    public function canReadCoordinates(
        PermissionGuard $guard,
        PermissionContext $context,
        string $moduleName
    ): bool {
        return $guard->canField($context, $moduleName, self::FIELD_LAT, 'read')
            && $guard->canField($context, $moduleName, self::FIELD_LNG, 'read');
    }

    /**
     * Builds SELECT projections for address columns, blanking any field denied by CBAC.
     */
    public function buildAddressSelectSql(
        PermissionGuard $guard,
        PermissionContext $context,
        string $moduleName,
        string $safeAlias,
        bool $includeRelName = false
    ): string {
        $parts = [];
        foreach (self::ADDRESS_COLUMN_MAP as $col => $outAlias) {
            $safeCol = SqlIdentifierValidator::quote($col);
            $safeOut = SqlIdentifierValidator::quote($outAlias);
            $parts[] = $guard->canField($context, $moduleName, $col, 'read')
                ? "{$safeAlias}.{$safeCol} AS {$safeOut}"
                : "'' AS {$safeOut}";
        }

        if ($includeRelName) {
            $parts[] = $guard->canField($context, $moduleName, 'name', 'read')
                ? "{$safeAlias}.`name` AS `rel_name`"
                : "'' AS `rel_name`";
        }

        return implode(",\n                       ", $parts);
    }

    /**
     * Builds mandatory `special_access = 1` and Helpdesk `company_id` predicates for the base table.
     *
     * @param array<string, mixed> $bindings
     */
    public function buildDirectTableGuardsSql(
        ModuleMetadata $module,
        string $safeAlias,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$bindings
    ): string {
        $sql = '';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $module->tableName, self::COL_SPECIAL_ACCESS)) {
            $sql .= " AND {$safeAlias}.`special_access` = 1";
        }

        $hdSql = $this->buildHelpdeskCompanySql(
            $module->name,
            $module->tableName,
            $safeAlias,
            ':_map_base_hd_cid',
            $context,
            $guard,
            $bindings
        );

        return $hdSql === self::SQL_DENY_ALL ? self::SQL_DENY_ALL : $sql . $hdSql;
    }

    /**
     * Builds fallback security predicates when saved filter loading fails.
     *
     * @param array<string, mixed> $bindings
     */
    public function buildFallbackSecuritySql(
        ModuleMetadata $module,
        string $safeAlias,
        ?int $filterId,
        bool $applyOwner,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$bindings
    ): string {
        if ($filterId !== null && $filterId > 0) {
            return self::SQL_DENY_ALL;
        }

        $sql = $this->buildDirectTableGuardsSql($module, $safeAlias, $context, $guard, $bindings);
        if ($sql === self::SQL_DENY_ALL || !$applyOwner) {
            return $sql;
        }

        $ownerSql = $this->buildOwnerScopeSql(
            $module,
            $module->tableName,
            $safeAlias,
            ':_map_sec_owner_id',
            'map_base_act',
            $context,
            $bindings
        );

        return $ownerSql === self::SQL_DENY_ALL ? self::SQL_DENY_ALL : $sql . $ownerSql;
    }

    /**
     * Builds security predicates (`special_access = 1`, Helpdesk `company_id`, owner scope) for a joined `rel` table.
     *
     * @param array<string, mixed> $bindings
     */
    public function buildRelationalSecuritySql(
        ModuleMetadata $relModule,
        string $relTable,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$bindings
    ): string {
        $safeAlias = SqlIdentifierValidator::quote('rel');
        $sql = '';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, self::COL_SPECIAL_ACCESS)) {
            $sql .= " AND {$safeAlias}.`special_access` = 1";
        }

        $hdSql = $this->buildHelpdeskCompanySql(
            $relModule->name,
            $relTable,
            $safeAlias,
            ':_map_rel_hd_cid',
            $context,
            $guard,
            $bindings
        );
        if ($hdSql === self::SQL_DENY_ALL) {
            return self::SQL_DENY_ALL;
        }
        $sql .= $hdSql;

        if (!$guard->shouldApplyOwnerScope($relModule, $context)) {
            return $sql;
        }

        $ownerSql = $this->buildOwnerScopeSql(
            $relModule->withTableAlias('rel')->withTableName($relTable),
            $relTable,
            $safeAlias,
            ':_map_rel_owner_id',
            'map_rel_act',
            $context,
            $bindings
        );

        return $ownerSql === self::SQL_DENY_ALL ? self::SQL_DENY_ALL : $sql . $ownerSql;
    }

    /**
     * @param array<string, mixed> $bindings
     */
    private function buildHelpdeskCompanySql(
        string $moduleName,
        string $tableName,
        string $safeAlias,
        string $paramName,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$bindings
    ): string {
        if (
            $context->actorTierId !== AppTier::from('helpdesk')->tierId()
            || $guard->canView($context, 'all_companies', $moduleName)
        ) {
            return '';
        }

        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return self::SQL_DENY_ALL;
        }

        $col = match (true) {
            $moduleName === 'companies'                                         => '`id`',
            SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_COMPANY_ID) => '`company_id`',
            default                                                             => '',
        };
        if ($col !== '') {
            $bindings[$paramName] = $context->actorCompanyId;
        }

        return $col !== '' ? " AND {$safeAlias}.{$col} = {$paramName}" : '';
    }

    /**
     * @param array<string, mixed> $bindings
     */
    private function buildOwnerScopeSql(
        ModuleMetadata $module,
        string $tableName,
        string $safeAlias,
        string $fallbackParam,
        string $aliasPrefix,
        PermissionContext $context,
        array &$bindings
    ): string {
        if (!$context->isAuthenticated()) {
            return self::SQL_DENY_ALL;
        }

        $coOwnerBuilder = new CoOwnerClauseBuilder($this->pdo);
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $userOwnersTable = $coOwnerBuilder->resolveUserOwnersTable($module);
        $coOwnersTable = $coOwnerBuilder->resolveTable($module);

        if (
            $driver !== 'sqlite'
            && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_SPECIAL_ACCESS)
            && $this->tableExists($userOwnersTable)
            && $this->tableExists($coOwnersTable)
        ) {
            $ownerClause = (new OwnerScopeClauseBuilder($coOwnerBuilder))->buildCondition(
                $module,
                $context,
                $bindings,
                new OwnerScopeAliases(
                    $aliasPrefix,
                    $aliasPrefix . '_s',
                    '_co_' . $aliasPrefix,
                    '_acc_' . $aliasPrefix,
                    self::COL_SPECIAL_ACCESS
                )
            );

            return ' AND (' . $ownerClause . ')';
        }

        $ownerSql = '';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_OWNER)) {
            $bindings[$fallbackParam] = $context->actorUserId;
            $ownerSql = " AND {$safeAlias}.`owner` = {$fallbackParam}";
        }

        return $ownerSql;
    }

    private function tableExists(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        try {
            $quoted = SqlIdentifierValidator::quote($tableName);
            $stmt = $this->pdo->query("SELECT 1 FROM {$quoted} LIMIT 0");

            return $stmt !== false;
        } catch (PDOException $e) {
            error_log('[WidgetMapSecuritySqlBuilder::tableExists] ' . $e->getMessage());

            return false;
        }
    }
}
