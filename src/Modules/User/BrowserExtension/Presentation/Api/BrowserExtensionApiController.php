<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\BrowserExtension\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\User\BrowserExtension\Application\DTO\{
    BrowserExtensionHandshakeRequestDto,
    BrowserExtensionImportBatchDto,
    BrowserExtensionPairRequestDto,
    BrowserExtensionPurgeRequestDto,
};
use App\Modules\User\BrowserExtension\Application\Service\{
    BrowserExtensionContactImportService,
    BrowserExtensionOriginResolver,
    BrowserExtensionPackageBuilderService,
    BrowserExtensionSessionStateService,
};
use App\Modules\User\BrowserExtension\Domain\Contract\BrowserExtensionFeaturePolicyInterface;
use App\Modules\User\BrowserExtension\Domain\Exception\BrowserExtensionException;
use App\Modules\User\BrowserExtension\Domain\Model\BrowserExtensionPairing;
use App\Modules\User\BrowserExtension\Domain\Repository\BrowserExtensionPairingRepositoryInterface;
use App\Modules\User\BrowserExtension\Domain\Service\BrowserExtensionCryptoService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Yiisoft\Session\SessionInterface;

/**
 * Session-only REST API controller for CRM Browser Extension pairing, universal Firefox `.xpi` delivery,
 * one-time `.zip` download, mutual HMAC-SHA256 handshake verification, contact import, and signed purge.
 *
 * @package App\Modules\User\BrowserExtension\Presentation\Api
 */
final readonly class BrowserExtensionApiController
{
    use ApiResponseTrait;

    private const string HEADER_CACHE_CONTROL = 'Cache-Control';
    private const string NO_STORE = 'no-store, no-cache, must-revalidate, private';
    private const string ERR_FORBIDDEN = 'Browser extension access is disabled or not permitted for this profile.';
    private const string ERR_NOT_FOUND = 'Paired browser extension not found.';
    private const string ERR_VALIDATION = 'Validation failed.';

    private BrowserExtensionCryptoService $crypto;
    private BrowserExtensionSessionAuthorizer $authorizer;
    private RequestValidationService $validator;

    public function __construct(
        private BrowserExtensionPairingRepositoryInterface $pairingRepository,
        private BrowserExtensionContactImportService $importService,
        private BrowserExtensionPackageBuilderService $packageBuilder,
        private BrowserExtensionSessionStateService $sessionState,
        BrowserExtensionFeaturePolicyInterface $featurePolicy,
        PermissionGuard $permissionGuard,
        private SessionInterface $session,
        private ResponseFactoryInterface $factory,
        ?BrowserExtensionCryptoService $crypto = null,
        ?BrowserExtensionOriginResolver $originResolver = null,
        ?RequestValidationService $validator = null,
        private ?BrowserExtensionAiApiController $aiController = null,
    ) {
        $this->crypto = $crypto ?? new BrowserExtensionCryptoService();
        $this->authorizer = new BrowserExtensionSessionAuthorizer(
            $featurePolicy,
            $permissionGuard,
            $session,
            $factory,
            $originResolver
        );
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function status(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, $crmOrigin, $denied] = $this->authorizeSessionRequest($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        $pairings = $this->pairingRepository->listActiveByUser($ctx->actorUserId);
        $nonceTuple = $pairings !== []
            ? $this->sessionState->issueHandshakeNonce($ctx->actorUserId, $crmOrigin)
            : null;
        $offers = [];
        $publicItems = [];

        foreach ($pairings as $pairing) {
            $publicItems[] = $pairing->toPublicArray();
            if ($nonceTuple !== null) {
                $offers[] = $this->buildServerHelloOffer($pairing, $crmOrigin, $nonceTuple);
            }
        }

        return $this->jsonSuccess($this->factory, [
            'enabled'      => true,
            'crm_origin'   => $crmOrigin,
            'xpi_url'      => '/api/v1/user/browser-extension/xpi',
            'max_pairings' => BrowserExtensionPairingRepositoryInterface::MAX_PAIRINGS_PER_USER,
            'pairings'     => $publicItems,
            'offers'       => $offers,
        ])->withHeader(self::HEADER_CACHE_CONTROL, self::NO_STORE);
    }

    public function createPairing(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, $crmOrigin, $denied] = $this->authorizeSessionRequest($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        $val = $this->validator->validateRequest($request, BrowserExtensionPairRequestDto::class);
        if (!$val->isValid() || !$val->dto instanceof BrowserExtensionPairRequestDto) {
            return $this->jsonError($this->factory, self::ERR_VALIDATION, 422, $val->getErrors());
        }

        return $this->persistAndIssuePairingResponse($ctx->actorUserId, $crmOrigin, trim($val->dto->device_label));
    }

    public function downloadUniversalXpi(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, , $denied] = $this->authorizeSessionRequest($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        $xpiBytes = $this->packageBuilder->buildUniversalXpiArchive();
        $base = $this->binaryArchiveResponse($xpiBytes, 'application/x-xpinstall');
        $forceAttachment = (string) ($request->getQueryParams()['download'] ?? '') === '1';

        return $forceAttachment
            ? $base->withHeader('Content-Disposition', 'attachment; filename="ammonly-crm-contacts-extension.xpi"')
            : $base->withHeader('Content-Disposition', 'inline; filename="ammonly-crm-contacts-extension.xpi"');
    }

    public function downloadPackage(ServerRequestInterface $request, string $downloadToken): ResponseInterface
    {
        [$ctx, , $denied] = $this->authorizeSessionRequest($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        $ticket = $this->sessionState->consumeOneTimeDownloadTicket($ctx->actorUserId, $downloadToken);
        if ($ticket === null) {
            return $this->jsonError($this->factory, 'Download link has expired or was already used.', 410);
        }

        $locale = (string) ($this->session->get('locale') ?? 'pl');
        $zipBytes = $this->packageBuilder->buildZipArchive(
            $ticket['origin'], $ticket['pairing_id'], $ticket['raw_key'], $ticket['key_hint'], $locale
        );

        return $this->binaryArchiveResponse($zipBytes, 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="ammonly-crm-contacts-extension.zip"');
    }

    public function revokePairing(ServerRequestInterface $request, int $id): ResponseInterface
    {
        [$ctx, , $denied] = $this->authorizeSessionRequest($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        return $this->pairingRepository->revokeByIdAndUser($id, $ctx->actorUserId)
            ? $this->jsonSuccess($this->factory, ['revoked' => true, 'id' => $id])
            : $this->jsonError($this->factory, self::ERR_NOT_FOUND, 404);
    }

    public function verifyHandshake(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, $crmOrigin, $denied] = $this->authorizeSessionRequest($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        $val = $this->validator->validateRequest($request, BrowserExtensionHandshakeRequestDto::class);
        if (!$val->isValid() || !$val->dto instanceof BrowserExtensionHandshakeRequestDto) {
            return $this->jsonError($this->factory, self::ERR_VALIDATION, 422, $val->getErrors());
        }

        return $this->executeHandshakeVerification($ctx, $crmOrigin, $val->dto);
    }

    public function importContacts(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, $crmOrigin, $denied] = $this->authorizeSessionRequest($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        $val = $this->validator->validateRequest($request, BrowserExtensionImportBatchDto::class);
        if (!$val->isValid() || !$val->dto instanceof BrowserExtensionImportBatchDto) {
            return $this->jsonError($this->factory, self::ERR_VALIDATION, 422, $val->getErrors());
        }

        return $this->executeBatchImport($ctx, $crmOrigin, $val->dto);
    }

    public function authorizePurge(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, $crmOrigin, $denied] = $this->authorizeSessionRequest($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        $val = $this->validator->validateRequest($request, BrowserExtensionPurgeRequestDto::class);
        if (!$val->isValid() || !$val->dto instanceof BrowserExtensionPurgeRequestDto) {
            return $this->jsonError($this->factory, self::ERR_VALIDATION, 422, $val->getErrors());
        }
        $dto = $val->dto;
        $pairing = $this->pairingRepository->findActiveByUserAndPairingId($ctx->actorUserId, $dto->pairing_id);

        return $pairing === null
            ? $this->jsonError($this->factory, self::ERR_NOT_FOUND, 404)
            : $this->jsonSuccess($this->factory, [
                'purge_token' => $this->crypto->createSignedPurgeToken(
                    $this->pairingRepository->decryptHmacKeyHex($pairing),
                    $pairing->pairingId, $crmOrigin, $dto->mode, $dto->client_item_ids
                ),
            ])->withHeader(self::HEADER_CACHE_CONTROL, self::NO_STORE);
    }

    public function enrichBatch(ServerRequestInterface $request): ResponseInterface
    {
        return $this->aiController !== null
            ? $this->aiController->enrichBatch($request)
            : $this->jsonError($this->factory, 'AI Copilot enrichment is unavailable.', 503);
    }

    public function extractVisionOcr(ServerRequestInterface $request): ResponseInterface
    {
        return $this->aiController !== null
            ? $this->aiController->extractVisionOcr($request)
            : $this->jsonError($this->factory, 'AI Vision OCR is unavailable.', 503);
    }

    private function binaryArchiveResponse(string $bytes, string $mime): ResponseInterface
    {
        $response = $this->factory->createResponse(200);
        $response->getBody()->write($bytes);
        $response->getBody()->rewind();

        return $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader(self::HEADER_CACHE_CONTROL, self::NO_STORE);
    }

    /**
     * @param array{server_nonce: string, issued_at: int} $nonceTuple
     * @return array{pairing_id: string, server_nonce: string, issued_at: int, server_hello_mac: string}
     */
    private function buildServerHelloOffer(
        BrowserExtensionPairing $pairing, string $crmOrigin, array $nonceTuple
    ): array {
        $hmacKeyHex = $this->pairingRepository->decryptHmacKeyHex($pairing);

        return [
            'pairing_id'       => $pairing->pairingId,
            'server_nonce'     => $nonceTuple['server_nonce'],
            'issued_at'        => $nonceTuple['issued_at'],
            'server_hello_mac' => $this->crypto->signServerHello(
                $hmacKeyHex, $pairing->pairingId, $crmOrigin, $nonceTuple['server_nonce'], $nonceTuple['issued_at']
            ),
        ];
    }

    private function persistAndIssuePairingResponse(int $userId, string $crmOrigin, string $label): ResponseInterface
    {
        try {
            $creds = $this->crypto->generateCredentials();
            $saved = $this->pairingRepository->createPairing(
                $userId, $creds->pairingId, $label, $creds->keyHint, $creds->derivedHmacKeyHex
            );
            $downloadToken = $this->sessionState->issueOneTimeDownloadTicket(
                $userId, $crmOrigin, $creds->pairingId, $creds->rawPairingKey, $creds->keyHint
            );
            $locale = (string) ($this->session->get('locale') ?? 'pl');
            $pairingToken = $this->packageBuilder->encodePairingToken(
                $crmOrigin, $creds->pairingId, $creds->rawPairingKey, $creds->keyHint, $locale
            );

            return $this->jsonSuccess($this->factory, [
                'pairing'       => $saved->toPublicArray(),
                'download_url'  => '/api/v1/user/browser-extension/download/' . $downloadToken,
                'xpi_url'       => '/api/v1/user/browser-extension/xpi',
                'pairing_token' => $pairingToken,
                'expires_in'    => BrowserExtensionSessionStateService::DOWNLOAD_TTL_SECONDS,
            ], 201)->withHeader(self::HEADER_CACHE_CONTROL, self::NO_STORE);
        } catch (BrowserExtensionException $e) {
            return $this->jsonError($this->factory, $e->getMessage(), 409);
        }
    }

    private function executeHandshakeVerification(
        PermissionContext $ctx, string $crmOrigin, BrowserExtensionHandshakeRequestDto $dto
    ): ResponseInterface {
        if (!$this->sessionState->consumeHandshakeNonce($ctx->actorUserId, $crmOrigin, $dto->server_nonce)) {
            return $this->jsonError($this->factory, 'Invalid or expired handshake challenge nonce.', 403);
        }
        $pairing = $this->pairingRepository->findActiveByUserAndPairingId($ctx->actorUserId, $dto->pairing_id);

        return $pairing === null
            ? $this->jsonError($this->factory, self::ERR_NOT_FOUND, 404)
            : $this->verifyProofAndRespond($ctx, $crmOrigin, $pairing, $dto);
    }

    private function verifyProofAndRespond(
        PermissionContext $ctx,
        string $crmOrigin,
        BrowserExtensionPairing $pairing,
        BrowserExtensionHandshakeRequestDto $dto,
    ): ResponseInterface {
        $valid = $this->crypto->verifyClientProof(
            $this->pairingRepository->decryptHmacKeyHex($pairing),
            $pairing->pairingId, $crmOrigin, $dto->server_nonce, $dto->ext_nonce, $dto->batch_sha256,
            $dto->client_proof_mac
        );
        if (!$valid) {
            return $this->jsonError($this->factory, 'Handshake cryptographic proof verification failed.', 403);
        }

        $this->pairingRepository->recordActivity($ctx->actorUserId, $pairing->pairingId, 0);

        return $this->jsonSuccess($this->factory, [
            'verified'     => true,
            'pairing_id'   => $pairing->pairingId,
            'device_label' => $pairing->deviceLabel,
            'analysis'     => $this->importService->analyzeCandidates($dto->candidates, $ctx),
        ])->withHeader(self::HEADER_CACHE_CONTROL, self::NO_STORE);
    }

    private function executeBatchImport(
        PermissionContext $ctx, string $crmOrigin, BrowserExtensionImportBatchDto $dto
    ): ResponseInterface {
        $pairing = $this->pairingRepository->findActiveByUserAndPairingId($ctx->actorUserId, $dto->pairing_id);
        if ($pairing === null) {
            return $this->jsonError($this->factory, self::ERR_NOT_FOUND, 404);
        }

        $batchOutcome = $this->importService->importApprovedBatch($dto->contacts, $ctx);
        $importedIds = array_map(static fn(array $r): string => $r['client_item_id'], $batchOutcome['imported']);
        $this->pairingRepository->recordActivity($ctx->actorUserId, $pairing->pairingId, count($importedIds));

        $purgeToken = ($dto->purge_after_import && $importedIds !== [])
            ? $this->crypto->createSignedPurgeToken(
                $this->pairingRepository->decryptHmacKeyHex($pairing),
                $pairing->pairingId, $crmOrigin, 'selected', $importedIds
            )
            : null;

        return $this->jsonSuccess($this->factory, [
            'imported'    => $batchOutcome['imported'],
            'errors'      => $batchOutcome['errors'],
            'purge_token' => $purgeToken,
        ], 201)->withHeader(self::HEADER_CACHE_CONTROL, self::NO_STORE);
    }

    /** @return array{0: ?PermissionContext, 1: string, 2: ?ResponseInterface} */
    private function authorizeSessionRequest(ServerRequestInterface $request): array
    {
        return $this->authorizer->authorize($request);
    }
}
