<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use PDO;

/**
 * SQL Persistence Repository for System-Plane On-Demand Vault Inbox Projections.
 */
final readonly class SqlOnDemandInboxProjectionRepository
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';

    /** @var list<string> Natural unique/correlation columns checked to avoid duplicate inserts on On-Demand tiers. */
    private const array CORRELATION_COLUMNS = [
        'crm_order_id', 'order_number', 'crm_quote_id', 'quote_number', 'crm_invoice_id', 'invoice_number',
        'crm_contract_id', 'crm_project_id', 'crm_ticket_id', 'crm_inquiry_id', 'inquiry_number',
        'crm_delivery_id', 'crm_sold_item_id', 'crm_contact_id', 'crm_company_id', 'event_uuid',
    ];

    public function __construct(private PDO $pdo, private ?string $storageRoot = null)
    {
    }

    public function recordExistsInTable(AppTier $tier, string $moduleName, int $recordId): bool
    {
        $tableName = TierResidencyPolicy::resolveModuleTableName($tier, $moduleName)
            ?? $tier->moduleTable(TierResidencyPolicy::normalizeModuleSlug($moduleName));
        if ($recordId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $tableName)) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare("SELECT 1 FROM {$quoted} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $exists;
    }

    public function bindHydratedRecordToLease(
        AppTier $tier, string $moduleName, int $localRecordId, string $leaseUuid, ?string $expiresAt,
    ): void {
        $cleanLease = trim($leaseUuid);
        $normMod = TierResidencyPolicy::normalizeModuleSlug($moduleName);
        if ($localRecordId <= 0 || $cleanLease === '' || $normMod === '') {
            return;
        }
        $expMicro = $this->normalizeExpiresMicro($expiresAt);
        $this->markTargetRowEphemeral($tier, $normMod, $localRecordId, substr($expMicro, 0, 19));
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
        $expMicro = $this->normalizeExpiresMicro(
            isset($payload['expires_at']) ? (string) $payload['expires_at'] : null
        );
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
        $resourceUuid = trim((string) ($payload['resource_uuid'] ?? ''));
        $grantSelector = trim((string) ($payload['grant_selector'] ?? ''));
        if ($resourceUuid === '' || $grantSelector === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $table)) {
            return null;
        }
        $leaseUuid = trim((string) ($payload['_hydration_lease_uuid'] ?? ''));
        $expMicro = $this->normalizeExpiresMicro(
            isset($payload['_ephemeral_expires_at']) ? (string) $payload['_ephemeral_expires_at'] : null
        );
        $vaultRelPath = $this->stageOptionalVaultBlob($tier, $leaseUuid, $payload);
        $contentJson = self::encodeJsonPayload($payload['content'] ?? ($payload['content_json'] ?? null));
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quoted} WHERE `resource_uuid` = :ru LIMIT 1");
        $stmt->execute([':ru' => $resourceUuid]);
        $existingId = $stmt->fetchColumn();
        $stmt->closeCursor();
        $actions = is_array($payload['allowed_actions'] ?? null) ? array_values($payload['allowed_actions']) : ['view'];
        $rowValues = [
            'resource_uuid' => $resourceUuid, 'grant_selector' => $grantSelector,
            'grant_kind' => trim((string) ($payload['grant_kind'] ?? 'document_access')),
            'source_tier' => trim((string) ($payload['source_tier'] ?? 'crm')),
            'source_module' => trim((string) ($payload['source_module'] ?? 'documents')),
            'source_record_id' => max(0, (int) ($payload['source_record_id'] ?? 0)),
            'title' => mb_substr(trim((string) ($payload['title'] ?? 'Shared Resource')), 0, 255),
            'content_json' => $contentJson, 'allowed_actions_json' => json_encode($actions) ?: '["view"]',
            'vault_relative_path' => $vaultRelPath ?? ($payload['vault_relative_path'] ?? null),
            'mime_type' => isset($payload['mime_type']) ? trim((string) $payload['mime_type']) : null,
            'file_size_bytes' => isset($payload['file_size_bytes']) ? (int) $payload['file_size_bytes'] : null,
            'is_ephemeral' => 1, 'ephemeral_expires_at' => substr($expMicro, 0, 19), 'special_access' => 1,
        ];
        $localId = $this->persistFilteredColumns($table, $rowValues, $existingId !== false ? (int) $existingId : null);
        if ($localId !== null && $leaseUuid !== '') {
            $this->bindHydratedRecordToLease($tier, 'ephemeral_shared_resources', $localId, $leaseUuid, $expMicro);
        }
        return $localId;
    }

    /** @param array<string, mixed> $payload */
    public function upsertHydratedBusinessRecord(AppTier $tier, array $payload): ?int
    {
        $targetModule = TierResidencyPolicy::normalizeModuleSlug((string) ($payload['target_module'] ?? ''));
        $record = is_array($payload['record'] ?? null) ? $payload['record'] : [];
        $table = TierResidencyPolicy::resolveModuleTableName($tier, $targetModule);
        if (
            $targetModule === '' || $record === [] || $table === null
            || !TierResidencyPolicy::isEphemeralBusinessModule($targetModule)
            || !SqlTableSchemaHelper::tableExists($this->pdo, $table)
        ) {
            return null;
        }
        $leaseUuid = trim((string) ($payload['_hydration_lease_uuid'] ?? ''));
        $expMicro = $this->normalizeExpiresMicro(
            isset($payload['_ephemeral_expires_at']) ? (string) $payload['_ephemeral_expires_at'] : null
        );
        $record['is_ephemeral'] = 1;
        $record['ephemeral_expires_at'] = substr($expMicro, 0, 19);
        $messages = is_array($record['_messages'] ?? null) ? $record['_messages'] : [];
        unset($record['id']);
        $existingId = $this->findExistingCorrelatedRowId($table, $record);
        $isInquiry = in_array($targetModule, ['inquiries', 'product_chats'], true);
        if ($targetModule === 'orders') {
            $record = $this->ensureOrderRequiredColumns($tier, $table, $record, $leaseUuid, $expMicro);
        } elseif ($isInquiry) {
            $record = $this->prepareHydratedInquiryColumns($tier, $record, $existingId);
        }
        $localId = $this->persistFilteredColumns($table, $record, $existingId);
        if ($localId !== null && $isInquiry && $messages !== []) {
            $this->syncHydratedInquiryMessages($tier, $localId, $messages);
        }
        if ($localId !== null && $leaseUuid !== '') {
            $this->bindHydratedRecordToLease($tier, $targetModule, $localId, $leaseUuid, $expMicro);
        }
        return $localId;
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function prepareHydratedInquiryColumns(AppTier $tier, array $record, ?int $existingId): array
    {
        if ($existingId === null) {
            $record['thread_token'] = 'od_' . bin2hex(random_bytes(16));
        } else {
            unset($record['thread_token']);
        }
        $crmProdId = (int) ($record['_crm_product_id'] ?? 0);
        $prodTbl = $tier->moduleTable('products');
        if ($crmProdId > 0 && SqlTableSchemaHelper::hasColumn($this->pdo, $prodTbl, 'crm_product_id')) {
            $qProd = SqlIdentifierValidator::quote($prodTbl);
            $stmt = $this->pdo->prepare("SELECT `id` FROM {$qProd} WHERE `crm_product_id` = :cpid LIMIT 1");
            $stmt->execute([':cpid' => $crmProdId]);
            $pid = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($pid > 0) {
                $record['product_id'] = $pid;
            }
        }
        return $record;
    }

    /** @param list<array<string, mixed>> $messages */
    private function syncHydratedInquiryMessages(AppTier $tier, int $chatId, array $messages): void
    {
        $msgTbl = $tier->moduleTable('product_chat_messages');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $msgTbl)) {
            return;
        }
        $qMsg = SqlIdentifierValidator::quote($msgTbl);
        $this->pdo->prepare("DELETE FROM {$qMsg} WHERE `chat_id` = :cid")->execute([':cid' => $chatId]);
        $ins = $this->pdo->prepare(
            "INSERT INTO {$qMsg} (`chat_id`, `sender_type`, `sender_name`, `message`, `crm_message_id`, `created_at`) "
            . 'VALUES (:cid, :st, :sn, :msg, :cmid, :cat)'
        );
        foreach ($messages as $m) {
            $ins->execute([
                ':cid' => $chatId, ':st' => ($m['sender_type'] ?? '') === 'agent' ? 'agent' : 'customer',
                ':sn' => mb_substr(trim((string) ($m['sender_name'] ?? 'Customer')), 0, 128) ?: 'Customer',
                ':msg' => (string) ($m['message'] ?? ''),
                ':cmid' => isset($m['id']) && (int) $m['id'] > 0 ? (int) $m['id'] : null,
                ':cat' => trim((string) ($m['created_at'] ?? '')) ?: gmdate(self::TS_MICRO),
            ]);
        }
    }

    private function markTargetRowEphemeral(AppTier $tier, string $normMod, int $localRecordId, string $expSec): void
    {
        $targetTable = TierResidencyPolicy::resolveModuleTableName($tier, $normMod);
        if ($targetTable === null || !SqlTableSchemaHelper::tableExists($this->pdo, $targetTable)) {
            return;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $targetTable);
        if (isset($cols['is_ephemeral'], $cols['ephemeral_expires_at'])) {
            $quotedTarget = SqlIdentifierValidator::quote($targetTable);
            $this->pdo->prepare(
                "UPDATE {$quotedTarget} SET `is_ephemeral` = 1, `ephemeral_expires_at` = :exp WHERE `id` = :id"
            )->execute([':exp' => $expSec, ':id' => $localRecordId]);
        }
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function ensureOrderRequiredColumns(
        AppTier $tier, string $ordersTable, array $record, string $leaseUuid, string $expMicro,
    ): array {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $record['billing_address'] ??= '{}';
        $record['shipping_address'] ??= '{}';
        $contactsTable = $tier->moduleTable('contacts');
        if (
            !isset($cols['contact_id']) || !empty($record['contact_id'])
            || !SqlTableSchemaHelper::tableExists($this->pdo, $contactsTable)
        ) {
            return $record;
        }
        $email = strtolower(trim((string) ($record['contact_email'] ?? ''))) ?: 'ephemeral-lease@invalid.local';
        $qContacts = SqlIdentifierValidator::quote($contactsTable);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$qContacts} WHERE LOWER(`email`) = :em LIMIT 1");
        $stmt->execute([':em' => $email]);
        $contactId = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($contactId === false) {
            $contactId = $this->persistFilteredColumns($contactsTable, [
                'first_name' => 'Customer', 'last_name' => 'Lease', 'email' => $email,
                'is_ephemeral' => 1, 'ephemeral_expires_at' => substr($expMicro, 0, 19), 'special_access' => 1,
            ], null);
        }
        $resolvedId = is_numeric($contactId) ? (int) $contactId : 0;
        if ($resolvedId > 0) {
            $record['contact_id'] = $resolvedId;
            if ($leaseUuid !== '') {
                $this->bindHydratedRecordToLease($tier, 'contacts', $resolvedId, $leaseUuid, $expMicro);
            }
        }
        return $record;
    }

    /** @param array<string, mixed> $record */
    private function findExistingCorrelatedRowId(string $table, array $record): ?int
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $quoted = SqlIdentifierValidator::quote($table);
        $foundId = null;
        foreach (self::CORRELATION_COLUMNS as $col) {
            $val = $record[$col] ?? null;
            if (!isset($cols[$col]) || !((is_int($val) && $val > 0) || (is_string($val) && trim($val) !== ''))) {
                continue;
            }
            $qCol = SqlIdentifierValidator::quote($col);
            $stmt = $this->pdo->prepare("SELECT `id` FROM {$quoted} WHERE {$qCol} = :v LIMIT 1");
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
        $binary = ($b64 !== '' && $rawName !== '' && preg_match('/^[0-9a-f-]{36}$/i', $leaseUuid) === 1)
            ? base64_decode($b64, true) : false;
        if ($binary === false) {
            return null;
        }
        $cleaned = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($rawName));
        $safeBaseName = (is_string($cleaned) && $cleaned !== '') ? $cleaned : 'resource.bin';
        $safeLeaseDirName = strtolower($leaseUuid);
        $relPath = $safeLeaseDirName . '/' . $safeBaseName;
        $root = rtrim($this->storageRoot ?? InstanceConfigPaths::rootDir(), '/\\');
        $vaultBase = $root . '/storage/' . $tier->folderName() . '/ephemeral_vault';
        $leaseDir = $vaultBase . '/' . $safeLeaseDirName;
        if (!is_dir($leaseDir)) {
            @mkdir($leaseDir, 0750, true);
        }
        $targetPath = SafeStoragePathResolver::resolveWritable($vaultBase, $relPath);
        if ($targetPath === null) {
            return null;
        }
        file_put_contents($targetPath, $binary);
        return $relPath;
    }

    private static function encodeJsonPayload(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value) !== '' ? trim($value) : '{}';
        }
        $encoded = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : false;
        return is_string($encoded) ? $encoded : '{}';
    }

    private function normalizeExpiresMicro(?string $raw): string
    {
        $ts = ($raw !== null && trim($raw) !== '') ? strtotime(trim($raw) . ' UTC') : false;
        return gmdate(self::TS_MICRO, $ts !== false ? $ts : (time() + 1800));
    }
}
