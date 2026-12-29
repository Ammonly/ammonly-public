<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\MailServerSyncRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlMailServerSyncRepository;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;
use Exception;
use PDO;

/**
 * Replicates Panel-managed `mail_servers` definitions one-way (`Panel -> CRM / Helpdesk`)
 * across both Multi-Server signed System API clusters and Single-DB topologies.
 */
final readonly class PanelMailServerSyncService
{
    private MailServerSyncRepositoryInterface $repository;

    public function __construct(
        private PDO $pdo,
        private ?OneWayPanelSyncHubService $oneWayHub = null,
        ?MailServerSyncRepositoryInterface $repository = null,
    ) {
        $this->repository = $repository ?? new SqlMailServerSyncRepository($this->pdo);
    }

    /**
     * Replicates a `p_mod_mail_servers_records` mutation downwards from Panel to `crm` and `helpdesk`.
     */
    public function replicateFromPanel(int $recordId, string $operation): void
    {
        if ($recordId <= 0) {
            return;
        }

        $isDelete = strtolower(trim($operation)) === 'delete';
        $record = $isDelete ? [] : $this->repository->findPanelMailServerById($recordId);
        if (!$isDelete && $record === null) {
            return;
        }

        $syncOp = $isDelete ? 'delete' : 'upsert';
        $payload = [
            'operation' => $syncOp,
            'record_id' => $recordId,
            'record'    => $record,
        ];
        $hub = $this->oneWayHub ?? OneWayPanelSyncHubService::fromPanelPdo($this->pdo);

        foreach ([AppTier::from('workspace')] as $targetTier) {
            $this->dispatchToWorkloadTier($hub, $targetTier, $syncOp, $recordId, $payload);
        }
    }

    /**
     * Applies an inbound `mail_servers` synchronization command on `crm` or `helpdesk` with 1:1 ID parity.
     *
     * @param array<string, mixed> $record
     * @return array<string, int|string>
     */
    public function applyInboundSync(
        AppTier $targetTier,
        string $operation,
        int $recordId,
        array $record = [],
    ): array {
        if (!$targetTier->isWorkloadTier()
            || $targetTier->hasCapability('cms')
            || $targetTier->descriptor()->exposesGuestPlane()
        ) {
            throw new DomainException(sprintf(
                'Target tier [%s] does not accept mail_servers synchronization.',
                $targetTier->value
            ));
        }

        return SyncExecutionContext::run(function () use ($targetTier, $operation, $recordId, $record): array {
            return $operation === 'delete'
                ? $this->repository->applyDeleteOnTier($targetTier, $recordId)
                : $this->repository->applyUpsertOnTier($targetTier, $recordId, $record);
        });
    }

    /** @param array<string, mixed> $payload */
    private function dispatchToWorkloadTier(
        OneWayPanelSyncHubService $hub,
        AppTier $targetTier,
        string $syncOp,
        int $recordId,
        array $payload,
    ): void {
        try {
            $res = $hub->callSystemPlane($targetTier, 'PUT', '/mail-servers/sync', $payload);
            if ($res->isSuccessful()) {
                return;
            }
            if ($res->statusCode === 503 && $this->repository->hasTierMailServersTable($targetTier)) {
                /** @var array<string, mixed> $row */
                $row = is_array($payload['record'] ?? null) ? $payload['record'] : [];
                $this->applyInboundSync($targetTier, $syncOp, $recordId, $row);
            }
        } catch (Exception $e) {
            error_log(sprintf(
                '[PanelMailServerSyncService] Sync to %s failed: %s',
                $targetTier->value,
                $e->getMessage()
            ));
        }
    }
}
