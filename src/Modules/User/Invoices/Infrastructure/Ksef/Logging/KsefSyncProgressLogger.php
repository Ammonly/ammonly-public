<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Infrastructure\Ksef\Logging;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Persists real-time KSeF 2.0 session stages, item counters, 0..100% progress, and redacted HTTP telemetry
 * into both Panel (`p_logs_ksef_sync_records`, #1063) and CRM (`c_logs_ksef_sync_records`, #71) tables.
 */
final readonly class KsefSyncProgressLogger
{
    public function __construct(
        private PDO $pdo,
        private KsefLogRedactor $redactor = new KsefLogRedactor(),
        private bool $mirrorToCrmTable = true,
    ) {
    }

    /**
     * Opens a new KSeF synchronization progress log entry (0% queued/in_progress) and returns its primary ID.
     *
     * @param array<string, mixed> $context
     */
    public function startOperation(
        string $traceId,
        string $direction,
        string $environmentMode,
        int $totalItems = 1,
        array $context = [],
    ): int {
        $safeTotal = max(1, $totalItems);
        $metadata = isset($context['metadata']) && is_array($context['metadata'])
            ? json_encode($this->redactor->redactArray($context['metadata']), JSON_THROW_ON_ERROR)
            : null;

        $row = [
            'trace_id' => $traceId,
            'direction' => $direction,
            'operation_stage' => (string) ($context['operation_stage'] ?? 'pre_flight_xsd'),
            'sync_status' => 'in_progress',
            'total_items' => $safeTotal,
            'processed_items' => 0,
            'accepted_items' => 0,
            'rejected_items' => 0,
            'progress_percent' => 0,
            'attempt_number' => max(1, (int) ($context['attempt_number'] ?? 1)),
            'max_attempts' => max(1, (int) ($context['max_attempts'] ?? 5)),
            'structure_id' => $context['structure_id'] ?? null,
            'seller_nip' => $context['seller_nip'] ?? null,
            'invoice_module' => (string) ($context['invoice_module'] ?? 'invoices'),
            'invoice_id' => $context['invoice_id'] ?? null,
            'invoice_number' => $context['invoice_number'] ?? null,
            'environment_mode' => $environmentMode,
            'sanitized_metadata_json' => $metadata,
        ];

        $panelLogId = $this->insertIntoTable(AppTier::panel()->logsTable('ksef_sync'), $row);
        if ($this->mirrorToCrmTable && $this->tableExists(AppTier::crm()->logsTable('ksef_sync'))) {
            $this->insertIntoTable(AppTier::crm()->logsTable('ksef_sync'), $row);
        }

        return $panelLogId;
    }

    /**
     * Advances the stage, item counters, progress percentage (0..100%), and HTTP telemetry for an active log row.
     *
     * @param array<string, mixed> $telemetry
     */
    public function updateProgress(
        int $logId,
        string $stage,
        int $progressPercent,
        array $telemetry = [],
    ): void {
        $boundedPct = max(0, min(100, $progressPercent));
        $changes = [
            'operation_stage' => $stage,
            'progress_percent' => $boundedPct,
            'sync_status' => (string) ($telemetry['sync_status'] ?? 'in_progress'),
        ];

        $optionalKeys = [
            'processed_items', 'accepted_items', 'rejected_items', 'ksef_session_ref',
            'ksef_invoice_ref', 'ksef_number', 'upo_reference_number', 'http_method',
            'endpoint_path', 'http_status', 'duration_ms', 'ksef_exception_code',
            'error_message', 'next_retry_at', 'environment_mode',
        ];
        foreach ($optionalKeys as $key) {
            if (array_key_exists($key, $telemetry)) {
                $val = $telemetry[$key];
                if ($key === 'error_message' && is_string($val)) {
                    $val = mb_substr($this->redactor->redactInlineBearerOrPem($val), 0, 1000, 'UTF-8');
                }
                $changes[$key] = $val;
            }
        }
        if (isset($telemetry['metadata']) && is_array($telemetry['metadata'])) {
            $changes['sanitized_metadata_json'] = json_encode(
                $this->redactor->redactArray($telemetry['metadata']),
                JSON_THROW_ON_ERROR
            );
        }

        $this->updateTableById(AppTier::panel()->logsTable('ksef_sync'), $logId, $changes);
        if ($this->mirrorToCrmTable && $this->tableExists(AppTier::crm()->logsTable('ksef_sync'))) {
            $traceId = $this->findTraceIdByPanelId($logId);
            if ($traceId !== null) {
                $this->updateTableByTraceId(AppTier::crm()->logsTable('ksef_sync'), $traceId, $changes);
            }
        }
    }

    /**
     * Marks a KSeF synchronization operation as 100% completed (or partial_error if rejections > 0).
     *
     * @param array<string, mixed> $finalTelemetry
     */
    public function markCompleted(
        int $logId,
        int $totalItems,
        int $acceptedItems,
        int $rejectedItems = 0,
        array $finalTelemetry = [],
    ): void {
        $status = $rejectedItems > 0 ? 'partial_error' : 'completed';
        $this->updateProgress($logId, 'completed', 100, array_merge($finalTelemetry, [
            'sync_status' => $status,
            'processed_items' => $acceptedItems + $rejectedItems > 0 ? ($acceptedItems + $rejectedItems) : $totalItems,
            'accepted_items' => $acceptedItems,
            'rejected_items' => $rejectedItems,
        ]));
    }

    /**
     * Records a failure or safety-guard block with sanitized error diagnostics.
     *
     * @param array<string, mixed> $telemetry
     */
    public function markFailed(
        int $logId,
        string $stage,
        string $errorMessage,
        ?string $exceptionCode = null,
        bool $isSafetyBlock = false,
        array $telemetry = [],
    ): void {
        $currentPct = isset($telemetry['progress_percent']) ? (int) $telemetry['progress_percent'] : 0;
        $this->updateProgress($logId, $stage, $currentPct, array_merge($telemetry, [
            'sync_status' => $isSafetyBlock ? 'blocked_safety_guard' : 'failed',
            'ksef_exception_code' => $exceptionCode,
            'error_message' => $errorMessage,
        ]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findLogsForInvoice(int $invoiceId, string $invoiceModule = 'invoices', int $limit = 100): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        $safeLimit = max(1, min(500, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `trace_id`, `direction`, `operation_stage`, `sync_status`, `total_items`, '
            . '`processed_items`, `accepted_items`, `rejected_items`, `progress_percent`, `ksef_session_ref`, '
            . '`ksef_number`, `upo_reference_number`, `http_status`, `duration_ms`, `ksef_exception_code`, '
            . '`error_message`, `sanitized_metadata_json`, `created_at` '
            . "FROM `{$panelPrefix}logs_ksef_sync_records` WHERE `invoice_module` = :mod AND `invoice_id` = :iid "
            . 'ORDER BY `id` DESC LIMIT ' . $safeLimit
        );
        $stmt->execute([':mod' => $invoiceModule, ':iid' => $invoiceId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertIntoTable(string $table, array $row): int
    {
        SqlIdentifierValidator::assertIdentifier($table);
        $cols = [];
        $placeholders = [];
        $params = [];
        foreach ($row as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $cols[] = "`{$col}`";
            $placeholders[] = ":{$col}";
            $params[":{$col}"] = $val;
        }
        $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', $placeholders));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return isset($row['id']) ? (int) $row['id'] : (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function updateTableById(string $table, int $id, array $changes): void
    {
        SqlIdentifierValidator::assertIdentifier($table);
        $sets = [];
        $params = [':_id' => $id];
        foreach ($changes as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $sets[] = "`{$col}` = :{$col}";
            $params[":{$col}"] = $val;
        }
        $sql = sprintf('UPDATE `%s` SET %s WHERE `id` = :_id', $table, implode(', ', $sets));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function updateTableByTraceId(string $table, string $traceId, array $changes): void
    {
        SqlIdentifierValidator::assertIdentifier($table);
        $sets = [];
        $params = [':_trace' => $traceId];
        foreach ($changes as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $sets[] = "`{$col}` = :{$col}";
            $params[":{$col}"] = $val;
        }
        $sql = sprintf('UPDATE `%s` SET %s WHERE `trace_id` = :_trace', $table, implode(', ', $sets));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function findTraceIdByPanelId(int $panelLogId): ?string
    {
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare("SELECT `trace_id` FROM `{$panelPrefix}logs_ksef_sync_records` WHERE `id` = :id "
            . "LIMIT 1");
        $stmt->execute([':id' => $panelLogId]);
        $val = $stmt->fetchColumn();

        return is_string($val) && $val !== '' ? $val : null;
    }

    private function tableExists(string $table): bool
    {
        SqlIdentifierValidator::assertIdentifier($table);
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $stmt->fetchColumn() !== false;
    }
}
