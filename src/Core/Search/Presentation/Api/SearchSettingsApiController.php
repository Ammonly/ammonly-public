<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Search\Application\Service\GlobalSearchServiceInterface;
use App\Core\Search\Domain\Model\SearchSettings;
use JsonException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use App\Core\Search\Application\Dto\SaveSearchSettingsDto;
use App\Shared\Infrastructure\Validation\RequestValidationService;

/**
 * Search Settings REST API Controller.
 *
 * Manages user-specific search configuration (modules, fields, modes).
 *
 * @package App\Core\Search\Presentation\Api
 */
final readonly class SearchSettingsApiController
{
    private RequestValidationService $validationService;

    /**
     * SearchSettingsApiController constructor.
     *
     * @param GlobalSearchServiceInterface  $searchService     Search application service.
     * @param PermissionContextFactory      $contextFactory    Security context factory.
     * @param ResponseFactoryInterface      $factory           PSR-7 response factory.
     * @param RequestValidationService|null $validationService Optional request validation service.
     * @param PermissionGuard|null          $permissionGuard   Optional permission guard.
     */
    public function __construct(
        private GlobalSearchServiceInterface $searchService,
        private PermissionContextFactory     $contextFactory,
        private ResponseFactoryInterface     $factory,
        ?RequestValidationService            $validationService = null,
        private ?PermissionGuard             $permissionGuard = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Returns current user search settings and list of configurable modules with fields.
     *
     * @param ServerRequestInterface $request HTTP server request.
     * @param PermissionContext|null $context Optional security context.
     * @return ResponseInterface JSON API response.
     */
    public function getSettings(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if (!$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => 'Authentication required.'], 401);
        }

        $settings = $this->searchService->getSearchSettings($ctx->actorUserId);
        $modules = $this->searchService->getSearchableModules($ctx);

        return $this->jsonResponse([
            'success' => true,
            'data'    => [
                'settings' => $settings->jsonSerialize(),
                'modules'  => $modules,
            ],
        ]);
    }

    /**
     * Saves updated search settings for current user.
     *
     * @param ServerRequestInterface $request HTTP server request.
     * @param PermissionContext|null $context Optional security context.
     * @return ResponseInterface JSON API response.
     */
    public function saveSettings(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        $deniedResponse = $this->authorizeSaveSettings($ctx);
        if ($deniedResponse !== null) {
            return $deniedResponse;
        }

        $valResult = $this->validationService->validateRequest($request, SaveSearchSettingsDto::class);
        if (!$valResult->isValid) {
            return $this->jsonResponse(['success' => false, 'error' => $valResult->getFirstError()], 422);
        }

        /** @var SaveSearchSettingsDto $dto */
        $dto = $valResult->dto ?? new SaveSearchSettingsDto();
        $settings = SearchSettings::fromArray($dto->toArray());
        $this->searchService->saveSearchSettings($ctx->actorUserId, $settings);

        return $this->jsonResponse([
            'success' => true,
            'message' => 'Search settings have been saved successfully.',
            'data'    => $settings->jsonSerialize(),
        ]);
    }

    private function authorizeSaveSettings(PermissionContext $ctx): ?ResponseInterface
    {
        if (!$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => 'Authentication required.'], 401);
        }
        if (!$this->canManageSearchSettings($ctx)) {
            return $this->jsonResponse(['success' => false, 'error' => 'Access denied.'], 403);
        }

        return null;
    }

    private function canManageSearchSettings(PermissionContext $ctx): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canAction($ctx, 'edit', 'search_settings')
            || $this->permissionGuard->canTool($ctx, 'system_settings');
    }

    private function resolveContext(
        ServerRequestInterface $request,
        ?PermissionContext $context,
    ): PermissionContext {
        if ($context !== null) {
            return $context;
        }
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory->createFromRequest($request);
    }

    /**
     * Builds standard JSON response.
     *
     * @param array<string, mixed> $payload Response data.
     * @param int                  $status  HTTP status code.
     * @return ResponseInterface Formatted PSR-7 response.
     */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        $response = $this->factory->createResponse($status);
        try {
            $response->getBody()->write((string) json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            $response->getBody()->write('{"success":false,"error":"JSON encoding error"}');
        }

        return $response->withHeader('Content-Type', 'application/json; charset=UTF-8');
    }
}
