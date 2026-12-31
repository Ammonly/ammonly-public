<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Application\DTO\ResetModuleUserViewOverridesRequestDto;
use App\Core\RecordView\Application\DTO\SaveModuleViewDefaultsRequestDto;
use App\Core\RecordView\Application\Service\ModuleViewDefaultsManagementService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Control-Plane REST API controller serving authoritative module-level default view configuration endpoints:
 * - `GET /api/v1/system/modules/{tier}/{module}/view-defaults`
 * - `PUT /api/v1/system/modules/{tier}/{module}/view-defaults`
 * - `DELETE /api/v1/system/modules/{tier}/{module}/user-view-overrides`
 *
 * @package App\Core\RecordView\Presentation\Api
 */
final readonly class ModuleViewDefaultsApiController
{
    use ApiResponseTrait;

    private const string ERR_AUTH_REQUIRED = 'Authentication required.';

    private RequestValidationService $validationService;

    public function __construct(
        private ModuleViewDefaultsManagementService $service,
        private ResponseFactoryInterface $factory,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    public function actionGet(
        ServerRequestInterface $request,
        string $tier,
        string $module,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null) {
            return $this->jsonError($this->factory, self::ERR_AUTH_REQUIRED, 401);
        }
        $result = $this->service->getViewDefaults($tier, $module, $ctx);

        return $result['status'] === 200
            ? $this->jsonSuccess($this->factory, $result['data'] ?? [])
            : $this->jsonError(
                $this->factory,
                (string) ($result['message'] ?? 'Request failed.'),
                (int) $result['status']
            );
    }

    public function actionSave(
        ServerRequestInterface $request,
        string $tier,
        string $module,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null) {
            return $this->jsonError($this->factory, self::ERR_AUTH_REQUIRED, 401);
        }
        $val = $this->validationService->validateRequest($request, SaveModuleViewDefaultsRequestDto::class);
        $dto = $val->getDto();
        if (!$val->isValid() || !$dto instanceof SaveModuleViewDefaultsRequestDto) {
            return $this->jsonError(
                $this->factory,
                $val->getFirstError() ?? 'Invalid module view defaults payload.',
                422,
                $val->getErrors()
            );
        }
        $result = $this->service->saveViewDefaults($tier, $module, $dto, $ctx);

        return $result['status'] === 200
            ? $this->jsonSuccess($this->factory, $result['data'] ?? [])
            : $this->jsonError(
                $this->factory,
                (string) ($result['message'] ?? 'Failed to save module view defaults.'),
                (int) $result['status']
            );
    }

    public function actionResetUserOverrides(
        ServerRequestInterface $request,
        string $tier,
        string $module,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null) {
            return $this->jsonError($this->factory, self::ERR_AUTH_REQUIRED, 401);
        }
        $val = $this->validationService->validateRequest(
            $request,
            ResetModuleUserViewOverridesRequestDto::class
        );
        $dto = $val->getDto();
        if (!$val->isValid() || !$dto instanceof ResetModuleUserViewOverridesRequestDto) {
            return $this->jsonError(
                $this->factory,
                $val->getFirstError() ?? 'Invalid reset user view overrides parameters.',
                422,
                $val->getErrors()
            );
        }
        $result = $this->service->resetUserViewOverrides($tier, $module, $dto, $ctx);

        return $result['status'] === 200
            ? $this->jsonSuccess($this->factory, $result['data'] ?? [])
            : $this->jsonError(
                $this->factory,
                (string) ($result['message'] ?? 'Failed to reset user view overrides.'),
                (int) $result['status']
            );
    }

    private function resolveContext(
        ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        $attr = $request->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : null;
    }
}
