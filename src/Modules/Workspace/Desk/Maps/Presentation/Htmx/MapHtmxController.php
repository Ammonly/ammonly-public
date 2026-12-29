<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Maps\Application\DTO\MapBatchModalRequestDto;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapAccessGuardHelper;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapModalApplicationService;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapApiClientInterface;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\SmartMapLoadBalancer;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Map HTMX Partial Controller with fail-close authentication, CBAC, BOLA, and DTO validation.
 *
 * @package App\Modules\Workspace\Desk\Maps\Presentation\Htmx
 */
final readonly class MapHtmxController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';

    private ?PermissionGuard $guard;

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private MapApiClientInterface $mapClient,
        private MapModalApplicationService $modalService,
        private ?SmartMapLoadBalancer $loadBalancer = null,
        ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        private mixed $authStorage = null,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
        $this->guard = MapAccessGuardHelper::resolveGuard($permissionGuard, $this->authStorage);
    }

    /**
     * Handles /htmx/maps/record-modal/{module}/{id:\d+}.
     */
    public function recordModal(
        string $module,
        int $id,
        ?PermissionContext $context = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        $authError = $this->checkAuthorization($ctx, $module);
        if ($authError !== null) {
            return $authError;
        }

        $hierarchyData = $this->modalService->findRecordWithHierarchy($module, $id, $ctx, $this->guard);
        $record = $hierarchyData['record'] ?? [];
        $hierarchyRecords = $hierarchyData['hierarchy'] ?? [];

        $html = $this->twig->render('modules/map/partials/record_modal.twig', [
            'module'                 => $module,
            'record_id'              => $id,
            'record'                 => is_array($record) ? $record : [],
            'hierarchy'              => $hierarchyRecords,
            'tile_url_template'      => $this->mapClient->getTileUrlTemplate(),
            'tile_dark_url_template' => $this->mapClient->getDarkTileUrlTemplate(),
            'api_base_url'           => $this->mapClient->getApiUrl(),
        ]);

        return $this->htmlResponse(200, $html);
    }

    /**
     * Handles /htmx/maps/batch-modal.
     */
    public function batchModal(
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        $baseAuthError = $this->checkBaseMapsAccess($ctx);
        if ($baseAuthError !== null) {
            return $baseAuthError;
        }
        /** @var PermissionContext $ctx */
        $validation = $this->validationService->validateRequest($request, MapBatchModalRequestDto::class);
        if (!$validation->isValid()) {
            return $this->htmlResponse(422, '<div class="alert alert-danger mb-0">Invalid batch map request.</div>');
        }
        /** @var MapBatchModalRequestDto $dto */
        $dto = $validation->getDto();

        return $this->isModuleAuthorized($ctx, $dto->module)
            ? $this->renderBatchModalResponse($dto->module, $dto->parseIds(), $ctx)
            : $this->forbiddenResponse();
    }

    /** @param list<int> $ids */
    private function renderBatchModalResponse(string $module, array $ids, PermissionContext $ctx): ResponseInterface
    {
        $records = $this->modalService->fetchBatchRecords($module, $ids, $ctx, $this->guard);
        $maptiler = $this->loadBalancer?->getProvider('maptiler');
        $html = $this->twig->render('modules/map/partials/batch_modal.twig', [
            'module'                 => $module,
            'records'                => $records,
            'tile_url_template'      => $this->mapClient->getTileUrlTemplate(),
            'tile_dark_url_template' => $this->mapClient->getDarkTileUrlTemplate(),
            'tile_maptiler_url'      => $maptiler?->getTileUrlTemplate(false) ?? '',
            'tile_dark_maptiler_url' => $maptiler?->getTileUrlTemplate(true) ?? '',
            'api_base_url'           => $this->mapClient->getApiUrl(),
        ]);

        return $this->htmlResponse(200, $html);
    }

    private function checkBaseMapsAccess(?PermissionContext $ctx): ?ResponseInterface
    {
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->htmlResponse(401, '<div class="alert alert-warning mb-0">Authentication required.</div>');
        }

        return ($this->guard === null || !$this->guard->canView($ctx, 'maps', 'maps'))
            ? $this->forbiddenResponse()
            : null;
    }

    private function checkAuthorization(?PermissionContext $ctx, string $module): ?ResponseInterface
    {
        $baseError = $this->checkBaseMapsAccess($ctx);
        if ($baseError !== null) {
            return $baseError;
        }
        /** @var PermissionContext $ctx */
        return !$this->isModuleAuthorized($ctx, $module) ? $this->forbiddenResponse() : null;
    }

    private function isModuleAuthorized(PermissionContext $ctx, string $module): bool
    {
        if ($this->guard === null) {
            return false;
        }
        if ($module === 'logs_auth') {
            return $ctx->actorTierId === AppTier::panel()->tierId()
                && $this->guard->canView($ctx, 'logs_auth', 'logs_auth');
        }

        return MapAccessGuardHelper::canViewModule($this->guard, $ctx, $module);
    }

    private function resolveContext(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ?PermissionContext {
        $attr = $request !== null
            ? ($request->getAttribute(PermissionContext::class) ?? $request->getAttribute('permission_context'))
            : null;
        $explicit = $context ?? ($attr instanceof PermissionContext ? $attr : null);
        if ($explicit !== null) {
            return $explicit;
        }
        if ($this->contextFactory !== null && $request !== null) {
            return $this->contextFactory->createFromRequest($request);
        }

        return $this->createFallbackContext($request);
    }

    private function createFallbackContext(?ServerRequestInterface $request): ?PermissionContext
    {
        $session = SecurityAndTemplateConfigurator::getActiveSession();
        if ($session !== null) {
            $req = $request ?? new ServerRequest('GET', '/htmx/maps');

            return MapAccessGuardHelper::createContextFromStorage($req, $session, $this->authStorage);
        }
        if ($request !== null && is_array($request->getAttribute('user'))) {
            return MapAccessGuardHelper::createContextFromStorage($request, null, $this->authStorage);
        }

        return null;
    }

    private function forbiddenResponse(): ResponseInterface
    {
        return $this->htmlResponse(403, '<div class="alert alert-danger mb-0">Access denied.</div>');
    }

    private function htmlResponse(int $status, string $html): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
    }
}
