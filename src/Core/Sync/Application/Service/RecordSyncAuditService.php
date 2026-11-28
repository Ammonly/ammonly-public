<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Sync\Domain\Repository\RecordSyncAuditRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlRecordSyncAuditRepository;
use PDO;

/**
 * Live Synchronization Audit & Sub-Entity Gate Control Service.
 *
 * Builds the Synchronization tab view model for CRM and Helpdesk records (especially tickets),
 * displaying full per-module/per-record ID mappings, granular `is_sync_enabled` toggles for
 * comments, documents, and emails, and the chronological cross-tier audit log.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class RecordSyncAuditService
{
    private const array TIER_PREFIX = [
        'panel'    => 'p_',
        'helpdesk' => 'h_',
        'crm'      => 'c_',
        'shop'     => 's_',
    ];

    private RecordSyncAuditRepositoryInterface $auditRepo;
    private DirectTierRecordReplicator $directReplicator;
    private ?PDO $rawPdo;

    public function __construct(
        RecordSyncAuditRepositoryInterface|PDO $pdo,
        private SyncRecordIdMapperService $idMapper,
        private ?SyncOrchestratorServiceInterface $orchestrator = null,
        private ?TicketEmailSyncBridgeService $emailBridge = null
    ) {
        $this->rawPdo = $pdo instanceof PDO ? $pdo : null;
        $this->auditRepo = $pdo instanceof RecordSyncAuditRepositoryInterface
            ? $pdo
            : new SqlRecordSyncAuditRepository($pdo);
        $this->directReplicator = new DirectTierRecordReplicator($this->auditRepo, $this->idMapper);
    }

    /**
     * Builds the complete view model for the Synchronization tab on a record detail view.
     *
     * @return array<string, mixed>
     */
    public function buildSyncAuditViewModel(string $tier, string $moduleName, int $recordId): array
    {
        $oppositeTier = $tier === 'crm' ? 'helpdesk' : 'crm';
        $srcMeta = $this->idMapper->resolveModuleMetadata($tier, $moduleName);
        $dstMeta = $this->idMapper->resolveModuleMetadata($oppositeTier, $moduleName);
        $topology = $this->idMapper->getRecordSyncTopology($tier, $moduleName, $recordId);

        $isSyncEnabled = $this->auditRepo->fetchRecordSyncEnabledFlag(
            $srcMeta['table_name'],
            $recordId,
            $tier === 'helpdesk'
        );
        $supportsSubEntitySync = ModuleMetadata::matchesBootstrapCapability($moduleName, 'cross_tier_email_sync');
        $subEntities = $supportsSubEntitySync
            ? $this->fetchTicketSubEntitiesWithMappings($tier, $recordId, $topology['children'])
            : [];

        $targetId = 0;
        if (is_array($topology['master'])) {
            $m = $topology['master'];
            $targetId = ((string) ($m['source_tier'] ?? '') === $tier)
                ? (int) ($m['target_record_id'] ?? 0)
                : (int) ($m['source_record_id'] ?? 0);
        }
        $auditLogs = $this->auditRepo->fetchChronologicalAuditTrail($moduleName, $recordId, $targetId);

        return [
            'tier'                     => $tier,
            'opposite_tier'            => $oppositeTier,
            'module_name'              => $moduleName,
            'record_id'                => $recordId,
            'is_sync_enabled'          => $isSyncEnabled,
            'supports_sub_entity_sync' => $supportsSubEntitySync,
            'source_meta'              => $srcMeta,
            'target_meta'              => $dstMeta,
            'master_mapping'           => $topology['master'],
            'sub_entities'             => $subEntities,
            'audit_logs'               => $auditLogs,
        ];
    }

    /**
     * Toggles `is_sync_enabled` on a master record or sub-entity (comment, document, email)
     * and triggers immediate synchronization when enabled.
     *
     * @return array{is_sync_enabled: bool, sync_result: array<string, mixed>|null}
     */
    public function toggleSyncFlag(string $tier, string $moduleName, int $recordId, ?bool $enable = null): array
    {
        $meta = $this->idMapper->resolveModuleMetadata($tier, $moduleName);
        $table = $meta['table_name'];
        $current = $this->auditRepo->fetchRecordSyncEnabledFlag($table, $recordId, $tier === 'helpdesk');
        $newState = $enable ?? !$current;

        $this->auditRepo->updateRecordSyncEnabledFlag($table, $recordId, $newState);
        if ($tier === 'crm' && $this->rawPdo instanceof PDO && in_array($moduleName, ['tickets', 'comments'], true)) {
            ShopCustomerTicketCrmSyncService::createFromPdo($this->rawPdo)
                ->projectCrmTicketsAndCommentsToShop(25, $moduleName === 'tickets' ? $recordId : null);
        }

        $syncResult = null;
        if ($newState) {
            if ($moduleName === 'emails' && $tier === 'crm' && $this->emailBridge !== null) {
                $targetEmailId = $this->emailBridge->syncCrmEmailToHelpdesk($recordId);
                $syncResult = [
                    'status'    => $targetEmailId !== null ? 'success' : 'skipped',
                    'target_id' => $targetEmailId,
                ];
            } elseif ($this->orchestrator !== null) {
                $syncResult = $this->orchestrator->syncRecord($tier, $moduleName, $recordId, null, 'update');
            } else {
                $syncResult = $this->replicateDirectlyBetweenTiers($tier, $moduleName, $recordId);
            }
        }

        return [
            'is_sync_enabled' => $newState,
            'sync_result'     => $syncResult,
        ];
    }

    /**
     * Performs safe direct replication with strict FK identity-map translation and privacy blocking.
     *
     * @return array<string, mixed>
     */
    private function replicateDirectlyBetweenTiers(string $srcTier, string $moduleName, int $srcId): array
    {
        return $this->directReplicator->replicate($srcTier, $moduleName, $srcId);
    }

    /**
     * @param list<array<string,mixed>> $childMappings
     * @return array<string, list<array<string, mixed>>>
     */
    private function fetchTicketSubEntitiesWithMappings(string $tier, int $ticketId, array $childMappings): array
    {
        $prefix = self::TIER_PREFIX[$tier] ?? 'c_';
        $mapLookup = [];
        foreach ($childMappings as $cm) {
            $mod = (string) ($cm['source_module'] ?? '');
            $id = ((string) ($cm['source_tier'] ?? '') === $tier)
                ? (int) ($cm['source_record_id'] ?? 0)
                : (int) ($cm['target_record_id'] ?? 0);
            $mapLookup["{$mod}:{$id}"] = $cm;
        }
        $def = $tier === 'helpdesk';

        return [
            'comments'  => $this->auditRepo->fetchSubModuleRows(
                "{$prefix}mod_comments_records",
                'comments',
                $ticketId,
                'content',
                $mapLookup,
                $def
            ),
            'documents' => $this->auditRepo->fetchSubModuleRows(
                "{$prefix}mod_documents_records",
                'documents',
                $ticketId,
                'document_name',
                $mapLookup,
                $def
            ),
            'emails'    => $this->auditRepo->fetchSubModuleRows(
                "{$prefix}mod_emails_records",
                'emails',
                $ticketId,
                'subject',
                $mapLookup,
                $def
            ),
        ];
    }
}
