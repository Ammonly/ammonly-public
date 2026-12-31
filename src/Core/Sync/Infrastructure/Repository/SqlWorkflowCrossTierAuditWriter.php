<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Persists identity-map correlation entries, sync monitor rows, and workflow run statistics
 * for cross-tier Workflow synchronization.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlWorkflowCrossTierAuditWriter
{
    public function __construct(
        private SqlWorkflowCrossTierSchemaHelper $schema
    ) {
    }

    /**
     * @param callable(string, list<string>, array<string, mixed>, ?int): int $upsertCallback
     */
    public function persistSyncCorrelation(
        SyncIdentityMapPayloadDto $correlation,
        string $ruleExpression,
        callable $upsertCallback
    ): void {
        $panelPrefix = AppTier::panel()->prefix();
        $sTier = $correlation->sourceTier;
        $sMod = $correlation->sourceModule;
        $sId = $correlation->sourceRecordId;
        $tTier = $correlation->targetTier;
        $tMod = $correlation->targetModule;
        $tId = $correlation->targetRecordId;
        $hash = (string) ($correlation->sourceVersionHash ?? '');
        $workflowId = (int) ($correlation->profileId ?? 0);
        $now = date('Y-m-d H:i:s');
        if ($this->schema->tableExists(AppTier::panel()->coreTable('sync_identity_map'))) {
            $chk = $this->schema->prepareCached(
                "SELECT `id` FROM `{$panelPrefix}core_sync_identity_map` "
                . 'WHERE `source_tier` = :st AND `source_module` = :sm AND `source_record_id` = :sid '
                . 'AND `target_tier` = :tt AND `target_module` = :tm LIMIT 1'
            );
            $chk->execute([':st' => $sTier, ':sm' => $sMod, ':sid' => $sId, ':tt' => $tTier, ':tm' => $tMod]);
            if ($chk->fetchColumn() !== false) {
                $this->schema->prepareCached(
                    "UPDATE `{$panelPrefix}core_sync_identity_map` SET `target_record_id` = :tid, "
                    . '`source_version_hash` = :sh, `target_version_hash` = :th, `last_synced_at` = :ts '
                    . 'WHERE `source_tier` = :st AND `source_module` = :sm AND `source_record_id` = :sid '
                    . 'AND `target_tier` = :tt AND `target_module` = :tm'
                )->execute([
                    ':tid' => $tId, ':sh' => $hash, ':th' => $hash, ':ts' => $now,
                    ':st' => $sTier, ':sm' => $sMod, ':sid' => $sId, ':tt' => $tTier, ':tm' => $tMod,
                ]);
            } else {
                $this->schema->prepareCached(
                    "INSERT INTO `{$panelPrefix}core_sync_identity_map` "
                    . '(`source_tier`, `source_module`, `source_record_id`, `target_tier`, `target_module`, '
                    . '`target_record_id`, `profile_id`, `source_version_hash`, `target_version_hash`, '
                    . '`last_synced_at`) '
                    . 'VALUES (:st, :sm, :sid, :tt, :tm, :tid, :pid, :sh, :th, :ts)'
                )->execute([
                    ':st' => $sTier, ':sm' => $sMod, ':sid' => $sId, ':tt' => $tTier, ':tm' => $tMod,
                    ':tid' => $tId, ':pid' => $workflowId, ':sh' => $hash, ':th' => $hash, ':ts' => $now,
                ]);
            }
        }

        $shortHash = substr($hash, 0, 8);
        $uuid = sprintf('wf-%d-%s-%s-%d-%d-%s', $workflowId, $tTier, $sMod, $sId, $tId, $shortHash);
        $summary = json_encode([
            'workflow_id' => $workflowId, 'declarative_rule' => $ruleExpression, 'delta' => $shortHash,
        ]);
        $rowPayload = [
            'event_uuid' => $uuid, 'trace_id' => $uuid, 'profile_id' => $workflowId,
            'source_tier' => $sTier, 'source_module' => $sMod, 'module_name' => $sMod,
            'source_record_id' => $sId, 'target_tier' => $tTier, 'target_module' => $tMod,
            'target_record_id' => $tId, 'direction' => "{$sTier}_to_{$tTier}",
            'operation' => 'workflow_sync', 'http_method' => 'WORKFLOW',
            'endpoint_url' => "/workflows/{$workflowId}/{$sMod}", 'http_status' => 200,
            'status' => 'success', 'duration_ms' => 1,
            'payload_summary' => $summary, 'diff_summary' => $summary,
            'owner' => 1, 'created_by' => 1, 'special_access' => 1,
        ];
        foreach ($this->resolveExistingMonitorTables($sTier, $tTier) as $monitorTable) {
            $this->upsertMonitorAuditRow($monitorTable, $rowPayload, $upsertCallback);
        }
    }

    /** @return list<string> */
    private function resolveExistingMonitorTables(string $sourceTier, string $targetTier): array
    {
        $tables = [];
        $candidates = [
            AppTier::panel(),
            AppTier::tryFromProfile($sourceTier),
            AppTier::tryFromProfile($targetTier),
        ];
        foreach ($candidates as $tier) {
            $table = $tier?->moduleTable('sync_monitor');
            if ($table !== null && !in_array($table, $tables, true) && $this->schema->tableExists($table)) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    /**
     * @param array<string, mixed>                                           $rowPayload
     * @param callable(string, list<string>, array<string, mixed>, ?int): int $upsertCallback
     */
    private function upsertMonitorAuditRow(string $monitorTable, array $rowPayload, callable $upsertCallback): void
    {
        try {
            $upsertCallback($monitorTable, $this->schema->getColumns($monitorTable), $rowPayload, null);
        } catch (Exception $e) {
            $low = strtolower($e->getMessage());
            if (!str_contains($low, 'duplicate') && !str_contains($low, 'unique')) {
                error_log('[SqlWorkflowCrossTierAuditWriter] Audit log notice: ' . $e->getMessage());
            }
        }
    }

    public function resolveActiveSyncWorkflowId(int $defaultId, bool $allowManualMode = false): ?int
    {
        foreach ([AppTier::panel()->moduleTable('workflows'), AppTier::workspace()->moduleTable(
            'workflows')] as $table) {
            if (!$this->schema->tableExists($table)) {
                continue;
            }
            $probe = $this->probeWorkflowRowInTable($table, $defaultId, $allowManualMode);
            if ($probe['found']) {
                return $probe['id'];
            }
        }

        return $defaultId;
    }

    /**
     * @return array{found: bool, id: ?int}
     */
    private function probeWorkflowRowInTable(string $table, int $defaultId, bool $allowManualMode): array
    {
        try {
            $hasMode = in_array('execution_mode', $this->schema->getColumns($table), true);
            $selectCols = $hasMode
                ? '`id`, `status`, `special_access`, `execution_mode`'
                : '`id`, `status`, `special_access`';
            $stmt = $this->schema->prepareCached("SELECT {$selectCols} FROM `{$table}` WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $defaultId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $isRunnable = $this->isWorkflowRowRunnable($row, $allowManualMode);
                return ['found' => true, 'id' => $isRunnable ? (int) $row['id'] : null];
            }
        } catch (Exception $e) {
            error_log('[SqlWorkflowCrossTierAuditWriter] Resolve workflow fallback: ' . $e->getMessage());
        }

        return ['found' => false, 'id' => null];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isWorkflowRowRunnable(array $row, bool $allowManualMode): bool
    {
        $mode = strtolower((string) ($row['execution_mode'] ?? 'automatic'));
        $modeAllowed = $allowManualMode ? in_array($mode, ['automatic', 'manual'], true) : ($mode === 'automatic');

        return ($row['status'] ?? 'active') === 'active'
            && (int) ($row['special_access'] ?? 1) === 1
            && $modeAllowed;
    }

    /**
     * @param array<string, int> $stats
     * @param list<string>       $declarativeRules
     */
    public function recordWorkflowExecution(
        int $workflowId,
        string $direction,
        array $stats,
        int $durationMs,
        array $declarativeRules
    ): void {
        $now = date('Y-m-d H:i:s');
        $snapshot = (string) json_encode([
            'engine'            => 'WorkflowCrossTierSyncExecutor',
            'direction'         => $direction,
            'synced_records'    => $stats,
            'declarative_rules' => $declarativeRules,
            'executed_at'       => $now,
        ]);

        foreach ([AppTier::panel()->prefix(), AppTier::workspace()->prefix()] as $prefix) {
            $wfTable = $prefix . 'mod_workflows_records';
            $runsTable = $prefix . 'mod_workflow_runs_records';

            if ($this->schema->tableExists($wfTable)) {
                try {
                    $this->schema->prepareCached(
                        "UPDATE `{$wfTable}` SET `total_runs` = `total_runs` + 1, `last_run_at` = :ts WHERE `id` = :id"
                    )->execute([':ts' => $now, ':id' => $workflowId]);
                } catch (Exception $e) {
                    error_log('[SqlWorkflowCrossTierAuditWriter] Update workflow stats notice: ' . $e->getMessage());
                }
            }

            if ($this->schema->tableExists($runsTable)) {
                try {
                    $this->schema->prepareCached(
                        "INSERT INTO `{$runsTable}` "
                        . '(`workflow_id`, `record_id`, `trigger_type`, `status`, '
                        . '`execution_time_ms`, `context_snapshot`, `executed_at`) '
                        . 'VALUES (:wf, 1, :trig, :status, :ms, :snap, :ts)'
                    )->execute([
                        ':wf'     => $workflowId,
                        ':trig'   => 'workflow_sync',
                        ':status' => 'success',
                        ':ms'     => $durationMs,
                        ':snap'   => $snapshot,
                        ':ts'     => $now,
                    ]);
                } catch (Exception $e) {
                    error_log('[SqlWorkflowCrossTierAuditWriter] Insert workflow run notice: ' . $e->getMessage());
                }
            }
        }
    }
}
