<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Preference\Application\Command\ResetUserPreferencesHandler;
use App\Core\Preference\Application\Command\SaveUserPreferenceHandler;
use App\Core\Preference\Application\DTO\BulkResetUserPreferencesRequestDto;
use App\Core\Preference\Application\DTO\ResetUserPreferencesRequestDto;
use App\Core\Preference\Application\DTO\SaveUserPreferenceRequestDto;
use App\Core\Preference\Application\DTO\UserPreferenceDTO;
use App\Core\Preference\Application\Service\UserPreferencesApiService;
use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Service\ConfigurationCascadeResolverInterface;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * REST API Controller for managing hierarchical user preferences.
 *
 * Holds zero persistence or SQL service dependencies inside Presentation.
 *
 * @package App\Core\Preference\Presentation\Api
 */
final readonly class UserPreferencesApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHORIZED = 'Unauthorized.';
    private const string ERR_VALIDATION = 'Validation failed.';
    private const string ATTR_PERMISSION_CONTEXT = 'permission_context';

    private UserPreferencesApiService $preferencesService;
    private RequestValidationService $validationService;

    /**
     * @param UserPreferencesApiService|object $repository Application preference service or compatible source.
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $repository,
        ?ConfigurationCascadeResolverInterface $resolver = null,
        ?SaveUserPreferenceHandler $saveHandler = null,
        ?ResetUserPreferencesHandler $resetHandler = null,
        private ?SessionInterface $session = null,
        private ?PermissionGuard $permissionGuard = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->preferencesService = UserPreferencesApiService::fromSource(
            $repository,
            $resolver,
            $saveHandler,
            $resetHandler
        );
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Handles GET /api/v1/user/preferences list request. */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveUserId($request);
        if ($userId <= 0) {
            return $this->errorJson(self::ERR_UNAUTHORIZED, 401);
        }

        $queryParams = $request->getQueryParams();
        $module = isset($queryParams['module']) ? (string) $queryParams['module'] : null;
        $device = isset($queryParams['device']) ? (string) $queryParams['device'] : null;

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true,
            'data'   => $this->preferencesService->listForUser($userId, $module, $device),
        ]);
    }

    /** Handles GET /api/v1/user/preferences/{key} resolution request. */
    public function get(ServerRequestInterface $request, string $key): ResponseInterface
    {
        $userId = $this->resolveUserId($request);
        if ($userId <= 0) {
            return $this->errorJson(self::ERR_UNAUTHORIZED, 401);
        }

        $params = $request->getQueryParams();
        $scope = new PreferenceScope(
            userId: $userId,
            deviceFingerprint: isset($params['device']) ? (string) $params['device'] : null,
            moduleName: isset($params['module']) ? (string) $params['module'] : null,
            entityType: isset($params['entity_type']) ? (string) $params['entity_type'] : null,
            entityId: isset($params['entity_id']) ? (int) $params['entity_id'] : null,
        );

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true,
            'key'    => $key,
            'value'  => $this->preferencesService->resolveScopedValue($scope, $key),
        ]);
    }

    /** Handles POST /api/v1/user/preferences save request. */
    public function save(ServerRequestInterface $request, ?PermissionContext $context = null): ResponseInterface
    {
        $actorId = $this->resolveUserId($request);
        if ($actorId <= 0) {
            return $this->errorJson(self::ERR_UNAUTHORIZED, 401);
        }

        $val = $this->validationService->validateRequest($request, SaveUserPreferenceRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof SaveUserPreferenceRequestDto) {
            return $this->validationErrorJson($val->getFirstError() ?? self::ERR_VALIDATION, $val->errors);
        }

        $target = $this->resolveAuthorizedTargetUserId($val->dto, $actorId, $request, $context);

        return $target instanceof ResponseInterface
            ? $target
            : $this->executePreferenceSave($val->dto->toUserPreferenceDto($target), $target, $actorId, $request);
    }

    /** Handles DELETE /api/v1/user/preferences reset request. */
    public function reset(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveUserId($request);
        if ($userId <= 0) {
            return $this->errorJson(self::ERR_UNAUTHORIZED, 401);
        }

        $val = $this->validationService->validateRequest($request, ResetUserPreferencesRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof ResetUserPreferencesRequestDto) {
            return $this->validationErrorJson($val->getFirstError() ?? self::ERR_VALIDATION, $val->errors);
        }

        $deletedCount = $this->preferencesService->resetScopedPreferences(
            $val->dto->toScope($userId),
            $val->dto->resolvedKey()
        );

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'message' => 'Preferences reset successfully.',
            'count'   => $deletedCount,
        ]);
    }

    /** Handles POST /api/v1/user/preferences/clear-my-cache request. */
    public function clearMyCache(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveUserId($request);
        if ($userId <= 0) {
            return $this->errorJson(self::ERR_UNAUTHORIZED, 401);
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'message' => 'Your cache and preferences have been cleared successfully.',
            'count'   => $this->preferencesService->clearAllForUser($userId),
        ]);
    }

    /** Handles POST /api/v1/user/preferences/{id}/reset request. */
    public function resetUser(
        ServerRequestInterface $request,
        int $targetUserId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $actorId = $this->resolveUserId($request);
        if ($actorId <= 0 || $targetUserId <= 0) {
            return $this->errorJson(
                $actorId <= 0 ? self::ERR_UNAUTHORIZED : 'Invalid target user ID.',
                $actorId <= 0 ? 401 : 400
            );
        }

        $ctx = $this->resolvePermissionContext($request, $context);
        if ($targetUserId !== $actorId && !$this->canManageOtherUsersPreferences($ctx)) {
            return $this->errorJson(
                'Access denied: insufficient permissions to reset preferences for another user.',
                403
            );
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'message' => 'User cache and preferences have been reset successfully.',
            'count'   => $this->preferencesService->clearAllForUser($targetUserId),
        ]);
    }

    /** Handles POST /api/v1/user/preferences/bulk-reset request. */
    public function bulkReset(ServerRequestInterface $request, ?PermissionContext $context = null): ResponseInterface
    {
        $actorId = $this->resolveUserId($request);
        if ($actorId <= 0) {
            return $this->errorJson(self::ERR_UNAUTHORIZED, 401);
        }

        $val = $this->validationService->validateRequest($request, BulkResetUserPreferencesRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof BulkResetUserPreferencesRequestDto) {
            return $this->validationErrorJson($val->getFirstError() ?? self::ERR_VALIDATION, $val->errors);
        }

        $userIds = $val->dto->resolvedUserIds();
        $ctx = $this->resolvePermissionContext($request, $context);

        return ($userIds !== [$actorId] && !$this->canManageOtherUsersPreferences($ctx))
            ? $this->errorJson('Access denied: insufficient permissions to reset preferences for other users.', 403)
            : $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'message' => 'Bulk user cache reset completed successfully.',
                'count'   => $this->preferencesService->bulkResetForUsers($userIds),
            ]);
    }

    private function resolveAuthorizedTargetUserId(
        SaveUserPreferenceRequestDto $dto,
        int $actorId,
        ServerRequestInterface $request,
        ?PermissionContext $context,
    ): int|ResponseInterface {
        $requestedId = $dto->resolvedTargetUserId();
        if ($requestedId === null) {
            return $actorId;
        }
        $ctx = $this->resolvePermissionContext($request, $context);
        if ($requestedId !== $actorId && !$this->canManageOtherUsersPreferences($ctx)) {
            return $this->errorJson(
                'Access denied: insufficient permissions to modify preferences for another user.',
                403
            );
        }

        return $requestedId;
    }

    private function executePreferenceSave(
        UserPreferenceDTO $dto,
        int $targetUserId,
        int $actorId,
        ServerRequestInterface $request,
    ): ResponseInterface {
        try {
            $savedData = $this->preferencesService->savePreference($dto);
            $response = $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'message' => 'Preference saved successfully.',
                'data'    => $savedData,
            ]);

            return $targetUserId === $actorId
                ? $this->syncUiPreferenceState($response, $dto, $actorId, $request)
                : $response;
        } catch (Exception $e) {
            return $this->errorJson(DatabaseErrorSanitizer::sanitizeMessage($e), 422);
        }
    }

    private function syncUiPreferenceState(
        ResponseInterface $response,
        UserPreferenceDTO $dto,
        int $actorId,
        ServerRequestInterface $request,
    ): ResponseInterface {
        if (!is_string($dto->value)) {
            return $response;
        }
        $tier = UiPreferencesContract::resolveTier($request, $this->session);
        if ($dto->key === 'record_view' && $dto->moduleName !== null && $dto->moduleName !== '') {
            $prefix = TierRegistry::descriptor($tier)->prefix ?? AppTier::fromProfile($tier)->prefix();
            $sKey = sprintf('record_view_pref.%s.%d.%s', $prefix, $actorId, strtolower(trim($dto->moduleName)));
            if ($this->session !== null && $this->session->isActive()) {
                $this->session->set($sKey, strtolower(trim($dto->value)));
            }

            return $response;
        }

        $sessionKey = match ($dto->key) {
            'ui_theme', 'theme' => UiPreferencesContract::SESSION_THEME,
            'theme_mode'        => UiPreferencesContract::SESSION_THEME_MODE,
            'ui_mode', 'device' => UiPreferencesContract::SESSION_DEVICE,
            'font_size'         => UiPreferencesContract::SESSION_FONT_SIZE,
            'locale'            => UiPreferencesContract::SESSION_LOCALE,
            default             => null,
        };
        if ($sessionKey !== null && $this->session !== null && $this->session->isActive()) {
            $this->session->set($sessionKey, $dto->value);
        }

        return $sessionKey === null ? $response : $response->withHeader(
            'Set-Cookie',
            UiPreferencesContract::buildSetCookieHeader(
                $dto->key,
                $dto->value,
                ClientIpResolver::isHttps($request),
                tier: $tier
            ),
        );
    }

    private function resolvePermissionContext(
        ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        $attrCtx = $request->getAttribute(self::ATTR_PERMISSION_CONTEXT);

        return $attrCtx instanceof PermissionContext ? $attrCtx : null;
    }

    private function canManageOtherUsersPreferences(?PermissionContext $context): bool
    {
        if ($this->permissionGuard === null || $context === null || !$context->isAuthenticated()) {
            return false;
        }

        return $this->permissionGuard->canAction($context, 'edit', 'system_users')
            || $this->permissionGuard->canAction($context, 'edit', 'users')
            || $this->permissionGuard->canTool($context, 'system_settings');
    }

    private function resolveUserId(ServerRequestInterface $request): int
    {
        $attrId = $request->getAttribute('user_id') ?? $request->getAttribute('actor_user_id');
        if (is_numeric($attrId) && (int) $attrId > 0) {
            return (int) $attrId;
        }
        if ($this->session !== null && $this->session->has('user_id')) {
            return (int) $this->session->get('user_id');
        }

        return 0;
    }

    private function errorJson(string $message, int $status): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => false,
            'message' => $message,
        ], $status);
    }

    /** @param array<string, array<int, string>> $errors */
    private function validationErrorJson(string $message, array $errors): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => false,
            'message' => $message,
            'errors'  => $errors,
        ], 422);
    }
}
