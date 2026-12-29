<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Control-Plane (`panel`) Hub-and-Spoke Orchestrator for On-Demand Tier Hydration & Write-Backs.
 *
 * Strictly enforces `Always Control Plane -> Tier`:
 * 1. Pulls `ephemeral_hydration_request` from `On-Demand` outbox -> checks `HydrationCircuitBreakerService`
 *    -> queries `Persistent` tier (`/system/vault/query` or `/system/vault/verify-grant`) -> projects
 *    scoped ephemeral records + `ephemeral_lease_status` to `On-Demand` tier (`/system/sync/inbox`).
 * 2. Forwards write-backs (`ephemeral_form_submissions`, `quote_sign_submission`,
 *    `newsletter_unsubscribe_request`, `logs_ksef`) and blocks unsolicited `Persistent -> On-Demand` pushes.
 *
 * @package App\Core\Sync\Vault\Application\Service
 */
final readonly class PanelOnDemandHydrationOrchestrator
{
    private const string ENDPOINT_INBOX = '/sync/inbox';
    private const string ENDPOINT_VAULT_QUERY = '/vault/query';
    private const string ENDPOINT_VAULT_VERIFY = '/vault/verify-grant';
    private const string ENDPOINT_VAULT_FAQ = '/vault/public-faq';
    private const string SYNC_PREFIX = 'sync-';
    private const string HTTP_ERR_PREFIX = 'HTTP ';
    private const string TS_MICRO = 'Y-m-d H:i:s.u';

    private const array WRITE_BACK_MODULES = [
        'ephemeral_form_submissions',
        'quote_sign_submission',
        'newsletter_subscribe_request',
        'newsletter_confirm_submission',
        'newsletter_unsubscribe_request',
        'newsletter_manage_submission',
        'inquiry_reply_submission',
    ];

    private HydrationCircuitBreakerService $circuitBreaker;
    private TierResidencyPolicy $residencyPolicy;

    public function __construct(
        private TierApiClientInterface $apiClient,
        private SyncIdentityMapRepositoryInterface $identityMap,
        ?PDO $panelPdo = null,
        ?SyncAuditRepositoryInterface $auditRepo = null,
        ?HydrationCircuitBreakerService $circuitBreaker = null,
        ?TierResidencyPolicy $residencyPolicy = null,
    ) {
        $this->circuitBreaker = $circuitBreaker ?? new HydrationCircuitBreakerService($panelPdo, $auditRepo);
        $this->residencyPolicy = $residencyPolicy ?? new TierResidencyPolicy($panelPdo);
    }

    /**
     * @param array<string, mixed> $item
     * @return array{handled: bool, error: ?string}
     */
    public function tryHandleOutboxEvent(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $item,
        string $uuid,
    ): array {
        $sourceModule = strtolower(trim((string) ($item['module_name'] ?? '')));
        $rawPayload = is_array($item['payload'] ?? null) ? $item['payload'] : [];
        $recordId = (int) ($item['record_id'] ?? 0);
        $op = (string) ($item['operation'] ?? 'upsert');

        $handled = false;
        $err = null;
        if ($sourceModule === 'logs_ksef') {
            $handled = true;
            $err = $this->pushInboxEvent(
                AppTier::panel(), $uuid, $sourceTier->tierId(), 'logs_ksef', $recordId, $rawPayload, $op
            );
        } elseif ($sourceModule === 'ephemeral_hydration_request') {
            $handled = true;
            $err = $this->orchestrateHydrationRequest($sourceTier, $targetTier, $profile, $rawPayload);
        } elseif (in_array($sourceModule, self::WRITE_BACK_MODULES, true)) {
            $handled = true;
            $err = $this->pushInboxEvent(
                $targetTier, $uuid, $sourceTier->tierId(), $sourceModule, $recordId, $rawPayload, $op
            );
        } elseif (
            $this->isTargetOnDemand($targetTier, $profile)
            && TierResidencyPolicy::isEphemeralBusinessModule($sourceModule)
            && empty($rawPayload['_hydration_lease_uuid'])
        ) {
            $handled = true;
        }

        return ['handled' => $handled, 'error' => $err];
    }

    public function syncPublicProductFaq(AppTier $persistentTier, AppTier $onDemandTier, int $limit = 50): int
    {
        $faqRes = $this->apiClient->get(
            $persistentTier,
            self::ENDPOINT_VAULT_FAQ,
            ['limit' => max(1, min(100, $limit))],
            ApiPlane::System
        );
        $items = is_array($faqRes->data['items'] ?? null) ? $faqRes->data['items'] : [];
        if (!$faqRes->isSuccessful() || $items === []) {
            return 0;
        }

        $projected = 0;
        foreach ($items as $faqPayload) {
            if (!is_array($faqPayload)) {
                continue;
            }
            $inqId = (int) ($faqPayload['source_inquiry_id'] ?? ($faqPayload['inquiry_id'] ?? 0));
            $seed = 'public-faq:' . $persistentTier->value . ':' . $inqId . ':'
                . hash('sha256', (string) json_encode($faqPayload));
            $err = $this->pushInboxEvent(
                $onDemandTier,
                self::deterministicUuid($seed),
                $persistentTier->tierId(),
                'public_product_faq',
                $inqId,
                $faqPayload
            );
            if ($err === null) {
                $projected++;
            }
        }

        return $projected;
    }

    /** @param array<string, mixed> $reqPayload */
    private function orchestrateHydrationRequest(
        AppTier $onDemandTier,
        AppTier $persistentTier,
        SyncProfile $profile,
        array $reqPayload,
    ): ?string {
        $leaseUuid = trim((string) ($reqPayload['lease_uuid'] ?? ''));
        if ($leaseUuid === '') {
            return null;
        }
        $principalType = trim((string) ($reqPayload['principal_type'] ?? 'authenticated_session'));
        $expiresAt = trim((string) ($reqPayload['expires_at'] ?? '')) ?: gmdate(self::TS_MICRO, time() + 1800);
        $principalKey = $principalType === 'dedicated_link'
            ? 'grant:' . trim((string) ($reqPayload['grant_selector'] ?? ''))
            : 'actor:' . strtolower(trim((string) ($reqPayload['actor_email'] ?? '')));

        $cb = $this->circuitBreaker->evaluateAndRecord(
            $onDemandTier,
            $persistentTier,
            $principalKey,
            $profile->hydrationCircuitBreakerPerMin
        );
        if (!$cb['allowed']) {
            return $this->pushLeaseStatus($onDemandTier, $leaseUuid, 'denied', $cb['reason'], $expiresAt);
        }

        return $principalType === 'dedicated_link'
            ? $this->hydrateDedicatedLinkGrant($onDemandTier, $persistentTier, $leaseUuid, $expiresAt, $reqPayload)
            : $this->hydrateCustomerSessionScope(
                $onDemandTier,
                $persistentTier,
                $profile,
                $leaseUuid,
                $expiresAt,
                $reqPayload
            );
    }

    /** @param array<string, mixed> $reqPayload */
    private function hydrateCustomerSessionScope(
        AppTier $onDemandTier,
        AppTier $persistentTier,
        SyncProfile $profile,
        string $leaseUuid,
        string $expiresAt,
        array $reqPayload,
    ): ?string {
        $vaultRes = $this->apiClient->post($persistentTier, self::ENDPOINT_VAULT_QUERY, [
            'lease_uuid'      => $leaseUuid,
            'actor_email'     => (string) ($reqPayload['actor_email'] ?? ''),
            'source_actor_id' => max(1, (int) ($reqPayload['source_actor_id'] ?? 1)),
            'modules'         => is_array($reqPayload['modules'] ?? null) ? $reqPayload['modules'] : [],
        ], ApiPlane::System);
        if (!$vaultRes->isSuccessful()) {
            return $vaultRes->error ?? (self::HTTP_ERR_PREFIX . $vaultRes->statusCode);
        }

        $items = is_array($vaultRes->data['items'] ?? null) ? $vaultRes->data['items'] : [];
        foreach ($items as $idx => $proj) {
            if (!is_array($proj)) {
                continue;
            }
            $srcId = max(0, (int) ($proj['source_record_id'] ?? 0));
            $targetMod = (string) ($proj['target_module'] ?? '');
            $projUuid = self::deterministicUuid($leaseUuid . ':proj:' . $targetMod . ':' . $srcId . ':' . $idx);
            $err = $this->pushHydratedBusinessItem(
                $onDemandTier, $persistentTier, $profile, $projUuid, $leaseUuid, $expiresAt, $proj
            );
            if ($err !== null) {
                return $err;
            }
        }

        return $this->pushLeaseStatus($onDemandTier, $leaseUuid, 'ready', null, $expiresAt);
    }

    /** @param array<string, mixed> $proj */
    private function pushHydratedBusinessItem(
        AppTier $onDemandTier,
        AppTier $persistentTier,
        SyncProfile $profile,
        string $projUuid,
        string $leaseUuid,
        string $expiresAt,
        array $proj,
    ): ?string {
        $srcMod = (string) ($proj['source_module'] ?? '');
        $targetMod = (string) ($proj['target_module'] ?? '');
        $srcId = max(0, (int) ($proj['source_record_id'] ?? 0));
        $inboxRes = $this->apiClient->post($onDemandTier, self::ENDPOINT_INBOX, [
            'event_uuid'       => $projUuid,
            'source_tier_id'   => $persistentTier->tierId(),
            'module_name'      => 'ephemeral_hydration_projection',
            'source_record_id' => $srcId,
            'operation'        => 'upsert',
            'payload'          => [
                'target_module'         => $targetMod,
                'record'                => is_array($proj['record'] ?? null) ? $proj['record'] : [],
                '_hydration_lease_uuid' => $leaseUuid,
                '_ephemeral_expires_at' => $expiresAt,
            ],
        ], ApiPlane::System, self::SYNC_PREFIX . $projUuid);
        if (!$inboxRes->isSuccessful()) {
            return $inboxRes->error ?? (self::HTTP_ERR_PREFIX . $inboxRes->statusCode);
        }
        $localId = (int) ($inboxRes->data['local_record_id'] ?? 0);
        if ($srcId > 0 && $localId > 0 && $srcMod !== '' && $targetMod !== '') {
            $hash = hash('sha256', (string) json_encode($proj['record'] ?? []));
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                $profile->id, $persistentTier->value, $srcMod, $srcId,
                $onDemandTier->value, $targetMod, $localId, $hash, $hash
            ));
        }

        return null;
    }

    /** @param array<string, mixed> $reqPayload */
    private function hydrateDedicatedLinkGrant(
        AppTier $onDemandTier,
        AppTier $persistentTier,
        string $leaseUuid,
        string $expiresAt,
        array $reqPayload,
    ): ?string {
        $verifyRes = $this->apiClient->post($persistentTier, self::ENDPOINT_VAULT_VERIFY, [
            'lease_uuid'        => $leaseUuid,
            'grant_selector'    => (string) ($reqPayload['grant_selector'] ?? ''),
            'token_verifier'    => (string) ($reqPayload['token_verifier'] ?? ''),
            'password_envelope' => $reqPayload['password_envelope'] ?? null,
        ], ApiPlane::System);
        if (!$verifyRes->isSuccessful()) {
            return $verifyRes->error ?? (self::HTTP_ERR_PREFIX . $verifyRes->statusCode);
        }
        if (($verifyRes->data['verified'] ?? false) !== true || !is_array($verifyRes->data['resource'] ?? null)) {
            $reason = (string) ($verifyRes->data['denial_reason'] ?? 'grant_denied');

            return $this->pushLeaseStatus($onDemandTier, $leaseUuid, 'denied', $reason, $expiresAt);
        }

        $ttl = max(60, (int) ($verifyRes->data['lease_ttl_seconds'] ?? 900));
        $effectiveExp = min($expiresAt, gmdate(self::TS_MICRO, time() + $ttl));
        $resPayload = $verifyRes->data['resource'] + [
            '_hydration_lease_uuid' => $leaseUuid,
            '_ephemeral_expires_at' => $effectiveExp,
        ];
        $pushErr = $this->pushInboxEvent(
            $onDemandTier,
            self::deterministicUuid($leaseUuid . ':shared-resource'),
            $persistentTier->tierId(),
            'ephemeral_shared_resources',
            (int) ($resPayload['source_record_id'] ?? 0),
            $resPayload
        );

        return $pushErr ?? $this->pushLeaseStatus($onDemandTier, $leaseUuid, 'ready', null, $effectiveExp);
    }

    private function pushLeaseStatus(
        AppTier $onDemandTier,
        string $leaseUuid,
        string $status,
        ?string $denialReason,
        string $expiresAt,
    ): ?string {
        $statusUuid = self::deterministicUuid($leaseUuid . ':status:' . $status . ':' . ($denialReason ?? 'ok'));

        return $this->pushInboxEvent(
            $onDemandTier,
            $statusUuid,
            AppTier::controlPlane()->tierId(),
            'ephemeral_lease_status',
            0,
            [
                'lease_uuid'    => $leaseUuid,
                'status'        => $status,
                'denial_reason' => $denialReason,
                'expires_at'    => $expiresAt,
            ]
        );
    }

    /** @param array<string, mixed> $payload */
    private function pushInboxEvent(
        AppTier $targetTier,
        string $eventUuid,
        int $sourceTierId,
        string $moduleName,
        int $sourceRecordId,
        array $payload,
        string $operation = 'upsert',
    ): ?string {
        $res = $this->apiClient->post($targetTier, self::ENDPOINT_INBOX, [
            'event_uuid'       => $eventUuid,
            'source_tier_id'   => $sourceTierId,
            'module_name'      => $moduleName,
            'source_record_id' => $sourceRecordId,
            'operation'        => $operation,
            'payload'          => $payload,
        ], ApiPlane::System, self::SYNC_PREFIX . $eventUuid);

        return $res->isSuccessful() ? null : ($res->error ?? (self::HTTP_ERR_PREFIX . $res->statusCode));
    }

    private function isTargetOnDemand(AppTier $targetTier, SyncProfile $profile): bool
    {
        return ($profile->targetTier === $targetTier->value && $profile->residencyMode->isOnDemand())
            || $this->residencyPolicy->isOnDemandTier($targetTier);
    }

    private static function deterministicUuid(string $seed): string
    {
        $hex = substr(hash('sha256', $seed), 0, 32);
        $hex[12] = '4';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12)
        );
    }
}
