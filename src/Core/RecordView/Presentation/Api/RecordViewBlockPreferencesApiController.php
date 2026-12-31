<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Application\DTO\SaveRecordViewPreferenceRequestDto;
use App\Core\RecordView\Application\Service\RecordViewBlockCustomizationService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller exposing authorized 360° Record View block palettes and personal preferences
 * (`GET /api/v1/engine/{module}/record-views/{slug}/blocks` and
 * `PUT|DELETE /api/v1/engine/{module}/record-views/{slug}/preferences`).
 *
 * Holds zero PDO or SQL repository dependencies inside Presentation.
 *
 * @package App\Core\RecordView\Presentation\Api
 */
final readonly class RecordViewBlockPreferencesApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validator;

    public function __construct(
        private RecordViewBlockCustomizationService $service,
        private ResponseFactoryInterface $responseFactory,
        ?RequestValidationService $validator = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function actionListBlocks(
        ServerRequestInterface $request,
        string $moduleName,
        string $viewSlug,
        PermissionContext $context,
    ): ResponseInterface {
        $level = SystemLevelResolver::extractRequestTier($request);
        $isModDef = ($request->getQueryParams()['scope'] ?? '') === 'module_default';
        $result = $this->service->listAuthorizedBlocks($moduleName, $viewSlug, $context, $level, $isModDef);

        return $this->buildEnvelopeResponse($result);
    }

    public function actionSavePreferences(
        ServerRequestInterface $request,
        string $moduleName,
        string $viewSlug,
        PermissionContext $context,
    ): ResponseInterface {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401)
                ->withHeader('WWW-Authenticate', 'Bearer');
        }

        $validation = $this->validator->validateRequest($request, SaveRecordViewPreferenceRequestDto::class);
        if (!$validation->isValid() || !($validation->dto instanceof SaveRecordViewPreferenceRequestDto)) {
            return $this->jsonValidation($this->responseFactory, $validation->errors);
        }

        $level = SystemLevelResolver::extractRequestTier($request);
        $result = $this->service->savePreferences($moduleName, $viewSlug, $validation->dto, $context, $level);

        return $this->buildEnvelopeResponse($result);
    }

    public function actionResetPreferences(
        ServerRequestInterface $request,
        string $moduleName,
        string $viewSlug,
        PermissionContext $context,
    ): ResponseInterface {
        $level = SystemLevelResolver::extractRequestTier($request);
        $query = $request->getQueryParams();
        $scope = is_string($query['scope'] ?? null) ? $query['scope'] : null;
        $result = $this->service->resetPreferences($moduleName, $viewSlug, $context, $level, $scope);

        return $this->buildEnvelopeResponse($result);
    }

    /**
     * @param array{status: int, data?: array<string, mixed>, message?: string} $result
     */
    private function buildEnvelopeResponse(array $result): ResponseInterface
    {
        $status = $result['status'];
        if ($status !== 200) {
            $response = $this->jsonError($this->responseFactory, $result['message'] ?? 'Request failed.', $status);

            return $status === 401 ? $response->withHeader('WWW-Authenticate', 'Bearer') : $response;
        }

        return $this->jsonSuccess($this->responseFactory, $result['data'] ?? []);
    }
}
