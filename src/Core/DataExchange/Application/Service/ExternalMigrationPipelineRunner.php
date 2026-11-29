<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Service\RuntimeCachePurgerService;
use App\Core\DataExchange\Domain\Contract\ExternalMigrationPluginInterface;
use App\Core\DataExchange\Domain\Model\MigrationPreflightReportDto;
use App\Core\DataExchange\Domain\Model\MigrationRunContextDto;
use App\Core\DataExchange\Domain\Model\MigrationStepResultDto;
use App\Core\DataExchange\Domain\Model\MigrationVerifyReportDto;
use App\Core\DataExchange\Domain\Repository\ExternalIdMapRepositoryInterface;
use App\Core\DataExchange\Domain\Service\MigrationStepDependencySorter;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;

/**
 * Application orchestrator executing vendor-neutral external migration preflight, topological DAG steps,
 * selective `--only=<step>` truncation, search index refresh, and post-migration verification.
 */
final readonly class ExternalMigrationPipelineRunner
{
    public function __construct(
        private ExternalIdMapRepositoryInterface $idMapRepository,
        private MigrationStepDependencySorter $sorter = new MigrationStepDependencySorter(),
    ) {
    }

    /**
     * Resolves a registered migration plugin by source key (or auto-selects when exactly one is registered).
     *
     * @param list<ExternalMigrationPluginInterface> $plugins
     */
    public function resolvePlugin(array $plugins, string $sourceKey = ''): ExternalMigrationPluginInterface
    {
        if ($plugins === []) {
            throw new InvalidArgumentException('No external migration plugins are registered in extensions/*.');
        }

        $wanted = strtolower(trim($sourceKey));
        if ($wanted === '' && count($plugins) === 1) {
            return $plugins[0];
        }

        $available = [];
        foreach ($plugins as $plugin) {
            $key = strtolower(trim($plugin->getSourceSystemKey()));
            $available[] = $key;
            if ($key === $wanted) {
                return $plugin;
            }
        }

        throw new InvalidArgumentException(
            sprintf(
                "Unknown or unspecified migration source '%s'. Available sources: %s",
                $sourceKey,
                implode(', ', $available)
            )
        );
    }

    public function runPreflight(
        ExternalMigrationPluginInterface $plugin,
        MigrationRunContextDto $context,
    ): MigrationPreflightReportDto {
        return $plugin->preflight($context);
    }

    public function runReadinessAudit(
        ExternalMigrationPluginInterface $plugin,
        MigrationRunContextDto $context,
    ): MigrationPreflightReportDto {
        $auditContext = new MigrationRunContextDto(
            sourceSystem: $context->sourceSystem,
            rootDir: $context->rootDir,
            dryRun: $context->dryRun,
            truncateTarget: $context->truncateTarget,
            onlyStep: $context->onlyStep,
            options: [...$context->options, 'audit_readiness' => true],
        );
        if (method_exists($plugin, 'auditReadiness')) {
            return $plugin->auditReadiness($auditContext);
        }

        return $plugin->preflight($auditContext);
    }

    /**
     * Executes either all DAG steps in topological order or a single targeted `--only` step.
     *
     * @param (callable(string, MigrationStepResultDto): void)|null $onStepComplete
     * @return list<MigrationStepResultDto>
     */
    public function runSteps(
        ExternalMigrationPluginInterface $plugin,
        MigrationRunContextDto $context,
        ?callable $onStepComplete = null,
    ): array {
        $this->idMapRepository->ensureSchemaExists();
        $stepsToExecute = $this->sorter->sort($plugin->getSteps(), $context->onlyStep);
        $results = [];

        foreach ($stepsToExecute as $step) {
            if ($context->truncateTarget && !$context->dryRun) {
                $this->idMapRepository->purgeMappingsForStep(
                    $plugin->getSourceSystemKey(),
                    $step->getSourceEntities(),
                    $step->getTargetTables()
                );
            }

            $t0 = microtime(true);
            $stepResult = $step->execute($context, $this->idMapRepository);
            $measured = new MigrationStepResultDto(
                stepKey: $stepResult->stepKey,
                processedCount: $stepResult->processedCount,
                createdCount: $stepResult->createdCount,
                updatedCount: $stepResult->updatedCount,
                skippedCount: $stepResult->skippedCount,
                durationSeconds: $stepResult->durationSeconds > 0.0
                    ? $stepResult->durationSeconds
                    : round(microtime(true) - $t0, 4),
                warnings: $stepResult->warnings,
            );
            $results[] = $measured;
            if ($onStepComplete !== null) {
                $onStepComplete($step->getLabel(), $measured);
            }
        }

        if (!$context->dryRun && $results !== []) {
            TierRegistry::setRootDir($context->rootDir);
            $this->idMapRepository->optimizePostMigrationIndexes(TierRegistry::prefixes($context->rootDir));
            foreach (AppTier::cases() as $tier) {
                RuntimeCachePurgerService::purgeTier($context->rootDir, $tier, true, false);
            }
        }

        return $results;
    }

    public function runVerify(
        ExternalMigrationPluginInterface $plugin,
        MigrationRunContextDto $context,
    ): MigrationVerifyReportDto {
        $this->idMapRepository->ensureSchemaExists();

        return $plugin->verify($context, $this->idMapRepository);
    }
}
