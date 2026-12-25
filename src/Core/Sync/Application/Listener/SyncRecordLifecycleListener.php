<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Event\RecordDeletedEvent;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Core\Sync\Application\Service\HelpdeskUserProvisioningService;
use App\Core\Sync\Application\Service\PanelMailServerSyncService;
use App\Core\Sync\Application\Service\ShopCustomerTicketCrmSyncService;
use App\Core\Sync\Application\Service\ShopOrderCrmSyncService;
use App\Core\Sync\Application\Service\SyncActorRegistryService;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Application\Service\SyncHandlerRegistry;
use App\Core\Sync\Application\Service\SyncOrchestratorServiceInterface;
use App\Core\Sync\Application\Service\WorkflowNewsletterSyncService;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\LocalHostingTierResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Synchronization Record Lifecycle Listener.
 *
 * Intercepts engine mutations on modules configured in sync profiles across isolated tiers,
 * triggering automated REST API synchronization while strictly preventing sync echo loops.
 */
final readonly class SyncRecordLifecycleListener
{
    public function __construct(
        private ?SyncOrchestratorServiceInterface $orchestrator = null,
        private ?HelpdeskUserProvisioningService $provisioningService = null,
        private ?SyncActorRegistryService $actorRegistry = null,
        private ?ShopOrderCrmSyncService $shopOrderSync = null,
        private ?WorkflowNewsletterSyncService $newsletterSync = null,
        private ?SyncHandlerRegistry $handlerRegistry = null,
        private ?PDO $pdo = null,
        private ?AppTier $activeTier = null,
        private ?PanelMailServerSyncService $mailServerSync = null,
    ) {
    }

    public function onRecordCreated(RecordCreatedEvent $event): void
    {
        SqlTransactionManager::scheduleAfterCommit(
            $this->pdo,
            function () use ($event): void {
                $this->processEvent($event->moduleName, $event->recordId, $event->payload, 'create');
            }
        );
    }

    public function onRecordUpdated(RecordUpdatedEvent $event): void
    {
        SqlTransactionManager::scheduleAfterCommit($this->pdo, function () use ($event): void {
            if (SharedRecordPolicy::isUnshareTransition($event->diff)) {
                $this->dispatchUnshareSync($event->moduleName, $event->recordId);

                return;
            }

            $newData = [];
            foreach ($event->diff as $fieldKey => $change) {
                $newData[$fieldKey] = $change['new'] ?? null;
            }
            $this->processEvent($event->moduleName, $event->recordId, $newData, 'update');
        });
    }

    public function onRecordDeleted(RecordDeletedEvent $event): void
    {
        SqlTransactionManager::scheduleAfterCommit(
            $this->pdo,
            fn() => $this->processDeleteAfterCommit($event)
        );
    }

    private function processDeleteAfterCommit(RecordDeletedEvent $event): void
    {
        if (
            SyncExecutionContext::isOriginatingFromSync()
            || SyncExecutionContext::isSuppressed($event->moduleName, $event->recordId)
        ) {
            return;
        }

        if ($this->dispatchPanelMailServerSync($event->moduleName, $event->recordId, 'delete')) {
            return;
        }

        if ($this->handleSpecializedDeleteSync($event->moduleName, $event->recordId)) {
            return;
        }

        $activeTier = $this->resolveSourceTier();
        if (
            $this->orchestrator !== null
            && SqlDeclarativeSyncProfileReader::isModuleSynchronized($event->moduleName, $this->pdo, $activeTier)
        ) {
            $this->orchestrator->syncRecord($activeTier, $event->moduleName, $event->recordId, null, 'delete');
        }
    }

    private function dispatchUnshareSync(string $module, int $recordId): void
    {
        if (SyncExecutionContext::isOriginatingFromSync() || SyncExecutionContext::isSuppressed($module, $recordId)) {
            return;
        }
        $activeTier = $this->resolveSourceTier();
        if ($activeTier === 'crm' && $this->pdo instanceof PDO && in_array($module, ['tickets', 'comments'], true)) {
            ShopCustomerTicketCrmSyncService::createFromPdo($this->pdo)
                ->projectCrmTicketsAndCommentsToShop(25, $module === 'tickets' ? $recordId : null);
        }
        if (
            $this->orchestrator !== null
            && SqlDeclarativeSyncProfileReader::isModuleSynchronized($module, $this->pdo, $activeTier)
        ) {
            $this->orchestrator->syncRecord($activeTier, $module, $recordId, null, 'unshare');
        }
    }

    private function handleSpecializedDeleteSync(string $module, int $recordId): bool
    {
        $sourceTier = $this->resolveSourceTier();
        $this->enqueueCrmNewsletterOutboxIfRemote($sourceTier, $module, $recordId, 'delete', []);
        if (
            $this->handlerRegistry !== null
            && $this->handlerRegistry->hasSpecializedHandler($sourceTier, $module, 'delete')
        ) {
            $this->handlerRegistry->syncRecord($sourceTier, $module, $recordId, null, 'delete');

            return true;
        }

        if ($sourceTier !== 'crm') {
            return false;
        }

        return $this->handleCrmStorefrontSync($module, $recordId, ['order_status' => 'cancelled'], 'delete');
    }

    /** @param array<string, mixed> $data */
    private function processEvent(string $module, int $recordId, array $data, string $operation): void
    {
        if (!$this->shouldDispatchEngineSync($module, $recordId, $data, $operation)) {
            return;
        }

        $activeTier = $this->resolveSourceTier();
        $this->registerUserActorIfApplicable($activeTier, $module, $recordId, $data);
        if ($this->handleSpecializedModuleSync($activeTier, $module, $recordId, $data, $operation)) {
            return;
        }

        if (
            $this->orchestrator !== null
            && SqlDeclarativeSyncProfileReader::isModuleSynchronized($module, $this->pdo, $activeTier)
        ) {
            $this->orchestrator->syncRecord($activeTier, $module, $recordId, null, $operation);
        }
    }

    /** @param array<string, mixed> $data */
    private function shouldDispatchEngineSync(string $module, int $recordId, array $data, string $operation): bool
    {
        if (SyncExecutionContext::isOriginatingFromSync() || SyncExecutionContext::isSuppressed($module, $recordId)) {
            return false;
        }
        if ($this->dispatchPanelMailServerSync($module, $recordId, $operation)) {
            return false;
        }

        return SharedRecordPolicy::isRecordShared($data);
    }

    private function dispatchPanelMailServerSync(string $module, int $recordId, string $operation): bool
    {
        if ($module !== 'mail_servers' || $this->resolveSourceTier() !== 'panel') {
            return false;
        }
        $sync = $this->mailServerSync
            ?? ($this->pdo instanceof PDO ? new PanelMailServerSyncService($this->pdo) : null);
        $sync?->replicateFromPanel($recordId, $operation);

        return true;
    }

    /** @param array<string, mixed> $data */
    private function registerUserActorIfApplicable(
        string $sourceTier,
        string $module,
        int $recordId,
        array $data
    ): void {
        if ($this->actorRegistry === null || $module !== 'users') {
            return;
        }

        $dataWithId = array_merge(['id' => $recordId], $data);
        if ($sourceTier === 'helpdesk') {
            $this->actorRegistry->registerHelpdeskUser($dataWithId);

            return;
        }

        if ($sourceTier === 'crm') {
            $this->actorRegistry->registerCrmUser($dataWithId);
        }
    }

    /** @param array<string, mixed> $data */
    private function handleSpecializedModuleSync(
        string $sourceTier,
        string $module,
        int $recordId,
        array $data,
        string $operation
    ): bool {
        $this->enqueueCrmNewsletterOutboxIfRemote($sourceTier, $module, $recordId, $operation, $data);
        if ($sourceTier === 'crm' && $module === 'contacts' && $this->provisioningService !== null) {
            $contactPayload = array_merge(['id' => $recordId], $data);
            $this->provisioningService->syncContactAccount($contactPayload, $this->resolveContactCompanyId($data));
        }

        if (
            $this->handlerRegistry !== null
            && $this->handlerRegistry->hasSpecializedHandler($sourceTier, $module, $operation)
        ) {
            $this->handlerRegistry->syncRecord($sourceTier, $module, $recordId, null, $operation);

            return true;
        }

        return $sourceTier === 'crm'
            && $this->handleCrmStorefrontSync($module, $recordId, $data, $operation);
    }

    /** @param array<string, mixed> $data */
    private function handleCrmStorefrontSync(
        string $module,
        int $recordId,
        array $data,
        string $operation
    ): bool {
        if ($module === 'orders' && $this->shopOrderSync !== null) {
            $overrideStatus = isset($data['order_status']) && is_string($data['order_status'])
                ? $data['order_status']
                : null;
            $this->shopOrderSync->syncCrmOrderStatusToShop($recordId, $overrideStatus);

            return true;
        }

        if ($this->newsletterSync !== null && $this->isCrmNewsletterSyncEvent($module, $operation, $data)) {
            $this->newsletterSync->syncCrmRecordToShop($recordId, $operation);

            return true;
        }

        if ($this->pdo instanceof PDO && in_array($module, ['tickets', 'comments'], true)) {
            $commentTicketId = !empty($data['ticket_id']) ? (int) $data['ticket_id'] : null;
            $ticketId = $module === 'tickets' ? $recordId : $commentTicketId;
            ShopCustomerTicketCrmSyncService::createFromPdo($this->pdo)
                ->projectCrmTicketsAndCommentsToShop(25, $ticketId);
        }

        return false;
    }

    /** @param array<string, mixed> $data */
    private function isCrmNewsletterSyncEvent(string $module, string $operation, array $data): bool
    {
        return $module === 'newsletter'
            || ($module === 'forms' && ($operation === 'delete' || ($data['form_type'] ?? '') === 'newsletter'));
    }

    /** @param array<string, mixed> $data */
    private function resolveContactCompanyId(array $data): ?int
    {
        if (isset($data['company_id']) && is_numeric($data['company_id'])) {
            return (int) $data['company_id'];
        }

        return isset($data['parent_id']) && is_numeric($data['parent_id'])
            ? (int) $data['parent_id']
            : null;
    }

    private function resolveSourceTier(): string
    {
        $tier = $this->activeTier ?? (new TierPrefixResolver())->resolveTier();

        return $tier->profileName();
    }

    /** @param array<string, mixed> $data */
    private function enqueueCrmNewsletterOutboxIfRemote(
        string $sourceTier,
        string $module,
        int $recordId,
        string $operation,
        array $data,
    ): void {
        if (
            $sourceTier !== 'crm'
            || !in_array($module, ['newsletter', 'forms', 'reviews'], true)
            || !$this->pdo instanceof PDO
            || $recordId <= 0
            || ($module === 'forms' && $operation !== 'delete' && ($data['form_type'] ?? '') !== 'newsletter')
        ) {
            return;
        }
        $probeSuffix = $module === 'reviews' ? 'mod_reviews_records' : 'mod_form_submissions_records';
        if (LocalHostingTierResolver::isLocallyHosted(AppTier::shop(), $this->pdo, $probeSuffix)) {
            return;
        }
        $outboxTable = AppTier::crm()->coreTable('sync_outbox');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $outboxTable)) {
            return;
        }
        try {
            $op = $operation === 'delete' ? 'delete' : 'upsert';
            $outboxMod = $module === 'forms' ? 'newsletter' : $module;
            (new SqlCoreSyncOutboxRepository($this->pdo, AppTier::crm()))
                ->enqueue($outboxMod, $recordId, $op, $data);
        } catch (Exception $e) {
            error_log('[SyncRecordLifecycleListener] CRM outbox enqueue skipped: ' . $e->getMessage());
        }
    }
}
