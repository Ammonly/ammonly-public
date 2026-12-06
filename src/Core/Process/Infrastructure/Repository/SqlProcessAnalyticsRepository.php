<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Process\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Process\Domain\Model\ModuleProcessConfig;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Infrastructure SQL repository executing security-scoped read queries for `ProcessAnalyticsQueryService`
 * strictly within the active tier (`{$prefix}`) using `SecurityFilterClauseBuilder` and Helpdesk isolation.
 *
 * @package App\Core\Process\Infrastructure\Repository
 */
final readonly class SqlProcessAnalyticsRepository
{
    private const int MAX_ORDERED_SCAN_ROWS = 10000;
    private const string TABLE_ALIAS = 'r';
    private const string AS_ALIAS_SQL = ' AS `r`';
    private const string FROM_SQL = ' FROM ';
    private const string WHERE_SQL = ' WHERE ';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string COL_COMPANY_ID = 'company_id';
    private const string COL_OWNER = 'owner';
    private const string COL_CO_OWNERS = 'co_owners';
    private const array TARGET_COLUMNS = [
        'id', 'name', 'metric_type', 'metric_field', 'qualification_stage_category',
        'period_start', 'period_end', 'target_value', 'currency', 'assignee_user_id',
        self::COL_OWNER, self::COL_CO_OWNERS, 'shared_with', self::COL_COMPANY_ID,
        'created_by', self::COL_SPECIAL_ACCESS,
    ];

    private string $defaultPrefix;
    private SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $this->defaultPrefix = $this->resolvePrefix($defaultPrefix, false);
        $this->securityFilterBuilder = $securityFilterBuilder ?? new SecurityFilterClauseBuilder(null, null, $pdo);
    }

    public function resolveModuleTable(?string $prefix, string $mod): ?string
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $modTable = $resolvedPrefix . 'core_module_records';
        $modCols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable) : [];
        if ($modCols === []) {
            return null;
        }
        $saClause = isset($modCols[self::COL_SPECIAL_ACCESS]) ? ' AND `special_access` = 1' : '';
        $rows = $this->safeFetchAll(
            'SELECT `table_name`' . self::FROM_SQL . SqlIdentifierValidator::quote($modTable)
            . self::WHERE_SQL . "`name` = :m{$saClause} LIMIT 1",
            [':m' => $mod]
        );
        $tbl = (string) ($rows[0]['table_name'] ?? '');

        return ($tbl !== '' && str_starts_with($tbl, $resolvedPrefix) && SqlIdentifierValidator::isValid($tbl))
            ? $tbl
            : null;
    }

    /**
     * Fetches active quota targets scoped strictly by `SecurityFilterClauseBuilder` and Helpdesk `company_id`.
     * Fails closed when `$context` is null/unauthenticated or `$guard` is omitted.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchActiveTargetsForModule(
        ?string $prefix,
        string $mod,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        if ($this->pdo === null || $context === null || !$context->isAuthenticated() || $guard === null) {
            return [];
        }
        $targetTable = $this->resolvePrefix($prefix) . 'mod_process_targets_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $targetTable);
        $colSql = $cols !== [] ? $this->buildAliasedSelectList($cols, self::TARGET_COLUMNS) : '';
        if ($colSql === '') {
            return [];
        }

        $params = [':m' => $mod];
        $whereSql = $this->buildSecurityWhereClause(
            $targetTable,
            $cols,
            'process_targets',
            $context,
            $guard,
            $params
        );

        return $this->safeFetchAll(
            "SELECT {$colSql}" . self::FROM_SQL . SqlIdentifierValidator::quote($targetTable)
            . self::AS_ALIAS_SQL . self::WHERE_SQL
            . '`r`.`target_module` = :m AND ' . $whereSql . ' ORDER BY `r`.`period_start` DESC LIMIT 20',
            $params
        );
    }

    /**
     * Loads active process rows scoped strictly in SQL by `SecurityFilterClauseBuilder` and Helpdesk `company_id`.
     * Fails closed when `$context` is null/unauthenticated or `$guard` is omitted.
     *
     * @param list<string> $extraFields
     * @return list<array<string, mixed>>
     */
    public function loadActiveProcessRows(
        string $table,
        ModuleProcessConfig $cfg,
        array $extraFields = [],
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        if ($this->pdo === null || $context === null || !$context->isAuthenticated() || $guard === null) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $wanted = array_values(array_unique(array_filter(array_merge([
            'id',
            self::COL_OWNER,
            self::COL_CO_OWNERS,
            'shared_with',
            self::COL_COMPANY_ID,
            self::COL_SPECIAL_ACCESS,
            'created_at',
            'updated_at',
            $cfg->stageField,
            $cfg->amountField,
            $cfg->weightedAmountField,
            $cfg->closeDateField,
            $cfg->stageEnteredAtField,
            $cfg->transitionReasonField,
        ], $extraFields))));
        $colSql = $this->buildAliasedSelectList($cols, $wanted);
        if ($colSql === '') {
            return [];
        }

        $params = [];
        $whereSql = $this->buildSecurityWhereClause($table, $cols, $cfg->moduleName, $context, $guard, $params);
        $orderBy = isset($cols['id']) ? ' ORDER BY `r`.`id` DESC' : '';

        return $this->safeFetchAll(
            "SELECT {$colSql}" . self::FROM_SQL . SqlIdentifierValidator::quote($table)
            . self::AS_ALIAS_SQL . self::WHERE_SQL . $whereSql
            . "{$orderBy} LIMIT " . self::MAX_ORDERED_SCAN_ROWS,
            $params
        );
    }

    /**
     * Executes SQL `COUNT`/`SUM` stage aggregation with `SecurityFilterClauseBuilder` and Helpdesk `company_id`
     * predicates applied directly in SQL `WHERE`. Fails closed when `$context` or `$guard` is absent.
     *
     * @return array<string, array{count: int, sum_amount: float}>
     */
    public function aggregateStageTotalsSql(
        string $table,
        ModuleProcessConfig $cfg,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        if ($this->pdo === null || $context === null || !$context->isAuthenticated() || $guard === null) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $stageField = $cfg->stageField;
        if ($stageField === '' || !isset($cols[$stageField]) || !SqlIdentifierValidator::isValid($stageField)) {
            return [];
        }
        $quotedStage = '`r`.' . SqlIdentifierValidator::quote($stageField);
        $amtField = $cfg->amountField;
        $sumExpr = ($amtField !== null && isset($cols[$amtField]) && SqlIdentifierValidator::isValid($amtField))
            ? 'COALESCE(SUM(`r`.' . SqlIdentifierValidator::quote($amtField) . '), 0)'
            : '0';

        $params = [];
        $whereSql = $this->buildSecurityWhereClause($table, $cols, $cfg->moduleName, $context, $guard, $params);
        $sql = "SELECT {$quotedStage} AS `stage_val`, COUNT(*) AS `cnt`, {$sumExpr} AS `sum_amt`"
             . self::FROM_SQL . SqlIdentifierValidator::quote($table)
             . self::AS_ALIAS_SQL . self::WHERE_SQL . "{$whereSql} GROUP BY {$quotedStage}";
        $totals = [];
        foreach ($this->safeFetchAll($sql, $params) as $row) {
            $key = (string) ($row['stage_val'] ?? '');
            $totals[$key] = [
                'count'      => (int) ($row['cnt'] ?? 0),
                'sum_amount' => round((float) ($row['sum_amt'] ?? 0.0), 2),
            ];
        }

        return $totals;
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     */
    private function buildSecurityWhereClause(
        string $table,
        array $cols,
        string $modName,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$params,
    ): string {
        $parts = isset($cols[self::COL_SPECIAL_ACCESS]) ? ['`r`.`special_access` = 1'] : [];
        $this->appendHelpdeskCompanyClause($table, $cols, $modName, $context, $guard, $parts, $params);
        $this->appendOwnerScopeClause($table, $cols, $modName, $context, $guard, $parts, $params);

        return $parts !== [] ? implode(' AND ', $parts) : '1 = 1';
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $parts
     * @param array<string, mixed> $params
     */
    private function appendHelpdeskCompanyClause(
        string $table,
        array $cols,
        string $modName,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$parts,
        array &$params,
    ): void {
        $isHelpdesk = str_starts_with($table, AppTier::helpdesk()->prefix()) || $context->actorTierId === 2;
        if (!$isHelpdesk || $guard->canView($context, 'all_companies', $modName)) {
            return;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            $parts[] = '1 = 0';

            return;
        }
        if (isset($cols[self::COL_COMPANY_ID])) {
            $parts[] = '`r`.`company_id` = :pa_hd_cid';
            $params[':pa_hd_cid'] = $context->actorCompanyId;
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $parts
     * @param array<string, mixed> $params
     */
    private function appendOwnerScopeClause(
        string $table,
        array $cols,
        string $modName,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$parts,
        array &$params,
    ): void {
        if (!isset($cols[self::COL_OWNER])) {
            return;
        }
        $meta = new ModuleMetadata(
            1,
            'crud',
            $modName,
            $modName,
            '/' . $modName,
            '',
            '',
            '1.0',
            true,
            '',
            $table,
            self::TABLE_ALIAS,
            'id'
        );
        if (!$guard->shouldApplyOwnerScope($meta, $context)) {
            return;
        }
        if ($this->canRunSecuritySubqueries($table)) {
            $parts[] = $this->securityFilterBuilder->buildOwnerCondition($meta, $context, $params);
        } else {
            $params[':pa_owner_uid'] = $context->actorUserId;
            $coOwnerPart = (new CoOwnerClauseBuilder($this->pdo))
                ->buildTablePredicate($meta, self::TABLE_ALIAS, 'pa_co', $context->actorUserId, $params);
            $parts[] = $coOwnerPart === null
                ? '`r`.`owner` = :pa_owner_uid'
                : '(`r`.`owner` = :pa_owner_uid OR ' . $coOwnerPart . ')';
        }
    }

    private function canRunSecuritySubqueries(string $table): bool
    {
        if ($this->pdo === null || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return true;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table))) ?? $this->defaultPrefix;

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $prefix . 'core_access_user_owners') !== [];
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $wanted
     */
    private function buildAliasedSelectList(array $cols, array $wanted): string
    {
        $present = array_values(array_filter(
            $wanted,
            static fn(string $c): bool => isset($cols[$c]) && SqlIdentifierValidator::isValid($c)
        ));
        if ($present === []) {
            return '';
        }

        return implode(
            ', ',
            array_map(static fn(string $c): string => '`r`.' . SqlIdentifierValidator::quote($c), $present)
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function safeFetchAll(string $sql, array $params): array
    {
        $rows = [];
        try {
            $stmt = $this->pdo !== null ? $this->pdo->prepare($sql) : false;
            if ($stmt !== false) {
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (PDOException $e) {
            error_log('[SqlProcessAnalyticsRepository] ' . $e->getMessage());
        }

        return $rows;
    }

    private function resolvePrefix(?string $prefix, bool $useDefault = true): string
    {
        $candidate = $prefix !== null ? trim($prefix) : '';
        if (TierRegistry::isValidPrefix((string) ($candidate))) {
            return $candidate;
        }
        if ($useDefault && TierRegistry::isValidPrefix((string) ($this->defaultPrefix))) {
            return $this->defaultPrefix;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }
}
