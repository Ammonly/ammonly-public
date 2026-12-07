<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Template\Application\Importer\TemplatePackageImportException;
use App\Core\Template\Application\Service\StorefrontThemeCloneService;
use App\Core\Template\Presentation\Dto\CloneStorefrontThemeRequestDto;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * REST API Controller handling update-safe Storefront child-theme cloning
 * (`POST /api/v1/system/view-templates/clone`).
 *
 * Enforces positive CBAC (`canAction('create', 'view_templates')`), optional Step-Up Sudo,
 * centralized DTO validation, and automatic remote Shop cluster propagation.
 *
 * @package App\Core\Template\Presentation\Api
 */
final readonly class ViewTemplateCloneApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validator;

    public function __construct(
        private StorefrontThemeCloneService $cloneService,
        private PermissionGuard $permissionGuard,
        private ResponseFactoryInterface $responseFactory,
        ?RequestValidationService $validator = null,
        private ?SudoModeMiddleware $sudoMiddleware = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function cloneStorefrontTheme(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeRequest($ctx);
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($request, CloneStorefrontThemeRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof CloneStorefrontThemeRequestDto) {
            return $this->jsonResponse($this->responseFactory, [
                'success' => false,
                'error'   => 'Validation failed.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        return $this->runWithOptionalSudo(
            $request,
            fn(): ResponseInterface => $this->executeClone($dto, $ctx->actorUserId, true)
        );
    }

    /**
     * POST /api/v1/cluster/view-templates/clone (signed inbound Control-Plane call on Shop node).
     */
    public function cloneFromClusterControlPlane(
        ServerRequestInterface $request,
        bool $isAuthorizedPanel,
    ): ResponseInterface {
        if (!$isAuthorizedPanel) {
            return $this->jsonError(
                $this->responseFactory,
                'Only the paired Panel control-plane may clone storefront themes on this node.',
                403
            );
        }

        $validation = $this->validator->validateRequest($request, CloneStorefrontThemeRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof CloneStorefrontThemeRequestDto) {
            return $this->jsonResponse($this->responseFactory, [
                'success' => false,
                'error'   => 'Validation failed.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        return $this->executeClone($dto, 1, false);
    }

    private function executeClone(
        CloneStorefrontThemeRequestDto $dto,
        int $actorUserId,
        bool $allowRemoteDispatch,
    ): ResponseInterface {
        $overrides = array_values(array_filter($dto->seedOverrides, 'is_string'));
        try {
            $remoteData = $allowRemoteDispatch
                ? $this->cloneService->dispatchToRemoteShopIfPaired([
                    'slug'               => $dto->slug,
                    'name'               => $dto->name,
                    'source_template_id' => $dto->sourceTemplateId,
                    'set_as_default'     => $dto->setAsDefault,
                    'seed_overrides'     => $overrides,
                    'custom_css'         => $dto->customCss,
                ])
                : null;
            $data = $remoteData ?? $this->cloneService->cloneChildTheme(
                $dto->slug,
                $dto->name,
                $dto->sourceTemplateId,
                $dto->setAsDefault,
                $overrides,
                $dto->customCss,
                $actorUserId
            );

            return $this->jsonResponse($this->responseFactory, ['success' => true, 'data' => $data], 201);
        } catch (TemplatePackageImportException $e) {
            $status = ($e->httpStatus >= 400 && $e->httpStatus < 600) ? $e->httpStatus : 422;

            return $this->jsonError($this->responseFactory, $e->getMessage(), $status);
        }
    }

    private function authorizeRequest(PermissionContext $ctx): ?ResponseInterface
    {
        if (!$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        $actorTier = AppTier::tryFromTierId($ctx->actorTierId);
        if ($actorTier === null || !TierAccessPolicy::isModuleOperationalOnTier($actorTier, 'view_templates')) {
            return $this->jsonError($this->responseFactory, 'Control-Plane Panel tier required.', 403);
        }

        return $this->permissionGuard->canAction($ctx, 'create', 'view_templates')
            ? null
            : $this->jsonError($this->responseFactory, 'Access denied: missing create capability.', 403);
    }

    /**
     * @param callable(): ResponseInterface $operation
     */
    private function runWithOptionalSudo(ServerRequestInterface $request, callable $operation): ResponseInterface
    {
        if ($this->sudoMiddleware === null) {
            return $operation();
        }
        $handler = new class ($operation) implements RequestHandlerInterface {
            /** @param callable(): ResponseInterface $op */
            public function __construct(private mixed $op)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->op)();
            }
        };

        return $this->sudoMiddleware->process($request, $handler);
    }
}
