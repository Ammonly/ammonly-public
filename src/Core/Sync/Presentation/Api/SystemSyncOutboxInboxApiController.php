<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;
use App\Core\Api\Domain\Model\{ApiKey, ApiPlane};
use App\Core\Sync\Application\DTO\{
    CommerceSystemSyncDto, MailServerSystemSyncDto, NewsletterSystemSyncDto, SyncHubBatchPayloadDto,
    SyncHubPayloadDto, SyncOutboxAckDto, ViewDefaultsSystemSyncDto
};
use App\Core\RecordView\Application\Service\ModuleViewDefaultsManagementService;
use App\Core\Sync\Application\Service\{
    CommerceSystemSyncEndpointService, LocalTierSyncOutboxInboxService, NewsletterSystemSyncEndpointService,
    PanelMailServerSyncService
};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use App\Core\Api\Presentation\Controller\AbstractTierApiController;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * System-Plane REST API Controller for One-Way Panel Hub Synchronization:
 * - `GET /api/v1/system/sync/outbox`
 * - `POST /api/v1/system/sync/inbox`
 * - `POST /api/v1/system/sync/ack`
 *
 * Enforces explicit Panel system-plane authentication, verified `app_tier` attribute binding,
 * strict DTO validation, and `Idempotency-Key` alignment with `event_uuid`.
 *
 * @package App\Core\Sync\Presentation\Api
 */
final readonly class SystemSyncOutboxInboxApiController extends AbstractTierApiController
{
    private const string ERR_UNAUTHENTICATED = 'Authentication required for system synchronization API.';
    private const string ERR_FORBIDDEN = 'Forbidden: Panel system-plane authorization required.';
    private const string ERR_MISSING_TIER = 'Forbidden: Verified target app_tier request attribute is required.';

    public function __construct(
        ResponseFactoryInterface $responseFactory,
        private LocalTierSyncOutboxInboxService $syncService,
        ?PermissionGuard $permissionGuard = null,
        private ?PanelMailServerSyncService $mailServerSyncService = null,
        private ?NewsletterSystemSyncEndpointService $newsletterSyncApiService = null,
        private ?CommerceSystemSyncEndpointService $commerceSyncApiService = null,
        private ?ModuleViewDefaultsManagementService $viewDefaultsSyncService = null,
    ) {
        parent::__construct($responseFactory, $permissionGuard);
    }

    public function pullOutbox(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeAndResolveTier($request, $tier);
        if ($denied !== null || $tier === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_MISSING_TIER, 403);
        }

        $limit = max(1, min(100, (int) ($request->getQueryParams()['limit'] ?? 50)));

        return $this->jsonSuccess($this->responseFactory, [
            'tier'  => $tier->value,
            'items' => $this->syncService->claimOutboxBatch($tier, $limit),
        ]);
    }

    public function pushInbox(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeAndResolveTier($request, $tier);
        $idempotencyKey = trim($request->getHeaderLine('Idempotency-Key'));
        if ($denied !== null || $tier === null || $idempotencyKey === '') {
            return $denied
                ?? ($tier === null
                    ? $this->jsonError($this->responseFactory, self::ERR_MISSING_TIER, 403)
                    : $this->jsonError($this->responseFactory, 'Idempotency-Key header is required.', 428));
        }
        if (str_starts_with($idempotencyKey, SyncHubBatchPayloadDto::BATCH_KEY_PREFIX)) {
            return $this->handleBatchedPushInbox($request, $tier, $idempotencyKey);
        }

        return $this->handleSinglePushInbox($request, $tier, $idempotencyKey);
    }

    private function handleSinglePushInbox(
        ServerRequestInterface $request,
        AppTier $tier,
        string $idempotencyKey,
    ): ResponseInterface {
        [$dto, $errorResponse] = $this->resolveValidatedPushInboxDto($request, $idempotencyKey);
        if ($errorResponse !== null || $dto === null) {
            return $errorResponse ?? $this->jsonError($this->responseFactory, 'Invalid sync payload.', 422);
        }
        try {
            $result = $this->syncService->applyInboxEvent(
                $tier,
                trim($dto->eventUuid),
                trim($dto->moduleName),
                $dto->toInboxArray()
            );
            $response = $this->jsonSuccess($this->responseFactory, $result);
        } catch (DomainException $e) {
            $status = in_array($e->getCode(), [409, 503], true) ? $e->getCode() : 422;
            $response = $this->jsonError($this->responseFactory, $e->getMessage(), $status);
        }

        return $response;
    }

    private function handleBatchedPushInbox(
        ServerRequestInterface $request,
        AppTier $tier,
        string $idempotencyKey,
    ): ResponseInterface {
        $val = $this->validateDto($request, SyncHubBatchPayloadDto::class);
        if (!$val->isValid || !$val->dto instanceof SyncHubBatchPayloadDto) {
            return $this->jsonValidation($this->responseFactory, $val->errors);
        }
        $eventDtos = $val->dto->validatedEventDtos();
        $uuids = $eventDtos !== null
            ? array_map(static fn(SyncHubPayloadDto $d): string => $d->eventUuid, $eventDtos)
            : [];
        $expectedBatchKey = SyncHubBatchPayloadDto::computeBatchIdempotencyKey($uuids);
        if ($eventDtos === null || !hash_equals($expectedBatchKey, $idempotencyKey)) {
            $msg = $eventDtos === null
                ? 'Invalid batched sync event entries.'
                : 'Batch Idempotency-Key header mismatch.';

            return $this->jsonError($this->responseFactory, $msg, 422);
        }

        return $this->jsonSuccess($this->responseFactory, [
            'results' => $this->syncService->applyInboxBatch($tier, $eventDtos),
        ]);
    }

    public function acknowledgeOutbox(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeAndResolveTier($request, $tier);
        if ($denied !== null || $tier === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_MISSING_TIER, 403);
        }

        [$acked, $failed, $errorResponse] = $this->resolveValidatedAckPayload($request);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        $updated = $this->syncService->acknowledgeOutbox($tier, $acked, $failed);

        return $this->jsonSuccess($this->responseFactory, ['updated' => $updated]);
    }

    public function syncMailServer(ServerRequestInterface $request): ResponseInterface
    {
        [$tier, $dto, $errorResponse] = $this->resolveMailServerSyncRequest($request);
        if ($errorResponse !== null || $tier === null || $dto === null || $this->mailServerSyncService === null) {
            return $errorResponse ?? $this->jsonError($this->responseFactory, 'Mail server sync unavailable.', 503);
        }

        $result = $this->mailServerSyncService->applyInboundSync($tier, $dto->operation, $dto->recordId, $dto->record);

        return $this->jsonSuccess($this->responseFactory, $result);
    }

    public function pullNewsletter(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeWorkloadSyncEndpoint($request, $tier, $this->newsletterSyncApiService, 'newsletter');
        return ($denied !== null || $tier === null || $this->newsletterSyncApiService === null)
            ? ($denied ?? $this->jsonError($this->responseFactory, 'Newsletter sync unavailable.', 503))
            : $this->jsonSuccess(
                $this->responseFactory,
                $this->newsletterSyncApiService->handlePullQuery($tier, $request->getQueryParams())
            );
    }

    public function syncNewsletter(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeWorkloadSyncEndpoint($request, $tier, $this->newsletterSyncApiService, 'newsletter');
        if ($denied !== null || $tier === null || $this->newsletterSyncApiService === null) {
            return $denied ?? $this->jsonError($this->responseFactory, 'Newsletter sync unavailable.', 503);
        }
        $val = $this->validateDto($request, NewsletterSystemSyncDto::class);
        if (!$val->isValid || !$val->dto instanceof NewsletterSystemSyncDto || !$val->dto->hasValidPayload()) {
            return $val->errors !== []
                ? $this->jsonValidation($this->responseFactory, $val->errors)
                : $this->jsonError($this->responseFactory, 'Invalid newsletter sync payload.', 422);
        }
        return $this->jsonSuccess(
            $this->responseFactory,
            $this->newsletterSyncApiService->handleInboundMutation($tier, $val->dto)
        );
    }

    public function pullCommerce(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeWorkloadSyncEndpoint($request, $tier, $this->commerceSyncApiService, 'commerce');
        return ($denied !== null || $tier === null || $this->commerceSyncApiService === null)
            ? ($denied ?? $this->jsonError($this->responseFactory, 'Commerce sync unavailable.', 503))
            : $this->jsonSuccess(
                $this->responseFactory,
                $this->commerceSyncApiService->handlePullQuery($tier, $request->getQueryParams())
            );
    }

    public function syncCommerce(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeWorkloadSyncEndpoint($request, $tier, $this->commerceSyncApiService, 'commerce');
        if ($denied !== null || $tier === null || $this->commerceSyncApiService === null) {
            return $denied ?? $this->jsonError($this->responseFactory, 'Commerce sync unavailable.', 503);
        }
        $val = $this->validateDto($request, CommerceSystemSyncDto::class);
        if (!$val->isValid || !$val->dto instanceof CommerceSystemSyncDto || !$val->dto->hasValidPayload()) {
            return $val->errors !== []
                ? $this->jsonValidation($this->responseFactory, $val->errors)
                : $this->jsonError($this->responseFactory, 'Invalid commerce sync payload.', 422);
        }
        return $this->jsonSuccess(
            $this->responseFactory, $this->commerceSyncApiService->handleInboundMutation($tier, $val->dto)
        );
    }

    public function syncViewDefaults(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeAndResolveTier($request, $tier);
        if ($denied !== null || $tier === null || $this->viewDefaultsSyncService === null) {
            return $denied ?? $this->jsonError($this->responseFactory, 'View defaults sync unavailable.', 503);
        }
        $val = $this->validateDto($request, ViewDefaultsSystemSyncDto::class);
        if (!$val->isValid || !$val->dto instanceof ViewDefaultsSystemSyncDto) {
            return $this->jsonValidation($this->responseFactory, $val->errors);
        }

        return $this->jsonSuccess(
            $this->responseFactory, $this->viewDefaultsSyncService->applyInboundTierSync($tier, $val->dto)
        );
    }

    private function authorizeWorkloadSyncEndpoint(
        ServerRequestInterface $request, ?AppTier &$tier, ?object $service, string $domain,
    ): ?ResponseInterface {
        $denied = $this->authorizeAndResolveTier($request, $tier);
        if ($denied !== null || $tier === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_MISSING_TIER, 403);
        }
        $validTier = $tier->hasCapability('workspace')
            || $tier->hasCapability('cms')
            || $tier->descriptor()->exposesGuestPlane();
        if (!$validTier) {
            return $this->jsonError($this->responseFactory, "Forbidden: Invalid target tier for {$domain}.", 403);
        }
        return $service === null
            ? $this->jsonError($this->responseFactory, ucfirst($domain) . ' sync service unavailable.', 503)
            : null;
    }

    /** @return array{0: ?AppTier, 1: ?MailServerSystemSyncDto, 2: ?ResponseInterface} */
    private function resolveMailServerSyncRequest(ServerRequestInterface $request): array
    {
        $tierError = $this->authorizeAndVerifyMailServerTier($request, $tier);
        if ($tierError !== null || $tier === null) {
            return [null, null, $tierError ?? $this->jsonError($this->responseFactory, self::ERR_MISSING_TIER, 403)];
        }

        $val = $this->validateDto($request, MailServerSystemSyncDto::class);
        if (!$val->isValid || !$val->dto instanceof MailServerSystemSyncDto || !$val->dto->hasValidUpsertFields()) {
            $err = $val->errors !== []
                ? $this->jsonValidation($this->responseFactory, $val->errors)
                : $this->jsonError($this->responseFactory, 'Required mail server fields are missing.', 422);

            return [null, null, $err];
        }

        return [$tier, $val->dto, null];
    }

    private function authorizeAndVerifyMailServerTier(
        ServerRequestInterface $request, ?AppTier &$tier,
    ): ?ResponseInterface {
        $denied = $this->authorizeAndResolveTier($request, $tier);
        if ($denied !== null || $tier === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_MISSING_TIER, 403);
        }
        if (!$tier->isWorkloadTier() || $tier->hasCapability('cms') || $tier->descriptor()->exposesGuestPlane()) {
            return $this->jsonError($this->responseFactory, 'Forbidden: Invalid target tier for mail_servers.', 403);
        }

        return $this->mailServerSyncService === null
            ? $this->jsonError($this->responseFactory, 'Mail server sync service unavailable.', 503) : null;
    }

    /** @return array{0: ?SyncHubPayloadDto, 1: ?ResponseInterface} */
    private function resolveValidatedPushInboxDto(
        ServerRequestInterface $request,
        string $idempotencyKey,
    ): array {
        $val = $this->validateDto($request, SyncHubPayloadDto::class);
        if (!$val->isValid || !$val->dto instanceof SyncHubPayloadDto) {
            return [null, $this->jsonValidation($this->responseFactory, $val->errors)];
        }

        $uuid = trim($val->dto->eventUuid);
        $mismatch = $idempotencyKey !== $uuid && $idempotencyKey !== 'sync-' . $uuid;

        return $mismatch
            ? [null, $this->jsonError($this->responseFactory, 'Idempotency-Key header must match event_uuid.', 422)]
            : [$val->dto, null];
    }

    /** @return array{0: list<string>, 1: array<string, string>, 2: ?ResponseInterface} */
    private function resolveValidatedAckPayload(ServerRequestInterface $request): array
    {
        $val = $this->validateDto($request, SyncOutboxAckDto::class);
        if (!$val->isValid || !$val->dto instanceof SyncOutboxAckDto) {
            return [[], [], $this->jsonValidation($this->responseFactory, $val->errors)];
        }
        $acked = $val->dto->validatedAckedUuids();
        $failed = $val->dto->validatedFailedMap();
        $errMsg = 'acked_uuids and failed keys must be valid RFC 4122 UUIDs.';
        return ($acked === null || $failed === null)
            ? [[], [], $this->jsonError($this->responseFactory, $errMsg, 422)]
            : [$acked, $failed, null];
    }

    private function authorizeAndResolveTier(ServerRequestInterface $request, ?AppTier &$tier): ?ResponseInterface
    {
        $tier = null;
        if (($authFailure = $this->authorizeSystemSyncPlane($request)) !== null) {
            return $authFailure;
        }
        $attr = $request->getAttribute('app_tier');
        if (!$attr instanceof AppTier) {
            return $this->jsonError($this->responseFactory, self::ERR_MISSING_TIER, 403);
        }
        $tier = $attr;
        return null;
    }

    private function authorizeSystemSyncPlane(ServerRequestInterface $request): ?ResponseInterface
    {
        if ($request->getAttribute('actor_token_verified') === true) {
            return $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN, 403);
        }
        if ($this->isVerifiedPanelSubrequest($request)) {
            return null;
        }
        $authType = $request->getAttribute('auth_type');
        return (is_string($authType) && trim($authType) === 'token')
            ? $this->authorizeTokenCaller($request)
            : $this->resolveNonTokenSyncPlaneError($request, $authType);
    }

    private function resolveNonTokenSyncPlaneError(ServerRequestInterface $request, mixed $authType): ResponseInterface
    {
        $ctx = $request->getAttribute('permission_context');
        if ($ctx instanceof PermissionContext && $ctx->isAuthenticated()) {
            return $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN, 403);
        }
        $hasCallerHint = $request->getAttribute('issuer_tier') !== null
            || (is_string($authType) && trim($authType) !== '');
        return $this->jsonError(
            $this->responseFactory,
            $hasCallerHint ? self::ERR_FORBIDDEN : self::ERR_UNAUTHENTICATED,
            $hasCallerHint ? 403 : 401
        );
    }

    private function isVerifiedPanelSubrequest(ServerRequestInterface $request): bool
    {
        $issuer = $request->getAttribute('issuer_tier');
        $isPanelIssuer = $issuer === AppTier::panel() || $issuer === AppTier::panel()->value;
        return $isPanelIssuer && ($request->getAttribute('tier_signature_verified') === true
            || $request->getAttribute('internal_subrequest') === true);
    }

    private function authorizeTokenCaller(ServerRequestInterface $request): ?ResponseInterface
    {
        $scopes = $request->getAttribute('scopes');
        $scopeList = is_array($scopes) ? $scopes : [];
        $hasSystemScope = in_array('system', $scopeList, true) || in_array('cluster:sync', $scopeList, true);
        $actorTierId = (int) $request->getAttribute('actor_tier_id', 0);
        $apiKey = $request->getAttribute('api_key');
        $isTrustedSystemKey = $apiKey === null
            || ($apiKey instanceof ApiKey && $apiKey->isSystemAccount && $apiKey->apiPlane === ApiPlane::System);

        if ($hasSystemScope && $actorTierId === AppTier::panel()->tierId() && $isTrustedSystemKey) {
            return null;
        }

        return $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN, 403);
    }
}
