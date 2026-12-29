<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Sync\Domain\Repository\RecordSyncAuditRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlRecordSyncAuditRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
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
    private RecordSyncAuditRepositoryInterface $auditRepo;
    private ?PDO $rawPdo;

    public function __construct(
        RecordSyncAuditRepositoryInterface|PDO $pdo,
        private SyncRecordIdMapperService $idMapper,
        private ?SyncOrchestratorServiceInterface $orchestrator = null,
    ) {
        $this->rawPdo = $pdo instanceof PDO ? $pdo : null;
        $this->auditRepo = $pdo instanceof RecordSyncAuditRepositoryInterface
            ? $pdo
            : new SqlRecordSyncAuditRepository($pdo);
    }

    /**
     * Builds the complete view model for the Synchronization tab on a record detail view.
     *
     * @return array<string, mixed>
     */
    public function buildSyncAuditViewModel(string $tier, string $moduleName, int $recordId): array
    {
        $resolvedTier = AppTier::tryFromProfile($tier);
        $workloads = TierRegistry::workloadNames();
        $defaultWorkload = $workloads[0] ?? 'workspace';
        $normalizedTier = $resolvedTier !== null ? $resolvedTier->value : $defaultWorkload;
        $oppositeTier = array_find($workloads, static fn(string $w): bool => $w !== $normalizedTier)
            ?? $defaultWorkload;
        $srcMeta = $this->idMapper->resolveModuleMetadata($normalizedTier, $moduleName);
        $dstMeta = $this->idMapper->resolveModuleMetadata($oppositeTier, $moduleName);
        $topology = $this->idMapper->getRecordSyncTopology($normalizedTier, $moduleName, $recordId, $oppositeTier);
        $isExternalDefault = $resolvedTier !== null && (
            $resolvedTier->hasCapability('cms')
            || $resolvedTier->descriptor()->exposesGuestPlane()
            || $resolvedTier->hasCapability('company_isolation')
        );

        $isSyncEnabled = $this->auditRepo->fetchRecordSyncEnabledFlag(
            $srcMeta['table_name'],
            $recordId,
            $isExternalDefault
        );
        $supportsSubEntitySync = ModuleMetadata::matchesBootstrapCapability($moduleName, 'cross_tier_email_sync');
        $subEntities = $supportsSubEntitySync
            ? $this->fetchTicketSubEntitiesWithMappings($normalizedTier, $recordId, $topology['children'])
            : [];

        $targetId = 0;
        if (is_array($topology['master'])) {
            $m = $topology['master'];
            $targetId = ((string) ($m['source_tier'] ?? '') === $normalizedTier)
                ? (int) ($m['target_record_id'] ?? 0)
                : (int) ($m['source_record_id'] ?? 0);
        }
        $auditLogs = $this->auditRepo->fetchChronologicalAuditTrail($moduleName, $recordId, $targetId);

        return [
            'tier'                     => $normalizedTier,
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
        $resolvedTier = AppTier::tryFromProfile($tier);
        $defaultWorkload = TierRegistry::workloadNames()[0] ?? 'workspace';
        $normalizedTier = $resolvedTier !== null ? $resolvedTier->value : $defaultWorkload;
        $meta = $this->idMapper->resolveModuleMetadata($normalizedTier, $moduleName);
        $table = $meta['table_name'];
        $isExternalDefault = $resolvedTier !== null && (
            $resolvedTier->hasCapability('cms')
            || $resolvedTier->descriptor()->exposesGuestPlane()
            || $resolvedTier->hasCapability('company_isolation')
        );
        $current = $this->auditRepo->fetchRecordSyncEnabledFlag($table, $recordId, $isExternalDefault);
        $newState = $enable ?? !$current;

        $this->auditRepo->updateRecordSyncEnabledFlag($table, $recordId, $newState);
        if (
            ($resolvedTier === null || $resolvedTier->hasCapability('workspace'))
            && $this->rawPdo instanceof PDO
            && in_array($moduleName, ['tickets', 'comments'], true)
        ) {
            CmsCustomerTicketWorkspaceSyncService::createFromPdo($this->rawPdo)
                ->projectWorkspaceTicketsAndCommentsToCms(25, $moduleName === 'tickets' ? $recordId : null);
        }

        $syncResult = null;
        if ($newState) {
            $syncResult = $this->orchestrator !== null
                ? $this->orchestrator->syncRecord($normalizedTier, $moduleName, $recordId, null, 'update')
                : ['status' => 'queued', 'target_id' => null];
        }

        return [
            'is_sync_enabled' => $newState,
            'sync_result'     => $syncResult,
        ];
    }

    /**
     * @param list<array<string,mixed>> $childMappings
     * @return array<string, list<array<string, mixed>>>
     */
    private function fetchTicketSubEntitiesWithMappings(string $tier, int $ticketId, array $childMappings): array
    {
        $prefix = AppTier::tryFromProfile($tier)?->prefix() ?? AppTier::workspace()->prefix();
        $mapLookup = [];
        foreach ($childMappings as $cm) {
            $mod = (string) ($cm['source_module'] ?? '');
            $id = ((string) ($cm['source_tier'] ?? '') === $tier)
                ? (int) ($cm['source_record_id'] ?? 0)
                : (int) ($cm['target_record_id'] ?? 0);
            $mapLookup["{$mod}:{$id}"] = $cm;
        }
        $tierObj = AppTier::tryFromProfile($tier);
        $def = $tierObj !== null && (
            $tierObj->hasCapability('cms')
            || $tierObj->descriptor()->exposesGuestPlane()
            || $tierObj->hasCapability('company_isolation')
        );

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
