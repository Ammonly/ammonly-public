<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Leads\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Leads\Domain\Repository\ShopLeadSubmissionRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL Repository for standalone Storefront B2B Lead Submissions (`s_mod_lead_submissions_records`)
 * and local Tier 4 Outbox emission (`s_core_sync_outbox`).
 *
 * @package App\Modules\Shop\Leads\Infrastructure\Repository
 */
final readonly class SqlShopLeadSubmissionRepository implements ShopLeadSubmissionRepositoryInterface
{
    private const string TS_FORMAT = 'Y-m-d H:i:s.u';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $leadsTable;
    private string $outboxTable;

    public function __construct(
        private PDO $pdo,
        ?AppTier $tier = null,
    ) {
        $resolvedTier = $tier ?? AppTier::shop();
        $this->leadsTable = $resolvedTier->moduleTable('lead_submissions');
        $this->outboxTable = $resolvedTier->coreTable('sync_outbox');
    }

    public function insertSubmissionWithOutbox(array $record): array
    {
        $uuid = trim((string) ($record['event_uuid'] ?? '')) ?: self::generateUuidV4();
        $now = gmdate(self::TS_FORMAT);
        $quotedLeads = SqlIdentifierValidator::quote($this->leadsTable);

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$quotedLeads} "
                . '(`event_uuid`, `form_key`, `lead_type`, `campaign_public_name`, `company_name`, `full_name`, '
                . '`email`, `phone`, `message`, `locale`, `source_url`, `newsletter_opt_in`, `privacy_accepted_at`, '
                . '`sync_status`, `special_access`, `created_at`, `updated_at`, `created_by`, `owner`) '
                . 'VALUES (:uuid, :form_key, :lead_type, :campaign, :company, :full_name, :email, :phone, :msg, '
                . ":locale, :src_url, :nwl, :priv_at, 'pending', 1, :created_at, :updated_at, :actor, :owner)"
            );
            $actorId = max(1, (int) ($record['owner'] ?? 1));
            $stmt->execute([
                ':uuid'       => $uuid,
                ':form_key'   => (string) ($record['form_key'] ?? 'partner_application'),
                ':lead_type'  => (string) ($record['lead_type'] ?? 'partner'),
                ':campaign'   => $record['campaign_public_name'] ?? null,
                ':company'    => (string) ($record['company_name'] ?? ''),
                ':full_name'  => (string) ($record['full_name'] ?? ''),
                ':email'      => (string) ($record['email'] ?? ''),
                ':phone'      => (string) ($record['phone'] ?? ''),
                ':msg'        => $record['message'] ?? null,
                ':locale'     => (string) ($record['locale'] ?? 'en'),
                ':src_url'    => $record['source_url'] ?? null,
                ':nwl'        => !empty($record['newsletter_opt_in']) ? 1 : 0,
                ':priv_at'    => (string) ($record['privacy_accepted_at'] ?? $now),
                ':created_at' => $now,
                ':updated_at' => $now,
                ':actor'      => $actorId,
                ':owner'      => $actorId,
            ]);
            $leadId = (int) $this->pdo->lastInsertId();

            $this->enqueueLocalOutbox($leadId, $uuid, $record + ['id' => $leadId, 'event_uuid' => $uuid], $now);

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return ['lead_id' => $leadId, 'event_uuid' => $uuid];
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    public function findById(int $leadId): ?array
    {
        if ($leadId <= 0) {
            return null;
        }
        $quotedLeads = SqlIdentifierValidator::quote($this->leadsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `event_uuid`, `form_key`, `lead_type`, `campaign_public_name`, `company_name`, "
            . '`full_name`, `email`, `phone`, `message`, `locale`, `source_url`, `newsletter_opt_in`, '
            . '`privacy_accepted_at`, `sync_status`, `crm_synced_at`, `special_access`, `created_at` '
            . "FROM {$quotedLeads} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $leadId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markSyncOutcomeByEventUuid(string $eventUuid, string $syncStatus): int
    {
        $cleanUuid = trim($eventUuid);
        if ($cleanUuid === '' || !in_array($syncStatus, ['pending', 'synced', 'failed'], true)) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->leadsTable);
        if (!isset($cols['event_uuid'], $cols['sync_status'])) {
            return 0;
        }

        $quotedLeads = SqlIdentifierValidator::quote($this->leadsTable);
        $now = gmdate(self::TS_FORMAT);
        $syncedAt = $syncStatus === 'synced' ? $now : null;
        $stmt = $this->pdo->prepare(
            "UPDATE {$quotedLeads} "
            . 'SET `sync_status` = :st, `crm_synced_at` = COALESCE(:synced_at, `crm_synced_at`), `updated_at` = :upd '
            . 'WHERE `event_uuid` = :uuid'
        );
        $stmt->execute([
            ':st'        => $syncStatus,
            ':synced_at' => $syncedAt,
            ':upd'       => $now,
            ':uuid'      => $cleanUuid,
        ]);

        return $stmt->rowCount();
    }

    /** @param array<string, mixed> $payload */
    private function enqueueLocalOutbox(int $leadId, string $uuid, array $payload, string $nowMicro): void
    {
        if (
            SyncExecutionContext::isOriginatingFromSync()
            || SyncExecutionContext::isSuppressed('shop_leads', 0)
            || SyncExecutionContext::isSuppressed('shop_leads', $leadId)
        ) {
            return;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->outboxTable);
        if ($cols === []) {
            return;
        }

        $quotedOutbox = SqlIdentifierValidator::quote($this->outboxTable);
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash = hash('sha256', $json);
        $dueAt = gmdate(self::DATETIME_FORMAT);

        if (isset($cols['event_uuid'], $cols['module_name'], $cols['payload_json'], $cols['entity_type'])) {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$quotedOutbox} "
                . '(`event_uuid`, `module_name`, `record_id`, `entity_type`, `entity_id`, `operation`, '
                . '`payload_json`, `payload_hash`, `debounce_until`, `available_at`, `status`, `attempts`, '
                . '`special_access`, `created_at`) '
                . "VALUES (:uuid, 'shop_leads', :rid, 'shop_leads', :eid, 'create', :payload, :hash, :due, :avail, "
                . "'pending', 0, 1, :created)"
            );
            $stmt->execute([
                ':uuid'    => $uuid,
                ':rid'     => $leadId,
                ':eid'     => $leadId,
                ':payload' => $json,
                ':hash'    => $hash,
                ':due'     => $dueAt,
                ':avail'   => $nowMicro,
                ':created' => $nowMicro,
            ]);

            return;
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quotedOutbox} "
            . '(`event_uuid`, `module_name`, `record_id`, `operation`, `payload_json`, `payload_hash`, '
            . '`status`, `attempts`, `available_at`, `special_access`, `created_at`) '
            . "VALUES (:uuid, 'shop_leads', :rid, 'create', :payload, :hash, 'pending', 0, :avail, 1, :created)"
        );
        $stmt->execute([
            ':uuid'    => $uuid,
            ':rid'     => $leadId,
            ':payload' => $json,
            ':hash'    => $hash,
            ':avail'   => $nowMicro,
            ':created' => $nowMicro,
        ]);
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }
}
