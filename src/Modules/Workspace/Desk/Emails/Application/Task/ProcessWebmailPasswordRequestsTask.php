<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Sync\Application\Service\OneWayPanelSyncHubService;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Repository\SecurityIntegrationConfigLoader;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordResultApplier;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailRemotePasswordApiService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailPasswordTransitCipher;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailException;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailPasswordQueueRepository;
use Exception;
use PDO;

/**
 * Panel Control-Plane Worker executing queued Webmail Password Change Requests (`webmail_password_change_request`).
 *
 * Drains queued outbox envelopes from `panel`, `crm`, and `helpdesk`, invokes the `#80 integrations`
 * remote mail server HTTP API via `WebmailRemotePasswordApiService`, scrubs outbox ciphertext to `NULL`,
 * and dispatches completion callbacks (`webmail_password_change_result`) back to the originating tier.
 */
final readonly class ProcessWebmailPasswordRequestsTask implements CronTaskInterface
{
    private ?PDO $panelPdo;
    private WebmailPasswordTransitCipher $transitCipher;
    private ?WebmailRemotePasswordApiService $remoteApi;
    private ?SqlWebmailPasswordQueueRepository $queueRepository;

    public function __construct(
        ?PDO $panelPdo = null,
        private ?OneWayPanelSyncHubService $hubService = null,
        ?WebmailRemotePasswordApiService $remoteApi = null,
        ?WebmailPasswordTransitCipher $transitCipher = null,
        private ?EncryptionServiceInterface $encryption = null,
        ?SqlWebmailPasswordQueueRepository $queueRepository = null,
        private ?string $tablePrefix = null,
    ) {
        $this->panelPdo = $panelPdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $this->transitCipher = $transitCipher ?? new WebmailPasswordTransitCipher();
        $this->remoteApi = $remoteApi ?? ($this->panelPdo !== null
            ? new WebmailRemotePasswordApiService(new SecurityIntegrationConfigLoader($this->panelPdo))
            : null);
        $this->queueRepository = $queueRepository ?? ($this->panelPdo !== null
            ? new SqlWebmailPasswordQueueRepository($this->panelPdo)
            : null);
    }

    /** {@inheritdoc} */
    public function run(): string
    {
        $activePrefix = $this->tablePrefix ?? (defined('AMMONLY_APP_PROFILE') && is_string(AMMONLY_APP_PROFILE)
            ? (AppTier::tryFromProfile(AMMONLY_APP_PROFILE)?->prefix() ?? AppTier::panel()->prefix())
            : AppTier::panel()->prefix());
        if ($activePrefix !== AppTier::panel()->prefix()) {
            return 'Skipped: control-plane worker runs exclusively on the panel tier.';
        }
        if ($this->panelPdo === null || $this->remoteApi === null) {
            return 'Skipped: Panel PDO connection is unavailable.';
        }

        $processed = $this->drainLocalTierInSingleDb(AppTier::from('panel'));
        $hub = $this->hubService ?? OneWayPanelSyncHubService::fromPanelPdo($this->panelPdo);

        foreach ([AppTier::from('workspace')] as $tier) {
            $processed += $this->drainSubordinateTier($hub, $tier);
        }

        return sprintf('Webmail password queue worker processed %d request(s).', $processed);
    }

    /**
     * Handles a single `webmail_password_change_request` outbox event claimed by `OneWayPanelSyncHubService`.
     *
     * @param array<string, mixed> $item
     */
    public function processClaimedHubEvent(
        OneWayPanelSyncHubService $hub,
        AppTier $sourceTier,
        array $item,
        string $uuid,
    ): ?string {
        $payload = is_array($item['payload'] ?? null) ? $item['payload'] : [];
        $resultPayload = $this->executeRemotePasswordRequest($sourceTier, $payload, $uuid);

        $idempotencyKey = 'wm-pwd-res-' . $uuid;
        $inboxRes = $hub->callSystemPlane(
            $sourceTier,
            'POST',
            '/sync/inbox',
            [
                'event_uuid'       => $idempotencyKey,
                'source_tier_id'   => AppTier::from('panel')->tierId(),
                'module_name'      => WebmailPasswordResultApplier::INBOX_MODULE_RESULT,
                'source_record_id' => (int) ($payload['mailbox_id'] ?? 0),
                'target_record_id' => (int) ($payload['mailbox_id'] ?? 0),
                'operation'        => 'upsert',
                'payload'          => $resultPayload,
            ],
            $idempotencyKey
        );

        if ($inboxRes->isSuccessful()) {
            return null;
        }
        if ($inboxRes->statusCode === 503 && $this->panelPdo !== null) {
            (new WebmailPasswordResultApplier($this->panelPdo, $this->encryption, null, $this->queueRepository))
                ->applyResult($sourceTier, $resultPayload);

            return null;
        }

        return sprintf('HTTP %d delivering password change result.', $inboxRes->statusCode);
    }

    private function drainSubordinateTier(OneWayPanelSyncHubService $hub, AppTier $tier): int
    {
        $res = $hub->callSystemPlane($tier, 'GET', '/sync/outbox', ['limit' => 25]);
        if ($res->statusCode === 503) {
            return $this->drainLocalTierInSingleDb($tier);
        }
        $items = is_array($res->data['items'] ?? null) ? $res->data['items'] : [];
        if (!$res->isSuccessful() || $items === []) {
            return 0;
        }

        return $this->acknowledgeClaimedBatch($hub, $tier, $items);
    }

    /** @param list<mixed> $items */
    private function acknowledgeClaimedBatch(OneWayPanelSyncHubService $hub, AppTier $tier, array $items): int
    {
        [$ackedUuids, $requeueUuids] = [[], []];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $uuid = trim((string) ($item['event_uuid'] ?? ''));
            if ($uuid === '') {
                continue;
            }
            $error = $this->classifyAndProcessBatchItem($hub, $tier, $item, $uuid);
            if ($error === null) {
                $ackedUuids[] = $uuid;
            } else {
                $requeueUuids[$uuid] = $error;
            }
        }

        if ($ackedUuids !== [] || $requeueUuids !== []) {
            $hub->callSystemPlane($tier, 'POST', '/sync/ack', [
                'acked_uuids' => $ackedUuids,
                'failed'      => $requeueUuids,
            ]);
        }

        return count($ackedUuids);
    }

    /** @param array<string, mixed> $item */
    private function classifyAndProcessBatchItem(
        OneWayPanelSyncHubService $hub,
        AppTier $tier,
        array $item,
        string $uuid,
    ): ?string {
        if ((string) ($item['module_name'] ?? '') !== WebmailPasswordChangeService::OUTBOX_MODULE_REQUEST) {
            return 'Deferred non-password outbox item to primary sync worker.';
        }

        return $this->processClaimedHubEvent($hub, $tier, $item, $uuid);
    }

    private function drainLocalTierInSingleDb(AppTier $tier): int
    {
        if ($this->panelPdo === null || $this->queueRepository === null) {
            return 0;
        }
        $rows = $this->queueRepository->fetchPendingLocalOutboxRequests(
            $tier,
            WebmailPasswordChangeService::OUTBOX_MODULE_REQUEST
        );

        $acked = [];
        if ($rows !== []) {
            $applier = new WebmailPasswordResultApplier(
                $this->panelPdo,
                $this->encryption,
                null,
                $this->queueRepository
            );
            foreach ($rows as $row) {
                $uuid = trim((string) ($row['event_uuid'] ?? ''));
                $decoded = json_decode((string) ($row['payload_json'] ?? '{}'), true);
                if ($uuid !== '') {
                    $resPayload = $this->executeRemotePasswordRequest($tier, is_array($decoded) ? $decoded : [], $uuid);
                    $applier->applyResult($tier, $resPayload);
                    $acked[] = $uuid;
                }
            }
            (new SqlCoreSyncOutboxRepository($this->panelPdo, $tier))->acknowledge($acked);
        }

        return count($acked);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function executeRemotePasswordRequest(AppTier $sourceTier, array $payload, string $uuid): array
    {
        $mailboxId = (int) ($payload['mailbox_id'] ?? 0);
        $queueJobId = (int) ($payload['queue_job_id'] ?? 0);
        $serverId = (int) ($payload['mail_server_id'] ?? 0);
        $email = trim((string) ($payload['email'] ?? ''));
        $username = trim((string) ($payload['username'] ?? $email));
        $expiresAt = (int) ($payload['expires_at_unix'] ?? 0);
        $envelope = (string) ($payload['secret_envelope'] ?? '');

        try {
            if ($this->remoteApi === null) {
                throw new WebmailException('Control-plane remote password service is unavailable.');
            }
            $secrets = $this->transitCipher->decryptOnControlPlane(
                $sourceTier,
                $mailboxId,
                $uuid,
                $expiresAt,
                $envelope
            );
            $integrationId = $this->queueRepository?->findPanelServerPasswordIntegrationId($serverId);
            $this->remoteApi->changePasswordOnRemoteServer(
                $integrationId,
                $email,
                $username,
                $secrets['current_password'],
                $secrets['new_password']
            );

            return [
                'request_uuid' => $uuid,
                'mailbox_id'   => $mailboxId,
                'queue_job_id' => $queueJobId,
                'status'       => 'completed',
            ];
        } catch (Exception $e) {
            error_log('[ProcessWebmailPasswordRequestsTask] Request ' . $uuid . ' failed: ' . $e->getMessage());

            return [
                'request_uuid'  => $uuid,
                'mailbox_id'    => $mailboxId,
                'queue_job_id'  => $queueJobId,
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ];
        }
    }
}
