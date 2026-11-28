<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\Application\Dto\CreateGridTabRequestDto;
use App\Core\Grid\Widget\Application\Dto\MoveWidgetTabRequestDto;
use App\Core\Grid\Widget\Application\Dto\UpdateGridTabRequestDto;
use App\Core\Grid\Widget\Application\Service\GridTabsManagementService;
use App\Core\Grid\Widget\Application\Service\WidgetTierContextResolver;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use DomainException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller for creating, renaming, and deleting Grid/Dashboard tabs
 * and moving widget placements across tabs (`/api/v1/engine/grid-tabs/*`).
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class GridTabsApiController
{
    use ApiResponseTrait;

    private const string ERR_AUTH_REQUIRED = 'Authentication required.';
    private const string ERR_VALIDATION_FAILED = 'Validation failed.';

    private RequestValidationService $validationService;
    private WidgetTierContextResolver $tierResolver;

    public function __construct(
        private GridTabsManagementService $tabsService,
        private ResponseFactoryInterface $responseFactory,
        ?RequestValidationService $validationService = null,
        ?WidgetTierContextResolver $tierResolver = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->tierResolver = $tierResolver ?? new WidgetTierContextResolver();
    }

    public function actionCreate(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0) {
            return $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401);
        }
        $val = $this->validationService->validateRequest($request, CreateGridTabRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof CreateGridTabRequestDto) {
            return $this->jsonError($this->responseFactory, self::ERR_VALIDATION_FAILED, 422, $val->getErrors());
        }

        return $this->executeDomainAction(
            fn(): ResponseInterface => $this->jsonSuccess(
                $this->responseFactory,
                $this->tabsService->forRequest($request, $context, $this->tierResolver)->createTab($val->dto, $context),
                201
            ),
            422
        );
    }

    public function actionUpdate(
        int $tabId,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): ResponseInterface {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0) {
            return $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401);
        }
        $val = $this->validationService->validateRequest($request, UpdateGridTabRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof UpdateGridTabRequestDto) {
            return $this->jsonError($this->responseFactory, self::ERR_VALIDATION_FAILED, 422, $val->getErrors());
        }

        return $this->executeDomainAction(
            fn(): ResponseInterface => $this->jsonSuccess(
                $this->responseFactory,
                $this->tabsService
                    ->forRequest($request, $context, $this->tierResolver)
                    ->updateTab($tabId, $val->dto, $context)
            )
        );
    }

    public function actionDelete(
        int $tabId,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): ResponseInterface {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0) {
            return $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401);
        }

        return $this->executeDomainAction(function () use ($tabId, $request, $context): ResponseInterface {
            $this->tabsService->forRequest($request, $context, $this->tierResolver)->deleteTab($tabId, $context);

            return $this->jsonSuccess($this->responseFactory, ['id' => $tabId]);
        });
    }

    public function actionMoveWidgetTab(
        int $relationId,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): ResponseInterface {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0) {
            return $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401);
        }
        $val = $this->validationService->validateRequest($request, MoveWidgetTabRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof MoveWidgetTabRequestDto) {
            return $this->jsonError($this->responseFactory, self::ERR_VALIDATION_FAILED, 422, $val->getErrors());
        }

        return $this->executeDomainAction(
            fn(): ResponseInterface => $this->jsonSuccess(
                $this->responseFactory,
                $this->tabsService
                    ->forRequest($request, $context, $this->tierResolver)
                    ->moveWidgetToTab($relationId, $val->dto->tabId, $context)
            )
        );
    }

    /** @param callable(): ResponseInterface $action */
    private function executeDomainAction(callable $action, int $defaultDomainCode = 404): ResponseInterface
    {
        try {
            return $action();
        } catch (PermissionDeniedException|ModuleNotFoundException|DomainException $e) {
            $status = match (true) {
                $e instanceof PermissionDeniedException => 403,
                $e instanceof ModuleNotFoundException   => 404,
                default                                 => (int) $e->getCode() ?: $defaultDomainCode,
            };

            return $this->jsonError($this->responseFactory, $e->getMessage(), $status);
        }
    }
}
