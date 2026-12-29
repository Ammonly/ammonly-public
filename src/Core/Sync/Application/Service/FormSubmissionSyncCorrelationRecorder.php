<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Coordinates Panel-driven `cms_forms` (`Shop -> CRM`) System-API inbox delivery,
 * identity-map correlation (`p_core_sync_identity_map`), and Sync Monitor audit logging
 * (`p_mod_sync_monitor_records`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class FormSubmissionSyncCorrelationRecorder
{
    public const string SOURCE_MODULE = 'cms_forms';
    public const string TARGET_MODULE = 'forms';
    private const string DIRECTION = 'shop_to_crm';
    private const string ENDPOINT_SYNC_INBOX = '/sync/inbox';

    public function __construct(
        private SyncIdentityMapRepositoryInterface $identityMap,
        private ?SyncAuditRepositoryInterface $auditRepo = null,
    ) {
    }

    /**
     * @param array{record_id: int, operation: string, payload: array<string, mixed>, uuid: string} $formItem
     */
    public function replicateViaSystemApi(
        TierApiClientInterface $apiClient,
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $formItem,
    ): ?string {
        $startedMs = (int) round(microtime(true) * 1000);
        $sourceRecordId = $formItem['record_id'];
        $payload = $formItem['payload'];
        $uuid = $formItem['uuid'];
        $existingFormId = $this->resolveExistingFormSubmissionId(
            $sourceTier->value,
            $sourceRecordId,
            $targetTier->value
        );

        $inboxRes = $apiClient->post(
            $targetTier,
            self::ENDPOINT_SYNC_INBOX,
            [
                'event_uuid'       => $uuid,
                'source_tier_id'   => $sourceTier->tierId(),
                'module_name'      => self::SOURCE_MODULE,
                'source_record_id' => $sourceRecordId,
                'target_record_id' => $existingFormId,
                'operation'        => $formItem['operation'],
                'payload'          => $payload,
            ],
            ApiPlane::System,
            'sync-' . $uuid
        );

        $auditMeta = [
            'source_tier'  => $sourceTier->value,
            'target_tier'  => $targetTier->value,
            'endpoint_url' => '/api/v1/' . $targetTier->value . '/system/sync/inbox',
            'http_status'  => $inboxRes->statusCode,
            'duration_ms'  => max(0, (int) round(microtime(true) * 1000) - $startedMs),
            'event_uuid'   => $uuid,
        ];

        if (!$inboxRes->isSuccessful()) {
            $errMsg = $inboxRes->error ?? ('HTTP ' . $inboxRes->statusCode);
            $this->recordFailure($profile->id, $sourceRecordId, $existingFormId, $payload, $errMsg, $auditMeta);

            return $errMsg;
        }

        $formSubId = (int) ($inboxRes->data['local_record_id'] ?? $existingFormId ?? 0);
        $correlated = is_array($inboxRes->data['correlated_ids'] ?? null) ? $inboxRes->data['correlated_ids'] : [];
        $this->recordSuccess($profile->id, $sourceRecordId, $formSubId, $payload, $correlated, $auditMeta);

        return null;
    }

    public function resolveExistingFormSubmissionId(
        string $sourceTier,
        int $sourceRecordId,
        string $targetTier = 'workspace',
    ): ?int {
        return $this->identityMap->resolveTargetId(
            $sourceTier,
            self::SOURCE_MODULE,
            $sourceRecordId,
            $targetTier,
            self::TARGET_MODULE
        );
    }

    /**
     * @param array<string, mixed> $formPayload
     * @param array<string, mixed> $correlated
     * @param array<string, mixed> $auditMeta
     */
    public function recordSuccess(
        int $profileId,
        int $sourceRecordId,
        int $formSubmissionId,
        array $formPayload,
        array $correlated,
        array $auditMeta = [],
    ): void {
        $sourceTier = (string) ($auditMeta['source_tier'] ?? 'cms');
        $targetTier = (string) ($auditMeta['target_tier'] ?? 'workspace');
        $hash = hash('sha256', (string) json_encode($formPayload, JSON_UNESCAPED_SLASHES));

        $mappings = [
            self::TARGET_MODULE => $formSubmissionId,
            'contacts'          => (int) ($correlated['contact_id'] ?? 0),
            'companies'         => (int) ($correlated['company_id'] ?? 0),
            'partners'          => (int) ($correlated['partner_id'] ?? 0),
            'campaigns'         => (int) ($correlated['campaign_id'] ?? 0),
            'inquiries'         => (int) ($correlated['inquiry_id'] ?? 0),
            'tickets'           => (int) ($correlated['ticket_id'] ?? 0),
        ];
        foreach ($mappings as $crmModule => $crmId) {
            if ($crmId > 0 && $sourceRecordId > 0) {
                $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                    profileId: $profileId,
                    sourceTier: $sourceTier,
                    sourceModule: self::SOURCE_MODULE,
                    sourceRecordId: $sourceRecordId,
                    targetTier: $targetTier,
                    targetModule: $crmModule,
                    targetRecordId: $crmId,
                    sourceVersionHash: $hash,
                    targetVersionHash: $hash,
                    lastSyncDirection: self::DIRECTION,
                ));
            }
        }

        $this->auditRepo?->log([
            'profile_id'       => $profileId,
            'direction'        => self::DIRECTION,
            'source_tier'      => $sourceTier,
            'target_tier'      => $targetTier,
            'module_name'      => self::SOURCE_MODULE,
            'source_record_id' => $sourceRecordId,
            'target_record_id' => $formSubmissionId > 0 ? $formSubmissionId : null,
            'http_method'      => 'POST',
            'endpoint_url'     => (string) ($auditMeta['endpoint_url'] ?? '/api/v1/workspace/system/sync/inbox'),
            'http_status'      => (int) ($auditMeta['http_status'] ?? 200),
            'duration_ms'      => (int) ($auditMeta['duration_ms'] ?? 0),
            'request_payload'  => [
                'event_uuid' => (string) ($auditMeta['event_uuid'] ?? ($formPayload['event_uuid'] ?? '')),
                'form_key'   => (string) ($formPayload['form_key'] ?? 'cms_form'),
                'form_type'  => (string) ($formPayload['form_type'] ?? 'lead'),
            ],
            'response_payload' => ['correlated_ids' => $correlated],
            'status'           => 'success',
        ]);
    }

    /**
     * @param array<string, mixed> $formPayload
     * @param array<string, mixed> $auditMeta
     */
    public function recordFailure(
        int $profileId,
        int $sourceRecordId,
        ?int $existingFormId,
        array $formPayload,
        string $errorMessage,
        array $auditMeta = [],
    ): void {
        $this->auditRepo?->log([
            'profile_id'       => $profileId,
            'direction'        => self::DIRECTION,
            'source_tier'      => (string) ($auditMeta['source_tier'] ?? 'cms'),
            'target_tier'      => (string) ($auditMeta['target_tier'] ?? 'workspace'),
            'module_name'      => self::SOURCE_MODULE,
            'source_record_id' => $sourceRecordId,
            'target_record_id' => $existingFormId,
            'http_method'      => 'POST',
            'endpoint_url'     => (string) ($auditMeta['endpoint_url'] ?? '/api/v1/workspace/system/sync/inbox'),
            'http_status'      => (int) ($auditMeta['http_status'] ?? 500),
            'duration_ms'      => (int) ($auditMeta['duration_ms'] ?? 0),
            'request_payload'  => [
                'event_uuid' => (string) ($auditMeta['event_uuid'] ?? ($formPayload['event_uuid'] ?? '')),
                'form_key'   => (string) ($formPayload['form_key'] ?? 'cms_form'),
                'form_type'  => (string) ($formPayload['form_type'] ?? 'lead'),
            ],
            'response_payload' => ['error' => $errorMessage],
            'status'           => 'error',
        ]);
    }
}
