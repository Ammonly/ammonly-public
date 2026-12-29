<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Settings\Application\Dto\UpdateSettingDto;
use App\Core\Settings\Application\Service\SettingsApiFacadeService;
use App\Core\Settings\Application\Service\SettingsCatalogApplicationService;
use App\Core\Settings\Domain\Contract\SettingsSourceProviderInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for Global System Settings & Category Configuration View.
 *
 * Exposes /api/v1/settings, /api/v1/settings/catalog, and /api/v1/settings/{key} endpoints.
 * Holds zero persistence or SQL service dependencies inside Presentation.
 *
 * @package App\Core\Settings\Presentation\Api
 */
final readonly class SettingsApiController implements SettingsSourceProviderInterface
{
    use ApiResponseTrait;

    private const string CAP_SETTINGS_SYS = 'system.settings';
    private const string CAP_SETTINGS_MOD = 'settings_parameters';
    private const string MSG_VIEW_ACCESS_DENIED = 'Access denied: insufficient permissions to view settings.';
    private const string MSG_EDIT_ACCESS_DENIED = 'Access denied: insufficient permissions to edit settings.';

    private RequestValidationService $validationService;
    private SettingsApiFacadeService $facadeService;

    /**
     * @param SettingsApiFacadeService|object $repository        Settings facade or compatible backing source.
     * @param object|null                     $catalogRepository Optional catalog backing source.
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $repository,
        ?string $tablePrefix = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?object $catalogRepository = null,
        ?SettingsCatalogApplicationService $catalogService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->facadeService = SettingsApiFacadeService::fromSource(
            $repository,
            $tablePrefix,
            $catalogRepository,
            $catalogService
        );
    }

    /**
     * Handles GET /api/v1/settings flat key-value list request with fail-close CBAC and secret masking.
     */
    public function list(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canViewSettings($ctx, $guard)) {
            return $this->forbiddenResponse(self::MSG_VIEW_ACCESS_DENIED);
        }

        $masked = $this->facadeService->listMaskedSettings();

        return $this->buildJsonResponse($this->responseFactory, [
            'success' => true,
            'status'  => true,
            'data'    => $masked['data'],
            'meta'    => $masked['meta'],
        ]);
    }

    /**
     * Handles GET /api/v1/settings/catalog rich category-grouped configuration request.
     */
    public function catalog(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canViewSettings($ctx, $guard)) {
            return $this->forbiddenResponse(self::MSG_VIEW_ACCESS_DENIED);
        }

        $rawTier = SystemLevelResolver::extractRequestTier($request);
        try {
            $canEdit = $this->canEditSettings($ctx, $guard);
            $payload = $this->facadeService->buildTierCatalog($rawTier, $canEdit, $ctx);
            $response = $this->buildJsonResponse($this->responseFactory, $payload);
        } catch (PermissionDeniedException) {
            $response = $this->forbiddenResponse(self::MSG_VIEW_ACCESS_DENIED);
        } catch (Exception $e) {
            error_log('[SettingsApiController] Failed to load settings catalog: ' . $e->getMessage());
            $response = $this->buildJsonResponse($this->responseFactory, [
                'status'  => false,
                'success' => false,
                'message' => 'Failed to load settings catalog.',
            ], 500);
        }

        return $response;
    }

    /**
     * Handles GET /api/v1/settings/{key} request with fail-close CBAC and secret masking.
     */
    public function get(
        string $key,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canViewSettings($ctx, $guard)) {
            return $this->forbiddenResponse(self::MSG_VIEW_ACCESS_DENIED);
        }

        $entry = $this->facadeService->findMaskedSetting($key);
        if ($entry === null) {
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => false,
                'status'  => false,
                'message' => sprintf("Setting '%s' not found.", $key),
            ], 404);
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'success'   => true,
            'status'    => true,
            'key'       => $entry['key'],
            'value'     => $entry['value'],
            'is_secret' => $entry['is_secret'],
            'has_value' => $entry['has_value'],
        ]);
    }

    /**
     * Handles PUT /api/v1/settings/{key} validated parameter update request.
     */
    public function update(
        ServerRequestInterface $request,
        string $key,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canEditSettings($ctx, $guard)) {
            return $this->forbiddenResponse(self::MSG_EDIT_ACCESS_DENIED);
        }

        $valResult = $this->validationService->validateRequest($request, UpdateSettingDto::class);
        if (!$valResult->isValid) {
            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => false,
                'success' => false,
                'message' => $valResult->getFirstError() ?? 'Validation failed.',
                'errors'  => $valResult->errors,
            ], 422);
        }

        /** @var UpdateSettingDto $dto */
        $dto = $valResult->dto ?? new UpdateSettingDto('');

        return $this->executeCatalogUpdate($request, $key, $dto, $ctx);
    }

    /**
     * Fetches raw setting value for internal source consumers.
     */
    public function getSettingFromDb(string $key): ?string
    {
        if ($key === '') {
            return null;
        }

        return $this->facadeService->getRawSetting($key);
    }

    private function executeCatalogUpdate(
        ServerRequestInterface $request,
        string $key,
        UpdateSettingDto $dto,
        PermissionContext $ctx,
    ): ResponseInterface {
        $rawTier = $dto->tier ?? SystemLevelResolver::extractRequestTier($request);

        try {
            $res = $this->facadeService->updateTierSetting($key, $dto->normalizedRawValue(), $rawTier, $ctx);

            return $this->buildJsonResponse($this->responseFactory, $res['body'], $res['http_status']);
        } catch (PermissionDeniedException) {
            return $this->forbiddenResponse(self::MSG_EDIT_ACCESS_DENIED);
        } catch (Exception $e) {
            error_log('[SettingsApiController] Failed to update setting: ' . $e->getMessage());

            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => false,
                'success' => false,
                'message' => 'Failed to update setting.',
            ], 500);
        }
    }

    private function resolveContext(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        $attr = $request?->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return ($this->contextFactory !== null && $request !== null)
            ? $this->contextFactory->createFromRequest($request)
            : null;
    }

    private function canViewSettings(PermissionContext $ctx, ?PermissionGuard $override = null): bool
    {
        $guard = $override ?? $this->permissionGuard;
        if ($guard === null || !$ctx->isAuthenticated()) {
            return false;
        }

        return $guard->canView($ctx, self::CAP_SETTINGS_SYS, 'system')
            || $guard->canView($ctx, self::CAP_SETTINGS_MOD, AppTier::panel()->value)
            || $guard->canAction($ctx, self::CAP_SETTINGS_SYS)
            || $guard->canTool($ctx, self::CAP_SETTINGS_SYS);
    }

    private function canEditSettings(PermissionContext $ctx, ?PermissionGuard $override = null): bool
    {
        $guard = $override ?? $this->permissionGuard;
        if ($guard === null || !$ctx->isAuthenticated()) {
            return false;
        }

        return $guard->canAction($ctx, 'edit', self::CAP_SETTINGS_SYS)
            || $guard->canAction($ctx, 'edit', self::CAP_SETTINGS_MOD)
            || $guard->canAction($ctx, self::CAP_SETTINGS_SYS)
            || $guard->canTool($ctx, self::CAP_SETTINGS_SYS);
    }

    private function forbiddenResponse(string $message): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => false,
            'success' => false,
            'message' => $message,
        ], 403);
    }
}
