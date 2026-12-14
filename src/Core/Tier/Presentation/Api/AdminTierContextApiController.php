<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\DTO\SwitchAdminTierContextDto;
use App\Core\Tier\Application\Service\AdminTierContextService;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Application\Service\EffectiveModuleTierResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Panel REST API Controller switching the active managed tier in session (`POST /api/v1/system/tier-context/switch`).
 *
 * Eliminates `?tier=` query-string parameters across UI links and queues standard bottom-right toast notifications.
 *
 * @package App\Core\Tier\Presentation\Api
 */
final readonly class AdminTierContextApiController
{
    use ApiResponseTrait;

    private AdminTierContextServiceInterface $tierContext;
    private RequestValidationService $validationService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        ?AdminTierContextServiceInterface $tierContext = null,
        ?SessionInterface $session = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
        $this->tierContext = $tierContext ?? new AdminTierContextService($session);
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    public function actionSwitch(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $guardResponse = $this->guardPanelAuthentication($request, $context);
        if ($guardResponse !== null) {
            return $guardResponse;
        }

        $validation = $this->validationService->validateRequest($request, SwitchAdminTierContextDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof SwitchAdminTierContextDto) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => [
                    'code'    => 'VALIDATION_FAILED',
                    'message' => 'Invalid tier switch payload.',
                    'details' => $validation->getErrors(),
                ],
            ], 422);
        }

        $targetTier = AppTier::tryFromProfile($dto->resolvedTierSlug()) ?? AppTier::controlPlane();
        $this->tierContext->setActiveTier($targetTier);
        $toast = [
            'key'    => EffectiveModuleTierResolver::TOAST_KEY_SWITCHED,
            'type'   => 'success',
            'params' => ['tier' => $targetTier->displayName()],
        ];
        $this->tierContext->queueTierToast($toast['key'], $toast['type'], $toast['params']);

        return $this->jsonResponse([
            'success' => true,
            'data'    => [
                'active_tier'       => $targetTier->value,
                'active_tier_id'    => $targetTier->tierId(),
                'active_tier_label' => $targetTier->displayName(),
                'redirect_url'      => $this->tierContext->buildTierUrl($targetTier, $dto->resolvedCurrentPath()),
                'toast'             => $toast,
            ],
        ]);
    }

    private function guardPanelAuthentication(
        ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?ResponseInterface {
        $ctx = $this->resolvePermissionContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => ['code' => 'UNAUTHENTICATED', 'message' => 'Authentication required.'],
            ], 401);
        }
        $actorTier = AppTier::tryFromTierId($ctx->actorTierId);
        if ($actorTier === null || !$actorTier->supportsMultiTierManagement()) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => ['code' => 'PANEL_TIER_REQUIRED', 'message' => 'Tier switching is restricted to Panel.'],
            ], 403);
        }

        return null;
    }

    private function resolvePermissionContext(
        ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory?->createFromRequest($request);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, $payload, $status);
    }
}
