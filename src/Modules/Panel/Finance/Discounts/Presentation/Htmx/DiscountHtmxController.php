<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\Finance\Discounts\Application\DTO\DiscountRateDto;
use App\Modules\Panel\Finance\Discounts\Application\Service\DiscountApplicationService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * HTMX Controller for Discount management interface partials and modal interactions.
 */
final readonly class DiscountHtmxController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'discounts';
    private const string ERR_SAVE_ALERT =
        "<div class='alert alert-danger mb-3'>Invalid discount data or save failed.</div>";

    private RequestValidationService $validationService;

    public function __construct(
        private DiscountApplicationService $discountService,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Render Discounts tab content (GET /htmx/discount/tab-discounts).
     */
    public function tabDiscounts(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $discounts = $this->discountService->getDiscounts();
        $html = $this->twig->render('discount/partials/discounts_tab.twig', [
            'discounts' => $discounts,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Render Rate Modal for Create or Edit (GET /htmx/discount/rate-modal/{id:\d+}?).
     */
    public function rateModal(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $queryParams = $request->getQueryParams();
        $rawId = $request->getAttribute('id') ?? $queryParams['id'] ?? 0;
        $id = (int) $rawId;

        $discount = $id > 0 ? $this->discountService->getDiscount($id) : null;

        $html = $this->twig->render('discount/partials/rate_modal.twig', [
            'discount' => $discount,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Save Rate via HTMX Form (POST /htmx/discount/rate-save).
     */
    public function rateSave(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->validationService->extractSanitizedBody($request);
        $rawId = $request->getAttribute('id') ?? $body['id'] ?? null;
        $id = ($rawId !== null && $rawId !== '' && (int) $rawId > 0) ? (int) $rawId : null;
        $action = $id !== null ? 'edit' : 'create';
        if (($denied = $this->authorize($request, $action, $ctx)) !== null) {
            return $denied;
        }

        try {
            $dto = DiscountRateDto::fromArray($body, $id);
            $validation = $this->validationService->validateDto($dto);
            if (!$validation->isValid) {
                throw new \InvalidArgumentException('Validation failed.');
            }
            $existingRate = ($dto->id !== null && $dto->id > 0)
                ? $this->discountService->getDiscount($dto->id) : null;
            $existingOwner = $existingRate !== null ? $existingRate->owner : 0;
            $this->discountService->saveDiscount($dto, self::resolveOwnerId($ctx, $existingOwner));

            return $this->tabDiscounts($request);
        } catch (Exception $e) {
            error_log('[DiscountHtmxController::rateSave] ' . $e->getMessage());
            return $this->htmlResponse(self::ERR_SAVE_ALERT, 422);
        }
    }

    /**
     * Toggle Rate Active Status (POST /htmx/discount/rate-toggle/{id:\d+}).
     */
    public function rateToggle(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit', $ctx)) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $rate = $this->discountService->getDiscount($id);

        if ($rate !== null) {
            $dto = new DiscountRateDto(
                id: $rate->id,
                discountCode: $rate->discountCode,
                discountName: $rate->discountName,
                discountType: $rate->discountType->value,
                discountValue: $rate->discountValue,
                isDefault: $rate->isDefault,
                isActive: !$rate->isActive,
            );
            $this->discountService->saveDiscount($dto, self::resolveOwnerId($ctx, $rate->owner));
        }

        return $this->tabDiscounts($request);
    }

    private static function resolveOwnerId(?PermissionContext $ctx, int $existingOwner = 0): int
    {
        if ($existingOwner > 0) {
            return $existingOwner;
        }

        return ($ctx !== null && $ctx->actorUserId > 0) ? $ctx->actorUserId : 1;
    }

    /**
     * Delete Rate (DELETE /htmx/discount/rate-delete/{id:\d+}).
     */
    public function rateDelete(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'delete')) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $this->discountService->deleteDiscount($id);

        return $this->tabDiscounts($request);
    }

    private function authorize(
        ?ServerRequestInterface $request,
        ?string $action = null,
        ?PermissionContext &$resolvedCtx = null,
    ): ?ResponseInterface {
        if ($this->permissionGuard === null) {
            return $this->htmlResponse('Forbidden', 403);
        }

        $attrCtx = $request?->getAttribute('permission_context');
        $resolvedCtx = $attrCtx instanceof PermissionContext ? $attrCtx : $this->resolveContext($request);
        if ($resolvedCtx === null || !$resolvedCtx->isAuthenticated()) {
            return $this->htmlResponse('Unauthorized', 401);
        }

        $allowed = $this->permissionGuard->canView($resolvedCtx, self::MODULE_NAME)
            && ($action === null || $this->permissionGuard->canAction($resolvedCtx, $action, self::MODULE_NAME));

        return $allowed ? null : $this->htmlResponse('Forbidden', 403);
    }

    private function resolveContext(?ServerRequestInterface $request): ?PermissionContext
    {
        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        if ($request !== null) {
            return (new PermissionContextFactory($session))->createFromRequest($request);
        }
        $user = $session?->get('user');

        return (is_array($user) && !empty($user['id'])) ? PermissionContext::fromSession($user, '127.0.0.1') : null;
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
