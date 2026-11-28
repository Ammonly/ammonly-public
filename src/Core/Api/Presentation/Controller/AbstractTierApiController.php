<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Controller;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiFieldProjectionGuard;
use App\Core\Api\Domain\Model\ActorCompiledManifest;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Shared\Infrastructure\Validation\ValidationResult;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Abstract Base Controller for 3-Plane REST API v1 Endpoints.
 *
 * Centralizes standardized JSON envelopes, Yii3 DTO hydration (`RequestValidationService`),
 * 4-pillar CBAC capability gates (`PermissionGuard`), and field-level read projection
 * (`ApiFieldProjectionGuard`) so concrete controllers never duplicate boilerplate.
 *
 * @package App\Core\Api\Presentation\Controller
 */
abstract readonly class AbstractTierApiController
{
    use ApiResponseTrait;

    public function __construct(
        protected ResponseFactoryInterface $responseFactory,
        protected ?PermissionGuard $permissionGuard = null,
        protected RequestValidationService $validationService = new RequestValidationService(),
        protected ApiFieldProjectionGuard $projectionGuard = new ApiFieldProjectionGuard(),
    ) {
    }

    /**
     * Hydrates and validates a typed DTO strictly from `$request->getParsedBody()`.
     *
     * @template T of object
     * @param class-string<T> $dtoClass
     */
    protected function validateDto(ServerRequestInterface $request, string $dtoClass): ValidationResult
    {
        return $this->validationService->validateRequest($request, $dtoClass);
    }

    /**
     * Returns a `403` JSON error response when actor lacks `canView` on `$module`, or `null` when permitted.
     */
    protected function guardView(PermissionContext $context, string $module): ?ResponseInterface
    {
        if ($this->permissionGuard !== null && $this->permissionGuard->canView($context, $module, $module)) {
            return null;
        }

        return $this->jsonError(
            $this->responseFactory,
            sprintf('Forbidden: Missing view capability for module [%s].', $module),
            403
        );
    }

    /**
     * Returns a `403` JSON error response when actor lacks `canAction` on `$module`, or `null` when permitted.
     */
    protected function guardAction(
        PermissionContext $context,
        string $action,
        ?string $module = null,
    ): ?ResponseInterface {
        if ($this->permissionGuard !== null && $this->permissionGuard->canAction($context, $action, $module)) {
            return null;
        }

        return $this->jsonError(
            $this->responseFactory,
            sprintf('Forbidden: Missing action capability [%s].', $action),
            403
        );
    }

    /**
     * Projects a single record associative array through `ApiFieldProjectionGuard`.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    protected function projectReadableRecord(
        string $moduleName,
        array $record,
        ?ServerRequestInterface $request = null,
    ): array {
        $manifest = $request?->getAttribute('actor_compiled_manifest');
        $resolvedManifest = $manifest instanceof ActorCompiledManifest ? $manifest : null;

        return $this->projectionGuard->projectRecord($moduleName, $record, $resolvedManifest);
    }
}
