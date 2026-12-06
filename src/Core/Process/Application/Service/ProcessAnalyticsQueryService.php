<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Process\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Process\Domain\Model\ModuleProcessConfig;
use App\Core\Process\Domain\Model\StageOptionMetadata;
use App\Core\Process\Infrastructure\Repository\SqlProcessAnalyticsRepository;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Zero-hardcoding Process Analytics & Forecasting engine:
 *  - Quota Attainment (`process_targets` `#109`)
 *  - Nominal vs Weighted Forecast by close-month
 *  - Stage Funnel Conversion & Average Stage Velocity (hours)
 *  - Loss / Rejection Reasons Breakdown (`requires_reason_picklist_id`)
 *
 * Enforces active-tier isolation (`p_`/`h_`/`c_`/`s_`), fail-closed authentication,
 * SQL & record-level `canRecord` CBAC, Helpdesk `company_id` isolation, and `canField` redaction.
 *
 * @package App\Core\Process\Application\Service
 */
final readonly class ProcessAnalyticsQueryService
{

    private string $defaultPrefix;
    private SqlProcessAnalyticsRepository $analyticsRepo;
    private ProcessAnalyticsAggregator $aggregator;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
        ?SqlProcessAnalyticsRepository $analyticsRepo = null,
        private ?PermissionGuard $guard = null,
        ?ProcessAnalyticsAggregator $aggregator = null,
    ) {
        $this->defaultPrefix = $this->resolveActivePrefix($defaultPrefix, false);
        $this->analyticsRepo = $analyticsRepo ?? new SqlProcessAnalyticsRepository($pdo, $this->defaultPrefix);
        $this->aggregator = $aggregator ?? new ProcessAnalyticsAggregator();
    }

    /**
     * @return array<string, mixed>
     */
    public function buildAnalyticsSnapshot(
        string $moduleName,
        ?string $tablePrefix = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        $mod = strtolower(trim($moduleName));
        $activeGuard = $guard ?? $this->guard;
        if (
            $this->pdo === null
            || $mod === ''
            || $context === null
            || !$context->isAuthenticated()
            || $activeGuard === null
            || !$activeGuard->canView($context, 'module', $mod)
        ) {
            return $this->emptySnapshot();
        }

        $prefix = $this->resolveActivePrefix($tablePrefix);
        $procRepo = new SqlProcessMetadataRepository($this->pdo, $prefix);
        $cfg = $procRepo->findModuleProcessConfig($mod, $prefix);
        $table = $this->analyticsRepo->resolveModuleTable($prefix, $mod);
        if ($cfg === null || $table === null || $cfg->stageField === '') {
            return $this->emptySnapshot();
        }

        $targets = $this->loadAuthorizedTargets($prefix, $mod, $context, $activeGuard);
        $extraFields = array_values(array_filter(array_map(
            static fn(array $t): string => trim((string) ($t['metric_field'] ?? '')),
            $targets
        )));
        $stageMap = $procRepo->findStageOptions($mod, $cfg->stageField, $prefix);
        $rawRows = $this->analyticsRepo->loadActiveProcessRows($table, $cfg, $extraFields, $context, $activeGuard);
        $rows = $this->filterAuthorizedRows($rawRows, $mod, $context, $activeGuard);
        $sqlTotals = count($rows) === count($rawRows)
            ? $this->analyticsRepo->aggregateStageTotalsSql($table, $cfg, $context, $activeGuard)
            : [];
        $canReadAmount = $this->canReadField($context, $activeGuard, $mod, $cfg->amountField);
        $canReadWeighted = $this->canReadField($context, $activeGuard, $mod, $cfg->weightedAmountField);

        return [
            'configured'      => true,
            'amount_redacted' => !$canReadAmount,
            'quotas'          => $this->computeTargetAttainment(
                $targets,
                $mod,
                $rows,
                $cfg,
                $stageMap,
                $context,
                $activeGuard
            ),
            'forecast'        => $this->aggregator->computeMonthlyForecast(
                $rows,
                $cfg,
                $stageMap,
                $canReadAmount,
                $canReadWeighted
            ),
            'funnel'          => $this->aggregator->computeFunnelAndVelocity(
                $rows,
                $cfg,
                $stageMap,
                $canReadAmount,
                $sqlTotals
            ),
            'reasons'         => $this->aggregator->computeReasonsBreakdown(
                $rows,
                $cfg,
                $stageMap,
                $procRepo,
                $prefix
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySnapshot(): array
    {
        return [
            'configured' => false,
            'quotas'     => [],
            'forecast'   => [],
            'funnel'     => [],
            'reasons'    => [],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadAuthorizedTargets(
        string $prefix,
        string $mod,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        if (!$guard->canView($context, 'module', 'process_targets')) {
            return [];
        }
        $rawTargets = $this->analyticsRepo->fetchActiveTargetsForModule($prefix, $mod, $context, $guard);

        return array_values(array_filter(
            $rawTargets,
            static function (array $t) use ($context, $guard): bool {
                if ((int) ($t['special_access'] ?? 1) !== 1) {
                    return false;
                }
                $subject = $t + ['module_name' => 'process_targets'];
                if (!array_key_exists('owner', $subject) && !empty($subject['assignee_user_id'])) {
                    $subject['owner'] = (int) $subject['assignee_user_id'];
                }

                return $guard->canRecord($context, $subject, 'read');
            }
        ));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterAuthorizedRows(
        array $rows,
        string $mod,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        return array_values(array_filter(
            $rows,
            static fn(array $r): bool => ((int) ($r['special_access'] ?? 1) === 1)
                && $guard->canRecord($context, $r + ['module_name' => $mod], 'read')
        ));
    }

    private function canReadField(
        PermissionContext $context,
        PermissionGuard $guard,
        string $mod,
        ?string $field,
    ): bool {
        if (!$context->isAuthenticated()) {
            return false;
        }
        if ($field === null || trim($field) === '') {
            return true;
        }

        return $guard->canField($context, $mod, $field, 'read');
    }

    /**
     * @param list<array<string, mixed>>         $targets
     * @param list<array<string, mixed>>         $rows
     * @param array<string, StageOptionMetadata> $stageMap
     * @return list<array<string, mixed>>
     */
    private function computeTargetAttainment(
        array $targets,
        string $mod,
        array $rows,
        ModuleProcessConfig $cfg,
        array $stageMap,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $results = [];
        foreach ($targets as $t) {
            $isCount = ((string) ($t['metric_type'] ?? 'sum_field')) === 'count_records';
            $mField = (string) ($t['metric_field'] ?? $cfg->amountField ?? '');
            $allowed = $isCount || $this->canReadField($context, $guard, $mod, $mField);
            $actual = $allowed ? $this->aggregator->accumulateTargetActual($t, $rows, $cfg, $stageMap) : 0.0;
            $goal = $allowed ? max(0.0, (float) ($t['target_value'] ?? 0.0)) : 0.0;
            $pct = $goal > 0.0 ? round(($actual / $goal) * 100.0, 1) : 0.0;
            $results[] = [
                'id'             => (int) ($t['id'] ?? 0),
                'name'           => (string) ($t['name'] ?? ''),
                'target_value'   => $goal,
                'actual_value'   => round($actual, 2),
                'attainment_pct' => $pct,
                'currency'       => $allowed ? (string) ($t['currency'] ?? '') : '',
            ];
        }

        return $results;
    }

    private function resolveActivePrefix(?string $tablePrefix, bool $useDefault = true): string
    {
        $candidate = $tablePrefix !== null ? trim($tablePrefix) : '';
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
