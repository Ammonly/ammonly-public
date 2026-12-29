<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineKanbanSignalsRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineKanbanSignalsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Process\Application\Service\StageTransitionOrchestrator;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Checklist\Application\Service\ChecklistStageGuardService;
use App\Modules\Panel\Automation\Checklist\Infrastructure\Repository\SqlChecklistRepository;
use PDO;

/**
 * Evaluates Checklist stage gates, required transition reasons, and enriched process metrics
 * during Kanban drag-and-drop or keyboard card moves.
 *
 * @package App\Core\Engine\Application\Service\Kanban
 */
final readonly class KanbanProcessMoveService
{
    private ?PDO $pdo;
    private EngineKanbanSignalsRepositoryInterface $repository;
    private string $tablePrefix;

    public function __construct(
        PDO|EngineKanbanSignalsRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        ?EngineKanbanSignalsRepositoryInterface $repository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $repository
            ?? ($pdo instanceof EngineKanbanSignalsRepositoryInterface
                ? $pdo
                : new SqlEngineKanbanSignalsRepository($pdo));
        $resolved = $tablePrefix !== null && TierRegistry::isValidPrefix(trim($tablePrefix))
            ? trim($tablePrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        $this->tablePrefix = TierRegistry::isValidPrefix($resolved) ? $resolved : AppTier::panel()->prefix();
    }

    /**
     * Validates Checklist hard-blocks and stage reason requirements prior to card move.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>|null Non-null structured 422 payload when transition is gated.
     */
    public function evaluateMoveGates(
        array $config,
        string $module,
        int $recordId,
        string $newStatus,
        ?string $transitionReason,
        array $snapshot,
    ): ?array {
        if ($this->pdo === null) {
            return null;
        }
        $table = (string) ($config['table'] ?? '');
        $statusCol = (string) ($config['status_col'] ?? '');
        $prefix = TierRegistry::extractTablePrefix(strtolower($table)) ?? $this->tablePrefix;
        $candidateData = [$statusCol => $newStatus];

        $checklistBlock = $this->evaluateChecklistHardBlock($prefix, $module, $recordId, $candidateData, $snapshot);
        if ($checklistBlock !== null) {
            return $checklistBlock;
        }

        return $this->evaluateReasonGate(
            $this->pdo,
            $prefix,
            $module,
            $newStatus,
            $transitionReason,
            $candidateData,
            $snapshot
        );
    }

    /**
     * @param array<string, mixed> $candidateData
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>|null
     */
    private function evaluateReasonGate(
        PDO $pdo,
        string $prefix,
        string $module,
        string $newStatus,
        ?string $transitionReason,
        array $candidateData,
        array $snapshot,
    ): ?array {
        $procRepo = new SqlProcessMetadataRepository($pdo, $prefix);
        $orchestrator = new StageTransitionOrchestrator($procRepo);
        $procCfg = $procRepo->findModuleProcessConfig($module, $prefix);
        if ($procCfg !== null && $procCfg->transitionReasonField !== null && $transitionReason !== null) {
            $candidateData[$procCfg->transitionReasonField] = $transitionReason;
        }

        $reasonErrors = $orchestrator->validateTransition($module, $candidateData, $snapshot, $prefix);
        if ($reasonErrors === []) {
            return null;
        }
        $requirements = $orchestrator->describeStageRequirements($module, $newStatus, $prefix);

        return [
            'code'            => 'TRANSITION_REASON_REQUIRED',
            'requires_reason' => true,
            'reason_field'    => $requirements['reason_field'] ?? 'status_reason',
            'reason_options'  => $requirements['reason_options'] ?? [],
            'stage'           => $requirements['stage'] ?? null,
            'message'         => reset($reasonErrors) ?: 'Transition reason is required.',
        ];
    }

    /**
     * @param array<string, mixed> $candidateData
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>|null
     */
    private function evaluateChecklistHardBlock(
        string $prefix,
        string $module,
        int $recordId,
        array $candidateData,
        array $snapshot,
    ): ?array {
        $chkTable = $prefix . 'mod_checklist_records';
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $chkTable) === []) {
            return null;
        }
        $chkGuard = new ChecklistStageGuardService(new SqlChecklistRepository($this->pdo, $prefix));
        $chkEval = $chkGuard->evaluateTransition($module, $recordId, $candidateData, $snapshot, $prefix);

        return $chkEval['blocked_items'] !== [] ? [
            'code'               => 'CHECKLIST_HARD_BLOCK',
            'requires_checklist' => true,
            'blocked_items'      => $chkEval['blocked_items'],
            'message'            => 'Complete required checklist steps before advancing to this stage.',
        ] : null;
    }

    /**
     * Persists enriched process columns (`stage_entered_at`, `probability`, `weighted_amount`, `margin`, `reason`)
     * after the base status column update succeeds.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed> Updated process metrics & follow-up preset metadata.
     */
    public function persistEnrichedStageState(
        array $config,
        string $module,
        int $recordId,
        string $newStatus,
        ?string $transitionReason,
        array $snapshot,
    ): array {
        $table = (string) ($config['table'] ?? '');
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($table)) {
            return [];
        }
        $statusCol = (string) ($config['status_col'] ?? '');
        $prefix = TierRegistry::extractTablePrefix(strtolower($table)) ?? $this->tablePrefix;
        $procRepo = new SqlProcessMetadataRepository($this->pdo, $prefix);
        $procCfg = $procRepo->findModuleProcessConfig($module, $prefix);
        if ($procCfg === null) {
            return [];
        }

        $orchestrator = new StageTransitionOrchestrator($procRepo);
        $data = [$statusCol => $newStatus];
        if ($procCfg->transitionReasonField !== null && $transitionReason !== null && $transitionReason !== '') {
            $data[$procCfg->transitionReasonField] = $transitionReason;
        }
        $orchestrator->enrichWritePayload($module, $recordId, $data, $snapshot, $prefix);
        unset($data[$statusCol]);
        $this->repository->updateEnrichedStageColumns($table, $recordId, $data);

        $requirements = $orchestrator->describeStageRequirements($module, $newStatus, $prefix);

        return [
            'updated_fields'  => $data,
            'followup_preset' => $requirements['stage']['followup_preset'] ?? null,
            'stage_hint'      => $requirements['stage']['stage_hint'] ?? null,
        ];
    }
}
