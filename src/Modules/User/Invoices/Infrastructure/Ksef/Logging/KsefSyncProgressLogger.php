<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Infrastructure\Ksef\Logging;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Persists real-time KSeF 2.0 session stages, item counters, 0..100% progress, and redacted HTTP telemetry.
 *
 * Strictly honors 4-tier isolation:
 * - On `panel` (`p_`), writes directly to `p_logs_ksef_sync_records` (`#1063`).
 * - On `crm` (`c_`), writes exclusively to local staging `c_logs_ksef_sync_records` and enqueues redacted
 *   `logs_ksef` telemetry events in `c_core_sync_outbox` for unidirectional collection by Panel (`#1063`).
 */
final readonly class KsefSyncProgressLogger
{
    private const array SYNCABLE_LOG_COLUMNS = [
        'trace_id', 'direction', 'operation_stage', 'sync_status', 'total_items', 'processed_items',
        'accepted_items', 'rejected_items', 'progress_percent', 'attempt_number', 'max_attempts',
        'next_retry_at', 'structure_id', 'seller_nip', 'invoice_module', 'invoice_id', 'invoice_number',
        'environment_mode', 'ksef_session_ref', 'ksef_invoice_ref', 'ksef_number', 'upo_reference_number',
        'http_method', 'endpoint_path', 'http_status', 'duration_ms', 'ksef_exception_code',
        'error_message', 'sanitized_metadata_json',
    ];

    private AppTier $tier;

    public function __construct(
        private PDO $pdo,
        private KsefLogRedactor $redactor = new KsefLogRedactor(),
        ?AppTier $activeTier = null,
    ) {
        $this->tier = $activeTier ?? (new TierPrefixResolver(pdo: $this->pdo))->resolveTier();
    }

    /**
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

        $logId = $this->insertIntoTable($this->primaryLogTable(), $row);
        $this->enqueueToSyncOutboxIfWorkloadTier($logId);

        return $logId;
    }

    /**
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

        $this->updateTableById($this->primaryLogTable(), $logId, $changes);
        $this->enqueueToSyncOutboxIfWorkloadTier($logId);
    }

    /**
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
        $table = $this->primaryLogTable();
        if (!$this->tableExists($table)) {
            return [];
        }
        $safeLimit = max(1, min(500, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `trace_id`, `direction`, `operation_stage`, `sync_status`, `total_items`, '
            . '`processed_items`, `accepted_items`, `rejected_items`, `progress_percent`, `ksef_session_ref`, '
            . '`ksef_number`, `upo_reference_number`, `http_status`, `duration_ms`, `ksef_exception_code`, '
            . '`error_message`, `sanitized_metadata_json`, `created_at` '
            . "FROM `{$table}` WHERE `invoice_module` = :mod AND `invoice_id` = :iid "
            . 'ORDER BY `id` DESC LIMIT ' . $safeLimit
        );
        $stmt->execute([':mod' => $invoiceModule, ':iid' => $invoiceId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Idempotently ingests a synced workload-tier `logs_ksef` payload into Panel's `p_logs_ksef_sync_records`.
     *
     * @param array<string, mixed> $payload
     */
    public static function ingestOutboxLogToPanel(PDO $panelPdo, array $payload): int
    {
        $traceId = trim((string) ($payload['trace_id'] ?? ''));
        if ($traceId === '') {
            return 0;
        }
        $redactor = new KsefLogRedactor();
        $clean = self::sanitizeOutboxPayload($payload, $redactor);

        $panelLogger = new self($panelPdo, $redactor, AppTier::panel());
        $panelTable = AppTier::panel()->logsTable('ksef_sync');
        $existingId = $panelLogger->findIdByTraceId($panelTable, $traceId);
        if ($existingId !== null) {
            unset($clean['trace_id']);
            if ($clean !== []) {
                $panelLogger->updateTableById($panelTable, $existingId, $clean);
            }

            return $existingId;
        }

        return $panelLogger->insertIntoTable($panelTable, $clean);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function sanitizeOutboxPayload(array $payload, KsefLogRedactor $redactor): array
    {
        $clean = [];
        foreach (self::SYNCABLE_LOG_COLUMNS as $col) {
            if (!array_key_exists($col, $payload)) {
                continue;
            }
            $val = $payload[$col];
            if ($col === 'error_message' && is_string($val)) {
                $val = mb_substr($redactor->redactInlineBearerOrPem($val), 0, 1000, 'UTF-8');
            } elseif ($col === 'sanitized_metadata_json' && is_string($val) && $val !== '') {
                $decoded = json_decode($val, true);
                $val = is_array($decoded)
                    ? json_encode($redactor->redactArray($decoded), JSON_THROW_ON_ERROR)
                    : $redactor->redactInlineBearerOrPem($val);
            }
            $clean[$col] = $val;
        }

        return $clean;
    }

    private function primaryLogTable(): string
    {
        $candidate = $this->tier->logsTable('ksef_sync');
        if ($this->tableExists($candidate)) {
            return $candidate;
        }
        if ($this->tier->isControlPlane() && $this->tableExists(AppTier::crm()->logsTable('ksef_sync'))) {
            return AppTier::crm()->logsTable('ksef_sync');
        }

        return $candidate;
    }

    private function enqueueToSyncOutboxIfWorkloadTier(int $logId): void
    {
        if ($this->tier->isControlPlane() || $logId <= 0) {
            return;
        }
        $outboxTable = $this->tier->prefix() . 'core_sync_outbox';
        $logTable = $this->tier->logsTable('ksef_sync');
        if (!$this->tableExists($outboxTable) || !$this->tableExists($logTable)) {
            return;
        }
        $cols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", self::SYNCABLE_LOG_COLUMNS));
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM `{$logTable}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $logId]);
        $snapshot = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($snapshot)) {
            return;
        }
        (new SqlCoreSyncOutboxRepository($this->pdo, $this->tier))->enqueue('logs_ksef', $logId, 'upsert', $snapshot);
    }

    /** @param array<string, mixed> $row */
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
        $this->pdo->prepare($sql)->execute($params);

        return isset($row['id']) ? (int) $row['id'] : (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $changes */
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
        $this->pdo->prepare($sql)->execute($params);
    }

    private function findIdByTraceId(string $table, string $traceId): ?int
    {
        SqlIdentifierValidator::assertIdentifier($table);
        $stmt = $this->pdo->prepare("SELECT `id` FROM `{$table}` WHERE `trace_id` = :t LIMIT 1");
        $stmt->execute([':t' => $traceId]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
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
