<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;

/** SQL Persistence Repository for System-Plane On-Demand Vault Inbox Projections. */
final class SqlOnDemandInboxProjectionRepository
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';

    /** @var list<string> */
    private const array CORRELATION_COLUMNS = [
        'order_number', 'quote_number', 'invoice_number', 'contract_no', 'ticket_no',
        'complaint_number', 'return_number', 'inquiry_number', 'sold_item_no', 'vat_id', 'event_uuid',
    ];

    /** @var array<string, list<string>> */
    private const array MODULE_CORRELATION_COLUMNS = [
        'orders' => ['order_number'], 'quotes' => ['quote_number'], 'invoices' => ['invoice_number'],
        'contracts' => ['contract_no'], 'tickets' => ['ticket_no'], 'complaints' => ['complaint_number'],
        'returns' => ['return_number'], 'inquiries' => ['inquiry_number'], 'product_chats' => ['inquiry_number'],
        'sold_items' => ['sold_item_no'], 'companies' => ['vat_id'],
    ];

    private readonly SqlOnDemandInboxRelationSyncHelper $relationHelper;
    private bool $batchScopeActive = false;

    /** @var array<string, true> */
    private array $boundLeaseKeysInBatch = [];

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?string $storageRoot = null,
        ?SqlOnDemandInboxRelationSyncHelper $relationHelper = null,
    ) {
        $this->relationHelper = $relationHelper ?? new SqlOnDemandInboxRelationSyncHelper($this->pdo);
    }

    public function beginBatchScope(): void {
        [$this->batchScopeActive, $this->boundLeaseKeysInBatch] = [true, []];
        $this->relationHelper->beginBatchScope();
    }

    public function endBatchScope(): void {
        [$this->batchScopeActive, $this->boundLeaseKeysInBatch] = [false, []];
        $this->relationHelper->endBatchScope();
    }

    public function recordExistsInTable(AppTier $tier, string $moduleName, int $recordId): bool
    {
        $tableName = TierResidencyPolicy::resolveModuleTableName($tier, $moduleName)
            ?? $tier->moduleTable(TierResidencyPolicy::normalizeModuleSlug($moduleName));
        if ($recordId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $tableName)) {
            return false;
        }
        $qTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare("SELECT 1 FROM {$qTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $exists;
    }

    public function bindHydratedRecordToLease(
        AppTier $tier, string $moduleName, int $localRecordId, string $leaseUuid,
        ?string $expiresAt, bool $alreadyMarkedEphemeral = false,
    ): void {
        [$cleanLease, $normMod] = [trim($leaseUuid), TierResidencyPolicy::normalizeModuleSlug($moduleName)];
        $batchKey = $cleanLease . '|' . $normMod . '|' . $localRecordId;
        if (
            $localRecordId <= 0 || $cleanLease === '' || $normMod === ''
            || ($this->batchScopeActive && isset($this->boundLeaseKeysInBatch[$batchKey]))
        ) {
            return;
        }
        $expMicro = $this->normalizeExpiresMicro($expiresAt);
        if (!$alreadyMarkedEphemeral) {
            $this->markTargetRowEphemeral($tier, $normMod, $localRecordId, substr($expMicro, 0, 19));
        }
        $recsTable = $tier->coreTable('ephemeral_lease_records');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $recsTable)) {
            return;
        }
        $quotedRecs = SqlIdentifierValidator::quote($recsTable);
        $this->pdo->prepare(
            "DELETE FROM {$quotedRecs} WHERE `lease_uuid` = :lu AND `module_name` = :m AND `record_id` = :rid"
        )->execute([':lu' => $cleanLease, ':m' => $normMod, ':rid' => $localRecordId]);
        $this->pdo->prepare(
            "INSERT INTO {$quotedRecs} (`lease_uuid`, `module_name`, `record_id`, `expires_at`, `created_at`) "
            . 'VALUES (:lu, :m, :rid, :exp, :now)'
        )->execute([
            ':lu' => $cleanLease, ':m' => $normMod, ':rid' => $localRecordId,
            ':exp' => $expMicro, ':now' => gmdate(self::TS_MICRO),
        ]);
        if ($this->batchScopeActive) {
            $this->boundLeaseKeysInBatch[$batchKey] = true;
        }
    }

    /** @param array<string, mixed> $payload */
    public function applyLeaseStatusUpdate(AppTier $tier, array $payload): ?int
    {
        $leasesTable = $tier->coreTable('ephemeral_leases');
        $leaseUuid = trim((string) ($payload['lease_uuid'] ?? ''));
        if ($leaseUuid === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $leasesTable)) {
            return null;
        }
        $status = in_array($payload['status'] ?? '', ['ready', 'denied', 'expired', 'evicted'], true)
            ? (string) $payload['status'] : 'ready';
        $denial = isset($payload['denial_reason']) && trim((string) $payload['denial_reason']) !== ''
            ? mb_substr(trim((string) $payload['denial_reason']), 0, 64) : null;
        $rawExp = isset($payload['expires_at']) ? (string) $payload['expires_at'] : null;
        $expMicro = $this->normalizeExpiresMicro($rawExp);
        $now = gmdate(self::TS_MICRO);
        $quoted = SqlIdentifierValidator::quote($leasesTable);
        $this->pdo->prepare(
            "UPDATE {$quoted} SET `status` = :st, `denial_reason` = :dr, `hydrated_at` = :hyd, "
            . '`expires_at` = :exp, `updated_at` = :now WHERE `lease_uuid` = :lu'
        )->execute([
            ':st' => $status, ':dr' => $denial, ':hyd' => $status === 'ready' ? $now : null,
            ':exp' => $expMicro, ':now' => $now, ':lu' => $leaseUuid,
        ]);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quoted} WHERE `lease_uuid` = :lu LIMIT 1");
        $stmt->execute([':lu' => $leaseUuid]);
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $id !== false ? (int) $id : null;
    }

    /** @param array<string, mixed> $payload */
    public function upsertSharedResource(AppTier $tier, array $payload): ?int
    {
        $table = $tier->moduleTable('ephemeral_shared_resources');
        [$resourceUuid, $grantSelector] = [
            trim((string) ($payload['resource_uuid'] ?? '')),
            trim((string) ($payload['grant_selector'] ?? '')),
        ];
        if ($resourceUuid === '' || $grantSelector === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $table)) {
            return null;
        }
        $leaseUuid = trim((string) ($payload['_hydration_lease_uuid'] ?? ''));
        $expMicro = $this->normalizeExpiresMicro(
            isset($payload['_ephemeral_expires_at']) ? (string) $payload['_ephemeral_expires_at'] : null
        );
        $vaultRelPath = $this->stageOptionalVaultBlob($tier, $leaseUuid, $payload);
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quoted} WHERE `resource_uuid` = :ru LIMIT 1");
        $stmt->execute([':ru' => $resourceUuid]);
        $existingId = $stmt->fetchColumn();
        $stmt->closeCursor();
        $actions = is_array($payload['allowed_actions'] ?? null) ? array_values($payload['allowed_actions']) : ['view'];
        $rowValues = [
            'resource_uuid' => $resourceUuid, 'grant_selector' => $grantSelector,
            'grant_kind' => trim((string) ($payload['grant_kind'] ?? 'document_access')),
            'source_tier' => trim((string) ($payload['source_tier'] ?? 'workspace')),
            'source_module' => trim((string) ($payload['source_module'] ?? 'documents')),
            'source_record_id' => max(0, (int) ($payload['source_record_id'] ?? 0)),
            'title' => mb_substr(trim((string) ($payload['title'] ?? 'Shared Resource')), 0, 255),
            'content_json' => self::encodeJsonPayload($payload['content'] ?? ($payload['content_json'] ?? null)),
            'allowed_actions_json' => json_encode($actions) ?: '["view"]',
            'vault_relative_path' => $vaultRelPath ?? ($payload['vault_relative_path'] ?? null),
            'mime_type' => isset($payload['mime_type']) ? trim((string) $payload['mime_type']) : null,
            'file_size_bytes' => isset($payload['file_size_bytes']) ? (int) $payload['file_size_bytes'] : null,
            'is_ephemeral' => 1, 'ephemeral_expires_at' => substr($expMicro, 0, 19), 'special_access' => 1,
        ];
        $localId = $this->persistFilteredColumns($table, $rowValues, $existingId !== false ? (int) $existingId : null);
        if ($localId !== null && $leaseUuid !== '') {
            $this->bindHydratedRecordToLease(
                $tier, 'ephemeral_shared_resources', $localId, $leaseUuid, $expMicro, true
            );
        }
        return $localId;
    }

    /** @param array<string, mixed> $payload */
    public function upsertHydratedBusinessRecord(AppTier $tier, array $payload): ?int
    {
        $targetModule = TierResidencyPolicy::normalizeModuleSlug((string) ($payload['target_module'] ?? ''));
        $record = is_array($payload['record'] ?? null) ? $payload['record'] : [];
        $table = $this->resolveEligibleHydrationTable($tier, $targetModule, $record);
        if ($table === null) {
            return null;
        }
        $leaseUuid = trim((string) ($payload['_hydration_lease_uuid'] ?? ''));
        $expMicro = $this->normalizeExpiresMicro(
            isset($payload['_ephemeral_expires_at']) ? (string) $payload['_ephemeral_expires_at'] : null
        );
        [$record['is_ephemeral'], $record['ephemeral_expires_at']] = [1, substr($expMicro, 0, 19)];
        $children = [
            'messages' => is_array($record['_messages'] ?? null) ? $record['_messages'] : [],
            'items'    => is_array($record['_order_items'] ?? null) ? $record['_order_items'] : [],
            'comments' => is_array($record['_ticket_comments'] ?? null) ? $record['_ticket_comments'] : [],
        ];
        unset($record['id']);
        $record = $this->prepareHydratedRecordColumns($tier, $targetModule, $table, $record, $leaseUuid, $expMicro);
        if ($targetModule === 'digital_deliveries' && empty($record['order_id'])) {
            return null;
        }
        $existingId = $this->findExistingCorrelatedRowId($table, $record, $targetModule);
        if (in_array($targetModule, ['inquiries', 'product_chats'], true)) {
            $record = $this->relationHelper->prepareHydratedInquiryColumns($tier, $record, $existingId);
        }
        $localId = $this->persistFilteredColumns($table, $record, $existingId);
        if ($localId !== null) {
            $this->syncHydratedChildRelations(
                $tier, $targetModule, $localId, $record, $children, $leaseUuid, $expMicro
            );
            if ($leaseUuid !== '') {
                $this->bindHydratedRecordToLease($tier, $targetModule, $localId, $leaseUuid, $expMicro, true);
            }
        }
        return $localId;
    }

    /** @param array<string, mixed> $record */
    private function resolveEligibleHydrationTable(AppTier $tier, string $targetModule, array $record): ?string
    {
        $table = $targetModule !== '' ? TierResidencyPolicy::resolveModuleTableName($tier, $targetModule) : null;
        $ok = $record !== [] && $table !== null
            && TierResidencyPolicy::isEphemeralBusinessModule($targetModule)
            && SqlTableSchemaHelper::tableExists($this->pdo, $table);
        return $ok ? $table : null;
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function prepareHydratedRecordColumns(
        AppTier $tier, string $targetModule, string $table, array $record, string $leaseUuid, string $expMicro,
    ): array {
        $localCompanyId = $targetModule !== 'companies'
            ? $this->relationHelper->resolveAndLinkLocalCompanyId($tier, $record) : null;
        if ($localCompanyId !== null) {
            $record['company_id'] = $localCompanyId;
        }
        $record = $this->relationHelper->attachCorrelatedParentForeignKeys($tier, $targetModule, $record);
        if ($targetModule === 'orders') {
            [$record['billing_address'], $record['shipping_address']] = [
                $record['billing_address'] ?? '{}', $record['shipping_address'] ?? '{}',
            ];
            $cid = $this->relationHelper->resolveOrCreateOrderContactId(
                $tier, $table, $record, substr($expMicro, 0, 19)
            );
            if ($cid > 0) {
                $record['contact_id'] = $cid;
                $leaseUuid !== '' && $this->bindHydratedRecordToLease(
                    $tier, 'contacts', $cid, $leaseUuid, $expMicro, true
                );
            }
        }
        return $record;
    }

    /** @param array<string, mixed> $record @param array<string, list<array<string, mixed>>> $children */
    private function syncHydratedChildRelations(
        AppTier $tier, string $m, int $id, array $record, array $children, string $lu, string $exp,
    ): void {
        if ($m === 'companies' && !empty($record['is_verified'])) {
            $rawActor = (int) ($record['_actor_id'] ?? ($record['owner'] ?? 0));
            $cid = $this->relationHelper->bindVerifiedCompanyToLocalCustomer(
                $tier, $id, $rawActor > 0 ? $rawActor : null, substr($exp, 0, 19)
            );
            if ($cid !== null && $cid > 0 && $lu !== '') {
                $this->bindHydratedRecordToLease($tier, 'contacts', $cid, $lu, $exp, true);
            }
        } elseif ($m === 'orders' && $children['items'] !== []) {
            $this->relationHelper->syncHydratedOrderItems($tier, $id, $children['items']);
        } elseif ($m === 'tickets' && $children['comments'] !== []) {
            $this->relationHelper->syncHydratedTicketComments($tier, $id, $children['comments']);
        } elseif (in_array($m, ['inquiries', 'product_chats'], true) && $children['messages'] !== []) {
            $this->relationHelper->syncHydratedInquiryMessages($tier, $id, $children['messages']);
        }
    }

    private function markTargetRowEphemeral(AppTier $tier, string $normMod, int $localRecordId, string $expSec): void
    {
        $targetTable = TierResidencyPolicy::resolveModuleTableName($tier, $normMod);
        $cols = $targetTable !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $targetTable) : [];
        if ($targetTable === null || !isset($cols['is_ephemeral'], $cols['ephemeral_expires_at'])) {
            return;
        }
        $quotedTarget = SqlIdentifierValidator::quote($targetTable);
        $this->pdo->prepare(
            "UPDATE {$quotedTarget} SET `is_ephemeral` = 1, `ephemeral_expires_at` = :exp WHERE `id` = :id"
        )->execute([':exp' => $expSec, ':id' => $localRecordId]);
    }

    /** @param array<string, mixed> $record */
    private function findExistingCorrelatedRowId(string $table, array $record, string $targetModule = ''): ?int
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $quoted = SqlIdentifierValidator::quote($table);
        $foundId = null;
        foreach (self::MODULE_CORRELATION_COLUMNS[$targetModule] ?? self::CORRELATION_COLUMNS as $col) {
            $val = $record[$col] ?? null;
            if (!isset($cols[$col]) || !((is_int($val) && $val > 0) || (is_string($val) && trim($val) !== ''))) {
                continue;
            }
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM {$quoted} WHERE " . SqlIdentifierValidator::quote($col) . ' = :v LIMIT 1'
            );
            $stmt->execute([':v' => is_string($val) ? trim($val) : $val]);
            $id = $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($id !== false) {
                $foundId = (int) $id;
                break;
            }
        }
        return $foundId;
    }

    /** @param array<string, mixed> $values */
    private function persistFilteredColumns(string $table, array $values, ?int $existingId): ?int
    {
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $filtered = [];
        foreach ($values as $col => $val) {
            if (is_string($col) && $col !== 'id' && !str_starts_with($col, '_') && isset($schemaCols[$col])) {
                $filtered[$col] = is_array($val) ? self::encodeJsonPayload($val) : $val;
            }
        }
        if ($filtered === []) {
            return $existingId;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        if ($existingId !== null && $existingId > 0) {
            [$sets, $params] = [[], [':_id' => $existingId]];
            foreach ($filtered as $col => $val) {
                $sets[] = SqlIdentifierValidator::quote($col) . ' = :u_' . $col;
                $params[':u_' . $col] = $val;
            }
            $this->pdo->prepare("UPDATE {$quotedTable} SET " . implode(', ', $sets) . ' WHERE `id` = :_id')
                ->execute($params);
            return $existingId;
        }
        [$colSql, $phSql, $params] = [[], [], []];
        foreach ($filtered as $col => $val) {
            $colSql[] = SqlIdentifierValidator::quote($col);
            $phSql[] = ':i_' . $col;
            $params[':i_' . $col] = $val;
        }
        $this->pdo->prepare(
            "INSERT INTO {$quotedTable} (" . implode(', ', $colSql) . ') VALUES (' . implode(', ', $phSql) . ')'
        )->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $payload */
    private function stageOptionalVaultBlob(AppTier $tier, string $leaseUuid, array $payload): ?string
    {
        $b64 = is_string($payload['_vault_blob_base64'] ?? null) ? trim($payload['_vault_blob_base64']) : '';
        $rawName = is_string($payload['_vault_filename'] ?? null) ? trim($payload['_vault_filename']) : '';
        $binary = ($b64 !== '' && $rawName !== '' && preg_match('/^[\da-f-]{36}$/i', $leaseUuid) === 1)
            ? base64_decode($b64, true) : false;
        if ($binary === false) {
            return null;
        }
        $cleaned = preg_replace('/[^\w.-]/', '_', basename($rawName));
        $baseName = (is_string($cleaned) && $cleaned !== '') ? $cleaned : 'resource.bin';
        $relPath = strtolower($leaseUuid) . '/' . $baseName;
        $vaultBase = rtrim($this->storageRoot ?? InstanceConfigPaths::rootDir(), '/\\')
            . '/storage/' . $tier->folderName() . '/ephemeral_vault';
        $leaseDir = $vaultBase . '/' . strtolower($leaseUuid);
        !is_dir($leaseDir) && @mkdir($leaseDir, 0750, true);
        $targetPath = SafeStoragePathResolver::resolveWritable($vaultBase, $relPath);
        if ($targetPath === null) {
            return null;
        }
        file_put_contents($targetPath, $binary);
        return $relPath;
    }

    private static function encodeJsonPayload(mixed $value): string {
        if (is_string($value)) {
            return trim($value) !== '' ? trim($value) : '{}';
        }
        $encoded = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : false;
        return is_string($encoded) ? $encoded : '{}';
    }

    private function normalizeExpiresMicro(?string $raw): string {
        $ts = ($raw !== null && trim($raw) !== '') ? strtotime(trim($raw) . ' UTC') : false;
        return gmdate(self::TS_MICRO, $ts !== false ? $ts : (time() + 1800));
    }
}
