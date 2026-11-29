<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportResult;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Application contract for listing, executing, and previewing parameterized analytical reports.
 *
 * @package App\Core\AnalyticalReports\Application\Contract
 */
interface AnalyticalReportEngineInterface
{
    /**
     * Returns all analytical reports accessible to the authenticated actor in the active tier.
     *
     * @return list<AnalyticalReportDefinition>
     */
    public function listAccessibleReports(PermissionContext $context): array;

    /**
     * Executes a registered analytical report with bound parameters and column summary computation.
     *
     * @param array<string, mixed> $rawParams
     */
    public function execute(
        string $reportKey,
        array $rawParams,
        PermissionContext $context,
    ): AnalyticalReportResult;

    /**
     * Executes a report and returns its structured JSON-serializable preview payload.
     *
     * @param array<string, mixed> $rawParams
     * @return array<string, mixed>
     */
    public function previewJson(
        string $reportKey,
        array $rawParams,
        PermissionContext $context,
    ): array;

    /**
     * Executes a report and renders its tabular HTML preview including automatic summary rows.
     *
     * @param array<string, mixed> $rawParams
     */
    public function previewHtml(
        string $reportKey,
        array $rawParams,
        PermissionContext $context,
    ): string;
}
