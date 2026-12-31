<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asr\Application\DTO\TinyAsrConfigUpdateDto;
use App\Core\Asr\Application\DTO\TinyAsrPackChunkUploadDto;
use App\Core\Asr\Application\DTO\TinyAsrPackInstallDto;
use App\Core\Asr\Application\Service\TinyAsrManagementService;
use App\Core\Asr\Domain\Exception\TinyAsrException;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Pure Presentation REST API controller for `#80 Integrations` 1-Click TinyASR management
 * (`/api/v1/integrations/{id}/asr-*`).
 *
 * Enforces positive CBAC (`PermissionGuard::canView` / `canAction` / `canRecord` BOLA)
 * and centralized DTO hydration (`RequestValidationService`).
 *
 * @package App\Core\Asr\Presentation\Api
 */
final readonly class TinyAsrAdminApiController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'integrations';
    private const string ERR_FORBIDDEN = 'Forbidden.';
    private const string ERR_NOT_FOUND = 'TinyASR integration record not found.';

    public function __construct(
        private TinyAsrManagementService $service,
        private ResponseFactoryInterface $factory,
        private ?PermissionGuard $permissionGuard = null,
        private RequestValidationService $validator = new RequestValidationService(),
    ) {
    }

    public function status(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        $tier = $this->resolveManagedTier($req, $ctx);
        $denied = $this->authorizeAndCheckBola($ctx, $tier, $id, 'view');
        if ($denied !== null) {
            return $denied;
        }

        return $this->runDomainAction(fn(): array => $this->service->getStatus($tier, $id));
    }

    public function installPacks(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        $tier = $this->resolveManagedTier($req, $ctx);
        $denied = $this->authorizeAndCheckBola($ctx, $tier, $id, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($req, TinyAsrPackInstallDto::class);
        if (!$validation->isValid() || !$validation->getDto() instanceof TinyAsrPackInstallDto) {
            return $this->validationFailedResponse($validation->getErrors());
        }
        /** @var TinyAsrPackInstallDto $dto */
        $dto = $validation->getDto();

        return $this->runDomainAction(fn(): array => $this->service->installLanguages($tier, $id, $dto));
    }

    public function uploadPackChunk(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        $tier = $this->resolveManagedTier($req, $ctx);
        $denied = $this->authorizeAndCheckBola($ctx, $tier, $id, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($req, TinyAsrPackChunkUploadDto::class);
        if (!$validation->isValid() || !$validation->getDto() instanceof TinyAsrPackChunkUploadDto) {
            return $this->validationFailedResponse($validation->getErrors());
        }
        /** @var TinyAsrPackChunkUploadDto $dto */
        $dto = $validation->getDto();

        return $this->runDomainAction(fn(): array => $this->service->uploadPackChunk($tier, $id, $dto));
    }

    public function updateConfig(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        $tier = $this->resolveManagedTier($req, $ctx);
        $denied = $this->authorizeAndCheckBola($ctx, $tier, $id, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($req, TinyAsrConfigUpdateDto::class);
        if (!$validation->isValid() || !$validation->getDto() instanceof TinyAsrConfigUpdateDto) {
            return $this->validationFailedResponse($validation->getErrors());
        }
        /** @var TinyAsrConfigUpdateDto $dto */
        $dto = $validation->getDto();

        return $this->runDomainAction(fn(): array => $this->service->updateConfiguration($tier, $id, $dto));
    }

    public function deletePack(
        ServerRequestInterface $req,
        PermissionContext $ctx,
        int $id,
        string $fileName,
    ): ResponseInterface {
        $tier = $this->resolveManagedTier($req, $ctx);
        $denied = $this->authorizeAndCheckBola($ctx, $tier, $id, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        return $this->runDomainAction(fn(): array => $this->service->deletePack($tier, $id, $fileName));
    }

    private function authorizeAndCheckBola(
        PermissionContext $ctx,
        AppTier $tier,
        int $id,
        string $operation,
    ): ?ResponseInterface {
        if (!$ctx->isAuthenticated()) {
            return $this->buildJsonResponse($this->factory, [
                'success' => false,
                'error'   => 'Authentication required.',
            ], 401);
        }

        $canModule = $this->permissionGuard !== null
            && $this->permissionGuard->canView($ctx, self::MODULE_NAME)
            && ($operation === 'view' || $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_NAME));
        $record = $canModule ? $this->service->findIntegrationById($tier, $id) : null;
        if (!$canModule || ($record !== null && !$this->permissionGuard->canRecord($ctx, $record, $operation))) {
            return $this->buildJsonResponse($this->factory, ['success' => false, 'error' => self::ERR_FORBIDDEN], 403);
        }

        return $record === null
            ? $this->buildJsonResponse($this->factory, ['success' => false, 'error' => self::ERR_NOT_FOUND], 404)
            : null;
    }

    /**
     * @param Closure(): array<string, mixed> $callback
     */
    private function runDomainAction(Closure $callback): ResponseInterface
    {
        try {
            return $this->buildJsonResponse($this->factory, [
                'success' => true,
                'data'    => $callback(),
            ]);
        } catch (TinyAsrException $e) {
            return $this->buildJsonResponse($this->factory, [
                'success'    => false,
                'error'      => $e->getMessage(),
                'error_code' => $e->errorCode,
            ], $e->httpStatus);
        }
    }

    /** @param array<string, mixed> $errors */
    private function validationFailedResponse(array $errors): ResponseInterface
    {
        return $this->buildJsonResponse($this->factory, [
            'success' => false,
            'error'   => 'Validation failed.',
            'errors'  => $errors,
        ], 422);
    }

    private function resolveManagedTier(ServerRequestInterface $req, PermissionContext $ctx): AppTier
    {
        $targetHdr = trim($req->getHeaderLine('X-Target-Tier'));
        if ($targetHdr !== '' && $ctx->actorTierId === AppTier::panel()->tierId()) {
            $parsed = AppTier::tryFromProfile($targetHdr);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::panel();
    }
}
