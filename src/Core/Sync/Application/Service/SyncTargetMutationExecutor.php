<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncInvocationContext;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Infrastructure\Client\Dto\TierApiResponse;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;

/**
 * Cohesive executor handling target delete/unshare dispatch and structured sync audit logging.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncTargetMutationExecutor
{
    public function __construct(
        private SyncIdentityMapRepositoryInterface $identityMap,
        private SyncAuditRepositoryInterface $auditRepo,
    ) {
    }

    /**
     * Executes a delete or unshare mutation against the target tier and records audit state.
     *
     * @return array<string, mixed>
     */
    public function executeDeleteOrUnshare(
        string $operation,
        ?int $existingTargetId,
        TierRestApiClientInterface $targetClient,
        SyncInvocationContext $ctx,
    ): array {
        if ($existingTargetId === null || $existingTargetId <= 0) {
            return ['status' => 'skipped', 'reason' => 'Target record does not exist'];
        }

        $url = "/api/v1/engine/{$ctx->targetModule}/{$existingTargetId}";
        $apiRes = $operation === 'unshare'
            ? $targetClient->put($url, ['special_access' => 0, 'is_shared' => 0], $ctx->traceId)
            : $targetClient->delete($url, $ctx->traceId);
        $status = $apiRes->isSuccess() ? 'success' : 'failed';
        if ($apiRes->isSuccess() && $operation === 'delete') {
            $this->identityMap->removeMapping($ctx->sourceTier, $ctx->sourceModule, $ctx->recordId);
        }

        $this->logAudit($ctx, $operation === 'unshare' ? 'UNSHARE' : 'DELETE', $url, $status, [
            'http_status'      => $apiRes->statusCode,
            'duration_ms'      => $apiRes->durationMs,
            'target_record_id' => $existingTargetId,
        ]);

        return ['status' => $status, 'target_record_id' => $existingTargetId];
    }

    /**
     * Records a failed source-tier read and builds the standardized failure payload.
     *
     * @return array<string, mixed>
     */
    public function recordSourceFetchFailure(
        SyncInvocationContext $ctx,
        string $method,
        TierApiResponse $response,
    ): array {
        $url = "/api/v1/engine/{$ctx->sourceModule}/{$ctx->recordId}";
        $auditId = $this->logAudit($ctx, $method, $url, 'failed', [
            'http_status'      => $response->statusCode,
            'duration_ms'      => $response->durationMs,
            'response_payload' => $response->data,
        ]);

        return [
            'status'      => 'failed',
            'audit_id'    => $auditId,
            'http_status' => $response->statusCode,
            'error'       => $response->errorMessage ?? 'Failed to fetch source record via REST API',
        ];
    }

    /**
     * Persists a structured audit row in `p_mod_sync_monitor_records`.
     *
     * @param array<string, mixed> $overrides
     */
    public function logAudit(
        SyncInvocationContext $ctx,
        string $method,
        string $url,
        string $status,
        array $overrides = [],
    ): int {
        $targetId = isset($overrides['target_record_id']) && (int) $overrides['target_record_id'] > 0
            ? (int) $overrides['target_record_id']
            : null;
        $overrides['target_record_id'] = $targetId;

        return $this->auditRepo->log(array_merge([
            'trace_id'         => $ctx->traceId,
            'profile_id'       => $ctx->profile->id,
            'direction'        => "{$ctx->sourceTier}_to_{$ctx->targetTier}",
            'source_tier'      => $ctx->sourceTier,
            'target_tier'      => $ctx->targetTier,
            'module_name'      => $ctx->sourceModule,
            'source_record_id' => $ctx->recordId,
            'http_method'      => $method,
            'endpoint_url'     => $url,
            'http_status'      => 200,
            'duration_ms'      => 0,
            'status'           => $status,
        ], $overrides));
    }
}
