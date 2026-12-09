<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Application\Contract\AnalyticalReportEngineInterface;
use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportNotFoundException;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportResult;
use App\Core\AnalyticalReports\Domain\Service\ReportSummaryCalculator;
use App\Core\AnalyticalReports\Infrastructure\Query\SqlAnalyticalReportQueryCompiler;
use App\Core\AnalyticalReports\Infrastructure\Repository\SqlAnalyticalReportQueryExecutor;
use App\Core\AnalyticalReports\Infrastructure\Repository\SqlReportParameterOptionsResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Parameterized Analytical Reports Execution Engine (`AnalyticalReports`).
 *
 * Coordinates tier & module CBAC authorization, dynamic parameter dropdown resolution,
 * SQL-injection-safe query compilation, automatic column summaries (`SUM`/`AVG`/`COUNT`),
 * and tabular HTML/JSON previews.
 *
 * @package App\Core\AnalyticalReports\Application\Service
 */
final readonly class AnalyticalReportEngine implements AnalyticalReportEngineInterface
{
    private const string ERR_REPORT_ACCESS_DENIED = 'Access denied to analytical report "%s".';

    private string $tablePrefix;
    private SqlAnalyticalReportQueryCompiler $compiler;
    private ReportSummaryCalculator $summaryCalculator;
    private AnalyticalReportHtmlRenderer $htmlRenderer;
    private SqlReportParameterOptionsResolver $optionsResolver;
    private SqlAnalyticalReportQueryExecutor $queryExecutor;

    public function __construct(
        private PDO $pdo,
        private AnalyticalReportRegistry $registry,
        private ?PermissionGuard $guard = null,
        private ?MetadataRepositoryInterface $metadataRepository = null,
        ?string $tablePrefix = null,
        private string $tierName = '',
        ?SqlAnalyticalReportQueryCompiler $compiler = null,
        ?ReportSummaryCalculator $summaryCalculator = null,
        ?AnalyticalReportHtmlRenderer $htmlRenderer = null,
        ?SqlReportParameterOptionsResolver $optionsResolver = null,
        ?SqlAnalyticalReportQueryExecutor $queryExecutor = null,
    ) {
        $tierContext = $this->tierName !== '' ? $this->tierName : null;
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix($tierContext);
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->compiler = $compiler ?? new SqlAnalyticalReportQueryCompiler();
        $this->summaryCalculator = $summaryCalculator ?? new ReportSummaryCalculator();
        $this->htmlRenderer = $htmlRenderer ?? new AnalyticalReportHtmlRenderer();
        $this->optionsResolver = $optionsResolver ?? new SqlReportParameterOptionsResolver($this->pdo);
        $this->queryExecutor = $queryExecutor ?? new SqlAnalyticalReportQueryExecutor($this->pdo);
    }

    /** {@inheritdoc} */
    public function listAccessibleReports(PermissionContext $context): array
    {
        if (!$context->isAuthenticated() || $this->guard === null) {
            return [];
        }

        $accessible = [];
        foreach ($this->registry->all($this->tierName !== '' ? $this->tierName : null) as $report) {
            if ($this->canAccessReport($report, $context)) {
                $accessible[] = $report;
            }
        }

        return $accessible;
    }

    /** {@inheritdoc} */
    public function execute(
        string $reportKey,
        array $rawParams,
        PermissionContext $context,
    ): AnalyticalReportResult {
        if (!$context->isAuthenticated() || $this->guard === null) {
            throw new PermissionDeniedException('Authentication and permission guard are required to run reports.');
        }

        $report = $this->registry->get($reportKey);
        if ($this->tierName !== '' && !$report->isAvailableForTier($this->tierName)) {
            throw AnalyticalReportNotFoundException::forKey($reportKey);
        }

        $ownerUserId = $this->authorizeAndResolveOwnerScope($report, $context);
        [$sql, $bindings, $appliedParams] = $this->compiler->compile(
            $report,
            $rawParams,
            $this->tablePrefix,
            $ownerUserId,
        );

        $rawRows = $this->queryExecutor->fetchRows($sql, $bindings);
        $projectedRows = $this->projectRowsToColumns($report, $rawRows);
        $summaries = $this->summaryCalculator->calculate($report->columns, $projectedRows);
        $paramOptions = $this->optionsResolver->resolveAll($report, $this->tablePrefix);

        return new AnalyticalReportResult(
            report: $report,
            columns: $report->columns,
            rows: $projectedRows,
            totalRows: count($projectedRows),
            summaries: $summaries,
            appliedParameters: $appliedParams,
            parameterOptions: $paramOptions,
        );
    }

    /** {@inheritdoc} */
    public function previewJson(
        string $reportKey,
        array $rawParams,
        PermissionContext $context,
    ): array {
        return $this->execute($reportKey, $rawParams, $context)->toArray();
    }

    /** {@inheritdoc} */
    public function previewHtml(
        string $reportKey,
        array $rawParams,
        PermissionContext $context,
        string $basePath = '',
    ): string {
        return $this->htmlRenderer->render($this->execute($reportKey, $rawParams, $context), $basePath);
    }

    private function canAccessReport(AnalyticalReportDefinition $report, PermissionContext $context): bool
    {
        $hasGate = $report->sourceModule !== '' || $report->requiredTool !== '';
        if ($this->guard === null || !$context->isAuthenticated() || !$hasGate) {
            return false;
        }
        $toolAllowed = $report->requiredTool === '' || $this->guard->canTool($context, $report->requiredTool);
        if (!$toolAllowed || $report->sourceModule === '') {
            return $toolAllowed;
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
        AnalyticalReportDefinition $report,
        PermissionContext $context,
    ): ?int {
        if (!$this->canAccessReport($report, $context) || $this->guard === null) {
            throw new PermissionDeniedException(sprintf(self::ERR_REPORT_ACCESS_DENIED, $report->key));
        }
        if ($report->sourceModule === '') {
            return null;
        }

        return $report->respectOwnerScope ? $this->resolveModuleOwnerActorId($report->sourceModule, $context) : null;
    }

    private function resolveModuleOwnerActorId(string $sourceModule, PermissionContext $context): ?int
    {
        if ($this->guard === null || $this->metadataRepository === null) {
            return null;
        }
        try {
            $module = $this->metadataRepository->findModule($sourceModule);
            $applyOwner = $this->guard->shouldApplyOwnerScope($module, $context);
        } catch (ModuleNotFoundException) {
            $applyOwner = $context->ownerScopeEnabled && !$context->isSuperuser;
        }

        return $applyOwner ? $context->actorUserId : null;
    }

    /**
     * @param list<array<string, mixed>> $rawRows
     * @return list<array<string, mixed>>
     */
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
