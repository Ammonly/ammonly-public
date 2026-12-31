<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Database\MultiDbRouter;
use App\Core\Sync\Application\DTO\CommerceSystemSyncDto;
use App\Core\Sync\Application\DTO\MailServerSystemSyncDto;
use App\Core\Sync\Application\DTO\NewsletterSystemSyncDto;
use App\Core\Sync\Application\DTO\SyncHubBatchPayloadDto;
use App\Core\Sync\Application\DTO\SyncHubPayloadDto;
use App\Core\Sync\Application\DTO\SyncOutboxAckDto;
use App\Core\Sync\Application\DTO\ViewDefaultsSystemSyncDto;
use App\Core\RecordView\Application\Service\ModuleViewDefaultsManagementService;
use App\Core\Sync\Application\Service\CommerceSystemSyncEndpointService;
use App\Core\Sync\Application\Service\LocalTierSyncOutboxInboxService;
use App\Core\Sync\Application\Service\NewsletterSystemSyncEndpointService;
use App\Core\Sync\Application\Service\PanelMailServerSyncService;
use App\Core\Sync\Vault\Application\DTO\SystemVaultQueryDto;
use App\Core\Sync\Vault\Application\DTO\SystemVaultVerifyGrantDto;
use App\Core\Sync\Vault\Application\Service\PersistentTierVaultQueryService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use DomainException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Lightweight DDD-pure in-process System-Plane `TierApiClientInterface` adapter for CLI/CRON Panel Hub runs.
 */
final class LocalSystemPlaneSubRequestApiClient implements TierApiClientInterface
{
    private const string API_SYSTEM_PREFIX = '/api/v1/system';

    private readonly AppTier $issuingTier;
    private readonly Psr17Factory $psr17Factory;
    private readonly RequestValidationService $validator;
    /** @var array<string, PDO> */
    private array $tierPdoCache = [];

    public function __construct(
        private readonly PDO $panelPdo,
        ?AppTier $issuingTier = null,
    ) {
        $this->issuingTier = $issuingTier ?? AppTier::panel();
        $this->psr17Factory = new Psr17Factory();
        $this->validator = new RequestValidationService();
        $this->tierPdoCache[AppTier::panel()->value] = $this->panelPdo;
    }

    public function get(
        AppTier $targetTier, string $endpoint, array $queryParams = [], ?ApiPlane $plane = null,
    ): TierApiResponse {
        return $this->dispatch('GET', $targetTier, $endpoint, [], $queryParams, $plane);
    }

    public function post(
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        return $this->dispatch('POST', $targetTier, $endpoint, $payload, [], $plane, $idempotencyKey);
    }

    public function put(
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        return $this->dispatch('PUT', $targetTier, $endpoint, $payload, [], $plane, $idempotencyKey);
    }

    public function delete(
        AppTier $targetTier, string $endpoint, ?ApiPlane $plane = null, ?string $idempotencyKey = null,
    ): TierApiResponse {
        return $this->dispatch('DELETE', $targetTier, $endpoint, [], [], $plane, $idempotencyKey);
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $queryParams */
    private function dispatch(
        string $method, AppTier $targetTier, string $endpoint,
        array $payload = [], array $queryParams = [], ?ApiPlane $plane = null, ?string $idempotencyKey = null,
    ): TierApiResponse {
        if (!$this->issuingTier->isControlPlane()) {
            throw new DomainException('Only Panel Control Plane may dispatch System-Plane sub-requests.');
        }
        if ($plane !== null && $plane !== ApiPlane::System) {
            return TierApiResponse::failure('Unsupported plane on System sub-request client.', 403);
        }
        $subPath = $this->normalizeSystemSubPath($endpoint);
        $pdo = $this->resolveTargetTierPdo($targetTier);

        return str_starts_with($subPath, '/vault/')
            ? $this->dispatchVaultEndpoint($method, $subPath, $targetTier, $pdo, $payload, $queryParams)
            : $this->dispatchSyncEndpoint(
                $method, $subPath, $targetTier, $pdo, $payload, $queryParams, $idempotencyKey
            );
    }

    private function normalizeSystemSubPath(string $endpoint): string
    {
        $clean = '/' . ltrim(trim($endpoint), '/');
        if (str_starts_with($clean, self::API_SYSTEM_PREFIX . '/')) {
            return substr($clean, strlen(self::API_SYSTEM_PREFIX));
        }
        return preg_match('#^/api/v1/[a-z0-9_-]+/system(/.*)$#i', $clean, $m) === 1 ? $m[1] : $clean;
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $queryParams */
    private function dispatchVaultEndpoint(
        string $method, string $subPath, AppTier $targetTier, PDO $pdo, array $payload, array $queryParams,
    ): TierApiResponse {
        if ($targetTier->isControlPlane()) {
            return TierApiResponse::failure('Forbidden: System vault queries target non-Control-Plane tiers.', 403);
        }
        $vault = new PersistentTierVaultQueryService($pdo);

        return match (true) {
            $subPath === '/vault/public-faq' && $method === 'GET' => TierApiResponse::success(
                $vault->extractPublicProductFaq($targetTier, max(1, min(100, (int) ($queryParams['limit'] ?? 50))))
            ),
            $subPath === '/vault/query' && $method === 'POST' => $this->handleVaultQuery($vault, $targetTier, $payload),
            $subPath === '/vault/verify-grant' && $method === 'POST' =>
                $this->handleVaultVerify($vault, $targetTier, $payload),
            default => TierApiResponse::failure('Vault endpoint not found.', 404),
        };
    }

    /** @param array<string, mixed> $payload */
    private function handleVaultQuery(
        PersistentTierVaultQueryService $vault, AppTier $targetTier, array $payload,
    ): TierApiResponse {
        $dto = $this->hydrateDto($payload, SystemVaultQueryDto::class);
        return $dto instanceof SystemVaultQueryDto
            ? TierApiResponse::success($vault->queryCustomerScope($targetTier, $dto))
            : TierApiResponse::failure('Invalid system vault query payload.', 422);
    }

    /** @param array<string, mixed> $payload */
    private function handleVaultVerify(
        PersistentTierVaultQueryService $vault, AppTier $targetTier, array $payload,
    ): TierApiResponse {
        $dto = $this->hydrateDto($payload, SystemVaultVerifyGrantDto::class);
        return $dto instanceof SystemVaultVerifyGrantDto
            ? TierApiResponse::success($vault->verifyAndExtractGrant($targetTier, $dto))
            : TierApiResponse::failure('Invalid share grant verification payload.', 422);
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $queryParams */
    private function dispatchSyncEndpoint(
        string $method, string $subPath, AppTier $targetTier, PDO $pdo,
        array $payload, array $queryParams, ?string $idempotencyKey,
    ): TierApiResponse {
        $sync = new LocalTierSyncOutboxInboxService($pdo);

        return match (true) {
            $subPath === '/sync/outbox' && $method === 'GET' => TierApiResponse::success([
                'tier'  => $targetTier->value,
                'items' => $sync->claimOutboxBatch($targetTier, max(1, min(100, (int) ($queryParams['limit'] ?? 50)))),
            ]),
            $subPath === '/sync/inbox' && $method === 'POST' =>
                $this->handleInboxSubRequest($sync, $targetTier, $payload, $idempotencyKey),
            $subPath === '/sync/ack' && $method === 'POST' => $this->handleAckSubRequest($sync, $targetTier, $payload),
            default => $this->dispatchAuxiliarySyncEndpoint(
                $method,
                $subPath,
                $targetTier,
                $pdo,
                $payload,
                $queryParams
            ),
        };
    }

    /** @param array<string, mixed> $payload */
    private function handleInboxSubRequest(
        LocalTierSyncOutboxInboxService $sync, AppTier $targetTier, array $payload, ?string $idempotencyKey,
    ): TierApiResponse {
        $cleanKey = trim((string) $idempotencyKey);
        if ($cleanKey === '') {
            return TierApiResponse::failure('Idempotency-Key header is required.', 428);
        }
        return str_starts_with($cleanKey, SyncHubBatchPayloadDto::BATCH_KEY_PREFIX)
            ? $this->applyBatchedInbox($sync, $targetTier, $payload, $cleanKey)
            : $this->applySingleInbox($sync, $targetTier, $payload, $cleanKey);
    }

    /** @param array<string, mixed> $payload */
    private function applyBatchedInbox(
        LocalTierSyncOutboxInboxService $sync, AppTier $targetTier, array $payload, string $cleanKey,
    ): TierApiResponse {
        $batchDto = $this->hydrateDto($payload, SyncHubBatchPayloadDto::class);
        $events = $batchDto instanceof SyncHubBatchPayloadDto ? $batchDto->validatedEventDtos() : null;
        $uuids = $events !== null
            ? array_map(static fn(SyncHubPayloadDto $d): string => $d->eventUuid, $events) : [];
        $valid = $events !== null && hash_equals(SyncHubBatchPayloadDto::computeBatchIdempotencyKey($uuids), $cleanKey);
        return $valid
            ? TierApiResponse::success(['results' => $sync->applyInboxBatch($targetTier, $events)])
            : TierApiResponse::failure('Invalid batched sync events or Idempotency-Key mismatch.', 422);
    }

    /** @param array<string, mixed> $payload */
    private function applySingleInbox(
        LocalTierSyncOutboxInboxService $sync, AppTier $targetTier, array $payload, string $cleanKey,
    ): TierApiResponse {
        $dto = $this->hydrateDto($payload, SyncHubPayloadDto::class);
        $uuid = $dto instanceof SyncHubPayloadDto ? trim($dto->eventUuid) : '';
        if (!$dto instanceof SyncHubPayloadDto || ($cleanKey !== $uuid && $cleanKey !== 'sync-' . $uuid)) {
            return TierApiResponse::failure('Invalid sync payload or Idempotency-Key mismatch.', 422);
        }
        try {
            return TierApiResponse::success(
                $sync->applyInboxEvent($targetTier, $uuid, trim($dto->moduleName), $dto->toInboxArray())
            );
        } catch (DomainException $e) {
            $status = in_array($e->getCode(), [409, 503], true) ? $e->getCode() : 422;

            return TierApiResponse::failure($e->getMessage(), $status);
        }
    }

    /** @param array<string, mixed> $payload */
    private function handleAckSubRequest(
        LocalTierSyncOutboxInboxService $sync, AppTier $targetTier, array $payload,
    ): TierApiResponse {
        $dto = $this->hydrateDto($payload, SyncOutboxAckDto::class);
        $acked = $dto instanceof SyncOutboxAckDto ? $dto->validatedAckedUuids() : null;
        $failed = $dto instanceof SyncOutboxAckDto ? $dto->validatedFailedMap() : null;
        return ($acked === null || $failed === null)
            ? TierApiResponse::failure('Invalid sync outbox acknowledgement payload.', 422)
            : TierApiResponse::success(['updated' => $sync->acknowledgeOutbox($targetTier, $acked, $failed)]);
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $queryParams */
    private function dispatchAuxiliarySyncEndpoint(
        string $method, string $subPath, AppTier $targetTier, PDO $pdo, array $payload, array $queryParams,
    ): TierApiResponse {
        return match ($subPath) {
            '/sync/mail-servers', '/mail-servers/sync' => $this->handleMailServerSync(
                $method,
                $targetTier,
                $pdo,
                $payload
            ),
            '/sync/newsletter' => $this->handleNewsletterSync($method, $targetTier, $pdo, $payload, $queryParams),
            '/sync/commerce'   => $this->handleCommerceSync($method, $targetTier, $pdo, $payload, $queryParams),
            '/sync/view-defaults' => $this->handleViewDefaultsSync($method, $targetTier, $pdo, $payload),
            default            => TierApiResponse::failure('System sync endpoint not found.', 404),
        };
    }

    /** @param array<string, mixed> $payload */
    private function handleViewDefaultsSync(string $method, AppTier $tier, PDO $pdo, array $payload): TierApiResponse
    {
        $dto = $method === 'PUT' ? $this->hydrateDto($payload, ViewDefaultsSystemSyncDto::class) : null;
        $svc = new ModuleViewDefaultsManagementService($pdo);

        return $dto instanceof ViewDefaultsSystemSyncDto
            ? TierApiResponse::success($svc->applyInboundTierSync($tier, $dto))
            : TierApiResponse::failure('Invalid view defaults sync payload.', 422);
    }

    /** @param array<string, mixed> $payload */
    private function handleMailServerSync(string $method, AppTier $tier, PDO $pdo, array $payload): TierApiResponse
    {
        $isMutate = in_array($method, ['POST', 'PUT'], true);
        $dto = $isMutate ? $this->hydrateDto($payload, MailServerSystemSyncDto::class) : null;
        return ($dto instanceof MailServerSystemSyncDto && $dto->hasValidUpsertFields())
            ? TierApiResponse::success(
                (new PanelMailServerSyncService($pdo))
                    ->applyInboundSync($tier, $dto->operation, $dto->recordId, $dto->record)
            )
            : TierApiResponse::failure('Invalid mail server sync payload.', 422);
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $queryParams */
    private function handleNewsletterSync(
        string $method, AppTier $tier, PDO $pdo, array $payload, array $queryParams,
    ): TierApiResponse {
        $svc = new NewsletterSystemSyncEndpointService($pdo);
        if ($method === 'GET') {
            return TierApiResponse::success($svc->handlePullQuery($tier, $queryParams));
        }
        $dto = $method === 'POST' ? $this->hydrateDto($payload, NewsletterSystemSyncDto::class) : null;
        return ($dto instanceof NewsletterSystemSyncDto && $dto->hasValidPayload())
            ? TierApiResponse::success($svc->handleInboundMutation($tier, $dto))
            : TierApiResponse::failure('Invalid newsletter sync payload.', 422);
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $queryParams */
    private function handleCommerceSync(
        string $method, AppTier $tier, PDO $pdo, array $payload, array $queryParams,
    ): TierApiResponse {
        $svc = new CommerceSystemSyncEndpointService($pdo);
        if ($method === 'GET') {
            return TierApiResponse::success($svc->handlePullQuery($tier, $queryParams));
        }
        $dto = $method === 'POST' ? $this->hydrateDto($payload, CommerceSystemSyncDto::class) : null;
        return ($dto instanceof CommerceSystemSyncDto && $dto->hasValidPayload())
            ? TierApiResponse::success($svc->handleInboundMutation($tier, $dto))
            : TierApiResponse::failure('Invalid commerce sync payload.', 422);
    }

    /**
     * @template T of object
     * @param array<string, mixed> $payload
     * @param class-string<T>      $dtoClass
     * @return T|null
     */
    private function hydrateDto(array $payload, string $dtoClass): ?object
    {
        $req = $this->psr17Factory->createServerRequest('POST', self::API_SYSTEM_PREFIX)->withParsedBody($payload);
        $res = $this->validator->validateRequest($req, $dtoClass);
        return ($res->isValid && $res->dto instanceof $dtoClass) ? $res->dto : null;
    }

    private function resolveTargetTierPdo(AppTier $targetTier): PDO
    {
        if (isset($this->tierPdoCache[$targetTier->value])) {
            return $this->tierPdoCache[$targetTier->value];
        }
        $panelCfg = InstallerConfigLoader::resolveTierDbConfig(AppTier::panel());
        $targetCfg = InstallerConfigLoader::resolveTierDbConfig($targetTier);
        $sameDsn = ($targetCfg['host'] ?? '') === ($panelCfg['host'] ?? '')
            && ($targetCfg['database'] ?? $targetCfg['dbname'] ?? '')
                === ($panelCfg['database'] ?? $panelCfg['dbname'] ?? '');
        $hasCreds = trim((string) ($targetCfg['username'] ?? $targetCfg['user'] ?? '')) !== '';
        if ($sameDsn || !$hasCreds) {
            return $this->tierPdoCache[$targetTier->value] = $this->panelPdo;
        }
        return $this->tierPdoCache[$targetTier->value] = (new MultiDbRouter(['default' => $targetCfg]))
            ->getConnection('default');
    }
}
