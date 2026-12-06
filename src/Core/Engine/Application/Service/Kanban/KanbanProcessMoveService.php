<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Process\Application\Service\StageTransitionOrchestrator;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Checklist\Application\Service\ChecklistStageGuardService;
use App\Modules\Automation\Checklist\Infrastructure\Repository\SqlChecklistRepository;
use PDO;
use PDOException;

/**
 * Evaluates Checklist stage gates, required transition reasons, and enriched process metrics
 * during Kanban drag-and-drop or keyboard card moves.
 *
 * @package App\Core\Engine\Application\Service\Kanban
 */
final readonly class KanbanProcessMoveService
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix !== null && TierRegistry::isValidPrefix((string) (trim($tablePrefix)))
            ? trim($tablePrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        $this->tablePrefix = TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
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
        $table = (string) ($config['table'] ?? '');
        $statusCol = (string) ($config['status_col'] ?? '');
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table))) ?? $this->tablePrefix;
        $candidateData = [$statusCol => $newStatus];

        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $prefix . 'mod_checklist_records') !== []) {
            $chkGuard = new ChecklistStageGuardService(new SqlChecklistRepository($this->pdo, $prefix));
            $chkEval = $chkGuard->evaluateTransition($module, $recordId, $candidateData, $snapshot, $prefix);
            if ($chkEval['blocked_items'] !== []) {
                return [
                    'code'               => 'CHECKLIST_HARD_BLOCK',
                    'requires_checklist' => true,
                    'blocked_items'      => $chkEval['blocked_items'],
                    'message'            => 'Complete required checklist steps before advancing to this stage.',
                ];
            }
        }

        $procRepo = new SqlProcessMetadataRepository($this->pdo, $prefix);
        $orchestrator = new StageTransitionOrchestrator($procRepo);
        $procCfg = $procRepo->findModuleProcessConfig($module, $prefix);
        if ($procCfg !== null && $procCfg->transitionReasonField !== null && $transitionReason !== null) {
            $candidateData[$procCfg->transitionReasonField] = $transitionReason;
        }

        $reasonErrors = $orchestrator->validateTransition($module, $candidateData, $snapshot, $prefix);
        if ($reasonErrors !== []) {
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

        return null;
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
        $statusCol = (string) ($config['status_col'] ?? '');
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table))) ?? $this->tablePrefix;
        $procRepo = new SqlProcessMetadataRepository($this->pdo, $prefix);
        $procCfg = $procRepo->findModuleProcessConfig($module, $prefix);
        if ($procCfg === null || !SqlIdentifierValidator::isValid($table)) {
            return [];
        }

        $orchestrator = new StageTransitionOrchestrator($procRepo);
        $data = [$statusCol => $newStatus];
        if ($procCfg->transitionReasonField !== null && $transitionReason !== null && $transitionReason !== '') {
            $data[$procCfg->transitionReasonField] = $transitionReason;
        }
        $orchestrator->enrichWritePayload($module, $recordId, $data, $snapshot, $prefix);
        unset($data[$statusCol]);

        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $setClauses = [];
        $params = [':id' => $recordId];
        foreach ($data as $col => $val) {
            if (!isset($tableCols[$col]) || !SqlIdentifierValidator::isValid($col)) {
                continue;
            }
            $pKey = ':p_' . $col;
            $setClauses[] = SqlIdentifierValidator::quote($col) . ' = ' . $pKey;
            $params[$pKey] = $val;
        }

        if ($setClauses !== []) {
            $sql = 'UPDATE ' . SqlIdentifierValidator::quote($table)
                 . ' SET ' . implode(', ', $setClauses) . ' WHERE `id` = :id';
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($params);
            } catch (PDOException $e) {
                error_log('[KanbanProcessMoveService::persistEnrichedStageState] ' . $e->getMessage());
            }
        }

        $requirements = $orchestrator->describeStageRequirements($module, $newStatus, $prefix);

        return [
            'updated_fields'  => $data,
            'followup_preset' => $requirements['stage']['followup_preset'] ?? null,
            'stage_hint'      => $requirements['stage']['stage_hint'] ?? null,
        ];
    }
}
