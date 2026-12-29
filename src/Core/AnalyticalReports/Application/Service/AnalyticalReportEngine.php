<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Application\Contract\AnalyticalReportEngineInterface;
use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportNotFoundException;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportResult;
use App\Core\AnalyticalReports\Domain\Model\ReportColumnDefinition;
use App\Core\AnalyticalReports\Domain\Service\ReportSummaryCalculator;
use App\Core\AnalyticalReports\Infrastructure\Query\SqlAnalyticalReportQueryCompiler;
use App\Core\AnalyticalReports\Infrastructure\Repository\SqlAnalyticalReportQueryExecutor;
use App\Core\AnalyticalReports\Infrastructure\Repository\SqlReportParameterOptionsResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\DataExchange\Application\Security\DataExchangeCapabilityPolicy;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/** Parameterized Analytical Reports Execution Engine (`AnalyticalReports`). */
final readonly class AnalyticalReportEngine implements AnalyticalReportEngineInterface
{
    private const string ERR_REPORT_ACCESS_DENIED = 'Access denied to analytical report "%s".';

    /** @var list<string> */
    private const array SQL_EXPR_KEYWORDS = [
        'SELECT', 'FROM', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'ON', 'WHERE', 'AND', 'OR', 'AS', 'DISTINCT',
        'SEPARATOR', 'NULL', 'TRUE', 'FALSE', 'CASE', 'WHEN', 'THEN', 'ELSE', 'END', 'IS', 'NOT', 'IN', 'ASC', 'DESC',
    ];

    private string $tablePrefix;
    private SqlAnalyticalReportQueryCompiler $compiler;
    private ReportSummaryCalculator $summaryCalculator;
    private AnalyticalReportHtmlRenderer $htmlRenderer;
    private SqlReportParameterOptionsResolver $optionsResolver;
    private SqlAnalyticalReportQueryExecutor $queryExecutor;

    public function __construct(
        private PDO $pdo, private AnalyticalReportRegistry $registry, private ?PermissionGuard $guard = null,
        private ?MetadataRepositoryInterface $metadataRepository = null, ?string $tablePrefix = null,
        private string $tierName = '', mixed ...$components,
    ) {
        $tierContext = $this->tierName !== '' ? $this->tierName : null;
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix($tierContext);
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->compiler = $this->findComponent($components, SqlAnalyticalReportQueryCompiler::class)
            ?? new SqlAnalyticalReportQueryCompiler();
        $this->summaryCalculator = $this->findComponent($components, ReportSummaryCalculator::class)
            ?? new ReportSummaryCalculator();
        $this->htmlRenderer = $this->findComponent($components, AnalyticalReportHtmlRenderer::class)
            ?? new AnalyticalReportHtmlRenderer();
        $this->optionsResolver = $this->findComponent($components, SqlReportParameterOptionsResolver::class)
            ?? new SqlReportParameterOptionsResolver($this->pdo);
        $this->queryExecutor = $this->findComponent($components, SqlAnalyticalReportQueryExecutor::class)
            ?? new SqlAnalyticalReportQueryExecutor($this->pdo);
    }

    /**
     * @template T of object
     * @param array<int|string, mixed> $list
     * @param class-string<T> $cls
     * @return T|null
     */
    private function findComponent(array $list, string $cls): ?object
    {
        return array_find($list, static fn(mixed $c): bool => $c instanceof $cls);
    }

    public function getPdo(): PDO { return $this->pdo; }

    public function canExportReport(AnalyticalReportDefinition $report, PermissionContext $context): bool
    {
        return $this->guard !== null && $this->canAccessReport($report, $context) && (
            ($report->sourceModule !== ''
                && DataExchangeCapabilityPolicy::canExport($this->guard, $context, $report->sourceModule, false))
            || $this->guard->canTool($context, 'data_export')
        );
    }

    public function assertExportAllowed(string $reportKey, PermissionContext $context): void
    {
        $report = $this->resolveAvailableReport($reportKey, $context, 'export');
        if (!$this->canExportReport($report, $context) || $this->guard === null) {
            throw new PermissionDeniedException(sprintf(self::ERR_REPORT_ACCESS_DENIED, $report->key));
        }
        if ($report->sourceModule !== '') {
            DataExchangeCapabilityPolicy::assertExportMfaStepUp($this->guard, $context, $report->sourceModule);
        }
    }

    /** {@inheritdoc} */
    public function listAccessibleReports(PermissionContext $context): array
    {
        if (!$context->isAuthenticated() || $this->guard === null) {
            return [];
        }
        return array_values(array_filter(
            $this->registry->all($this->tierName !== '' ? $this->tierName : null),
            fn(AnalyticalReportDefinition $r): bool => $this->canAccessReport($r, $context),
        ));
    }

    /** {@inheritdoc} */
    public function execute(string $reportKey, array $rawParams, PermissionContext $context): AnalyticalReportResult
    {
        $report = $this->resolveAvailableReport($reportKey, $context, 'run');
        $ownerUserId = $this->authorizeAndResolveOwnerScope($report, $context);
        $readableColumns = $this->resolveReadableColumns($report, $context);
        $readableAliases = array_map(static fn(ReportColumnDefinition $c): string => $c->key, $readableColumns);
        $this->assertReadableClauses($report, $context, $readableAliases);
        $tenantScope = $this->resolveTenantScope($report, $context);

        $compileReport = $this->withColumns($report, $readableColumns);
        [$sql, $bindings, $appliedParams] = $this->compiler->compile(
            $compileReport, $rawParams, $this->tablePrefix, $ownerUserId, $tenantScope,
        );
        $projectedRows = $this->projectRowsToColumns($compileReport, $this->queryExecutor->fetchRows($sql, $bindings));

        return new AnalyticalReportResult(
            report: $compileReport, columns: $readableColumns, rows: $projectedRows, totalRows: count($projectedRows),
            summaries: $this->summaryCalculator->calculate($readableColumns, $projectedRows),
            appliedParameters: $appliedParams,
            parameterOptions: $this->optionsResolver->resolveAll($report, $this->tablePrefix),
        );
    }

    /** {@inheritdoc} */
    public function previewJson(string $reportKey, array $rawParams, PermissionContext $context): array
    {
        return $this->execute($reportKey, $rawParams, $context)->toArray();
    }

    /** {@inheritdoc} */
    public function previewHtml(
        string $reportKey, array $rawParams, PermissionContext $context, string $basePath = '',
    ): string {
        return $this->htmlRenderer->render($this->execute($reportKey, $rawParams, $context), $basePath);
    }

    private function resolveAvailableReport(
        string $reportKey, PermissionContext $context, string $verb,
    ): AnalyticalReportDefinition {
        if (!$context->isAuthenticated() || $this->guard === null) {
            throw new PermissionDeniedException("Authentication and permission guard are required to {$verb} reports.");
        }
        $report = $this->registry->get($reportKey);
        if ($this->tierName !== '' && !$report->isAvailableForTier($this->tierName)) {
            throw AnalyticalReportNotFoundException::forKey($reportKey);
        }
        return $report;
    }

    private function canAccessReport(AnalyticalReportDefinition $report, PermissionContext $context): bool
    {
        $hasGate = $report->sourceModule !== '' || $report->requiredTool !== '';
        $toolOk = $report->requiredTool === ''
            || ($this->guard !== null && $this->guard->canTool($context, $report->requiredTool));
        if ($this->guard === null || !$context->isAuthenticated() || !$hasGate || !$toolOk) {
            return false;
        }
        if ($report->sourceModule === '') {
            return true;
        }
        $permitted = false;
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($report->sourceModule, $context);
            $permitted = $this->guard->canView($context, $report->sourceModule, $report->sourceModule);
        } catch (PermissionDeniedException) {
            $permitted = false;
        }
        return $permitted;
    }

    private function authorizeAndResolveOwnerScope(
        AnalyticalReportDefinition $report, PermissionContext $context,
    ): ?int {
        if (!$this->canAccessReport($report, $context) || $this->guard === null) {
            throw new PermissionDeniedException(sprintf(self::ERR_REPORT_ACCESS_DENIED, $report->key));
        }
        return ($report->sourceModule !== '' && $report->respectOwnerScope)
            ? $this->resolveModuleOwnerActorId($report->sourceModule, $context)
            : null;
    }

    private function resolveModuleOwnerActorId(string $sourceModule, PermissionContext $context): ?int
    {
        if ($this->guard === null || $this->metadataRepository === null) {
            throw new PermissionDeniedException(
                sprintf('Metadata repository and permission guard are required to scope "%s".', $sourceModule)
            );
        }
        try {
            $applyOwner = $this->guard->shouldApplyOwnerScope(
                $this->metadataRepository->findModule($sourceModule),
                $context
            );
        } catch (ModuleNotFoundException) {
            $applyOwner = $context->ownerScopeEnabled && !$context->isSuperuser;
        }
        return $applyOwner ? $context->actorUserId : null;
    }

    /** @return array{column: ?string, company_id: ?int, deny_all: bool}|null */
    private function resolveTenantScope(AnalyticalReportDefinition $report, PermissionContext $context): ?array
    {
        $hasCompanyIsolation = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($this->tablePrefix !== '' && TierAccessPolicy::hasCompanyIsolationForPrefix($this->tablePrefix));
        $tenantCol = ($hasCompanyIsolation && $report->sourceModule !== '')
            ? CompanyIsolationKeyPolicy::tenantColumn($report->sourceModule, $this->hasCompanyIdColumn($report))
            : null;
        if ($tenantCol === null) {
            return null;
        }
        $qualified = $report->sqlTemplate === null ? ($report->tableAlias . '.' . $tenantCol) : $tenantCol;
        if ($context->actorCompanyId !== null && $context->actorCompanyId > 0) {
            return ['column' => $qualified, 'company_id' => $context->actorCompanyId, 'deny_all' => false];
        }
        $allowAll = $this->guard !== null
            && $this->guard->canRecord($context, [$tenantCol => -1, 'module_name' => $report->sourceModule], 'read');

        return $allowAll ? null : ['column' => $qualified, 'company_id' => null, 'deny_all' => true];
    }

    private function hasCompanyIdColumn(AnalyticalReportDefinition $report): bool
    {
        $rawTable = ($report->sourceTable !== null && $report->sourceTable !== '')
            ? $report->sourceTable
            : $this->resolveSourceModuleTable($report->sourceModule);
        $table = str_replace('{prefix}', $this->tablePrefix, $rawTable);
        if ($this->tablePrefix !== '' && !str_starts_with($table, $this->tablePrefix)) {
            $table = $this->tablePrefix . $table;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);

        return isset($cols[CompanyIsolationKeyPolicy::COMPANY_COLUMN])
            || ($cols === [] && !CompanyIsolationKeyPolicy::isSelfKeyed($report->sourceModule));
    }

    private function resolveSourceModuleTable(string $sourceModule): string
    {
        $fallback = $this->tablePrefix . 'mod_' . $sourceModule . '_records';
        if ($this->metadataRepository === null || $sourceModule === '') {
            return $fallback;
        }
        try {
            $mapped = trim($this->metadataRepository->findModule($sourceModule)->tableName);
        } catch (ModuleNotFoundException) {
            $mapped = '';
        }
        return $mapped !== '' ? $mapped : $fallback;
    }

    /** @param list<string> $readableAliases */
    private function assertReadableClauses(
        AnalyticalReportDefinition $report, PermissionContext $context, array $readableAliases = [],
    ): void {
        if ($report->sourceModule === '' || $this->guard === null) {
            return;
        }
        $fieldsToCheck = $this->collectClauseFieldsToCheck($report, $readableAliases);
        foreach (array_unique(array_filter($fieldsToCheck)) as $field) {
            if (!$this->guard->canField($context, $report->sourceModule, $field, 'read')) {
                throw new PermissionDeniedException(
                    sprintf('Field "%s" is not readable in report "%s".', $field, $report->key)
                );
            }
        }
    }

    /** @param list<string> $readableAliases @return list<string> */
    private function collectClauseFieldsToCheck(AnalyticalReportDefinition $report, array $readableAliases): array
    {
        $fields = [];
        foreach ($report->parameters as $param) {
            if ($param->filterColumn !== null && $param->filterColumn !== '') {
                array_push($fields, ...$this->extractExpressionColumnNames($param->filterColumn));
            }
        }
        foreach ($report->groupBy as $groupCol) {
            array_push($fields, ...$this->extractExpressionColumnNames($groupCol));
        }
        $trimmedSort = trim((string) $report->defaultSort);
        $bareSort = trim($trimmedSort, " \t\n\r\0\x0B`");
        if ($trimmedSort !== '' && (str_contains($trimmedSort, '.') || !in_array($bareSort, $readableAliases, true))) {
            $sortCols = $this->extractExpressionColumnNames($trimmedSort);
            array_push($fields, ...($sortCols !== [] ? $sortCols : [$bareSort]));
        }
        return $fields;
    }

    /** @return list<ReportColumnDefinition> */
    private function resolveReadableColumns(AnalyticalReportDefinition $report, PermissionContext $context): array
    {
        if ($report->sourceModule === '' || $this->guard === null) {
            return $report->columns;
        }
        $allowed = [];
        $isTemplate = $report->sqlTemplate !== null;
        foreach ($report->columns as $col) {
            if ($this->isColumnReadable($col, $report->sourceModule, $context, $isTemplate)) {
                $allowed[] = $col;
            } elseif ($isTemplate) {
                throw new PermissionDeniedException(
                    sprintf('Field "%s" is not readable in report "%s".', $col->key, $report->key)
                );
            }
        }
        if ($allowed === []) {
            throw new PermissionDeniedException(sprintf(self::ERR_REPORT_ACCESS_DENIED, $report->key));
        }
        return $allowed;
    }

    private function isColumnReadable(
        ReportColumnDefinition $col, string $sourceModule, PermissionContext $context, bool $isTemplate,
    ): bool {
        if ($this->guard === null) {
            return false;
        }
        $rawExpr = $col->expression !== null ? trim($col->expression) : '';
        $exprOk = $rawExpr === '' || array_all(
            $this->extractExpressionColumnNames($rawExpr),
            fn(string $field): bool => $this->guard->canField($context, $sourceModule, $field, 'read'),
        );
        return (!$isTemplate && $rawExpr !== '')
            ? $exprOk
            : ($this->guard->canField($context, $sourceModule, $col->key, 'read') && $exprOk);
    }

    /** @return list<string> */
    private function extractExpressionColumnNames(string $expression): array
    {
        $noStrings = (string) preg_replace("/'(?:''|[^'])*'/", '', trim($expression));
        $columns = [];
        $remaining = (string) preg_replace_callback(
            '/(?:`\w+`|[a-zA-Z_]\w*)\s*\.\s*(?:`(\w+)`|([a-zA-Z_]\w*))/',
            static function (array $m) use (&$columns): string {
                $col = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
                if ($col !== '') {
                    $columns[] = $col;
                }
                return ' ';
            },
            $noStrings,
        );
        $withoutFuncs = (string) preg_replace('/\b[a-zA-Z_]\w*\s*\(/', '(', $remaining);
        if (preg_match_all('/`(\w+)`|\b([a-zA-Z_]\w*)\b/', $withoutFuncs, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                $token = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
                if ($token !== '' && !in_array(strtoupper($token), self::SQL_EXPR_KEYWORDS, true)) {
                    $columns[] = $token;
                }
            }
        }
        return array_values(array_unique($columns));
    }

    /** @param list<ReportColumnDefinition> $columns */
    private function withColumns(AnalyticalReportDefinition $report, array $columns): AnalyticalReportDefinition
    {
        return $columns === $report->columns ? $report : new AnalyticalReportDefinition(
            key: $report->key, title: $report->title, description: $report->description,
            category: $report->category, sourceModule: $report->sourceModule, requiredTool: $report->requiredTool,
            allowedTiers: $report->allowedTiers, sourceTable: $report->sourceTable, tableAlias: $report->tableAlias,
            sqlTemplate: $report->sqlTemplate, joins: $report->joins, baseConditions: $report->baseConditions,
            ownerColumn: $report->ownerColumn, respectOwnerScope: $report->respectOwnerScope, columns: $columns,
            parameters: $report->parameters, groupBy: $report->groupBy, defaultSort: $report->defaultSort,
            defaultOrder: $report->defaultOrder, maxRows: $report->maxRows,
        );
    }

    /** @param list<array<string, mixed>> $rawRows @return list<array<string, mixed>> */
    private function projectRowsToColumns(AnalyticalReportDefinition $report, array $rawRows): array
    {
        $projected = [];
        foreach ($rawRows as $rawRow) {
            $cleanRow = [];
            foreach ($report->columns as $col) {
                $cleanRow[$col->key] = $rawRow[$col->key] ?? null;
            }
            $projected[] = $cleanRow;
        }
        return $projected;
    }
}
