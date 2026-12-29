<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Modules\Workspace\Start\Users\Application\DTO\ChangePasswordRequestDto;
use App\Modules\Workspace\Start\Users\Application\DTO\UpdateAvatarRequestDto;
use App\Modules\Workspace\Start\Users\Application\DTO\UpdatePinnedMenuRequestDto;
use App\Modules\Workspace\Start\Users\Application\Service\ImpersonationSessionManager;
use App\Modules\Workspace\Start\Users\Application\Service\UserProfileService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * REST API Controller for User Profile Management.
 *
 * Enforces centralized DTO validation, blocks password changes during impersonation,
 * and refreshes session `password_fingerprint` when `keep_current_session` is enabled.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Api
 */
final readonly class UserProfileApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validationService;

    public function __construct(
        private UserProfileService $profileService,
        private SessionInterface $session,
        private CurrentUser $currentUser,
        private Psr17Factory $psr17Factory,
        ?RequestValidationService $validationService = null
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Returns profile data for currently authenticated user.
     */
    public function getProfile(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthUserId($request);
        if ($userId <= 0) {
            return $this->jsonResponse($this->psr17Factory, ['error' => 'Unauthorized'], 401);
        }

        try {
            $profile = $this->profileService->getProfile($userId);

            return $this->jsonResponse($this->psr17Factory, ['data' => $profile], 200);
        } catch (Exception $e) {
            $safeErr = DatabaseErrorSanitizer::sanitizeMessage($e, 'Profile not found.');

            return $this->jsonResponse($this->psr17Factory, ['error' => $safeErr], 404);
        }
    }

    /**
     * Changes password for currently authenticated user (forbidden while impersonating).
     */
    public function changePassword(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthUserId($request);
        if ($userId <= 0 || $this->isImpersonating()) {
            return $userId <= 0
                ? $this->jsonResponse($this->psr17Factory, ['error' => 'Unauthorized'], 401)
                : $this->jsonResponse(
                    $this->psr17Factory,
                    ['error' => 'Password cannot be changed while impersonating another user.'],
                    403
                );
        }

        $validation = $this->validationService->validateRequest($request, ChangePasswordRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof ChangePasswordRequestDto) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['error' => $validation->getFirstError() ?? 'All password fields are required.'],
                422
            );
        }

        $dto = $validation->dto;
        $currentToken = $this->resolveCurrentSessionToken($dto->keepCurrentSession);
        $clientIp = \App\Core\Security\Http\ClientIpResolver::fromEnvironment()->resolve($request);
        $result = $this->profileService->changePassword(
            $userId,
            $dto->currentPassword,
            $dto->newPassword,
            $dto->confirmPassword,
            $currentToken,
            ['ip' => $clientIp, 'ua' => $request->getHeaderLine('User-Agent')]
        );

        if ($result['success'] && $dto->keepCurrentSession && isset($result['password_fingerprint'])) {
            $this->session->set('password_fingerprint', $result['password_fingerprint']);
        }

        $status = match (true) {
            $result['success']         => 200,
            !empty($result['locked'])  => 423,
            default                    => 400,
        };
        $body = $result['success'] ? ['message' => $result['message']] : ['error' => $result['message']];

        return $this->jsonResponse($this->psr17Factory, $body, $status);
    }

    /**
     * Updates profile avatar for currently authenticated user.
     */
    public function updateAvatar(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthUserId($request);
        if ($userId <= 0) {
            return $this->jsonResponse($this->psr17Factory, ['error' => 'Unauthorized'], 401);
        }

        $validation = $this->validationService->validateRequest($request, UpdateAvatarRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof UpdateAvatarRequestDto) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['error' => $validation->getFirstError() ?? 'Avatar URL is required.'],
                422
            );
        }

        $avatarUrl = $validation->dto->avatarUrl;
        $result = $this->profileService->updateAvatar($userId, $avatarUrl);
        $status = $result['success'] ? 200 : 400;
        $body = $result['success']
            ? ['message' => $result['message'], 'avatar_url' => $avatarUrl]
            : ['error' => $result['message']];

        return $this->jsonResponse($this->psr17Factory, $body, $status);
    }

    /**
     * Updates preference for hiding pinned menu for currently authenticated user.
     */
    public function updatePinnedMenu(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthUserId($request);
        if ($userId <= 0) {
            return $this->jsonResponse($this->psr17Factory, ['error' => 'Unauthorized'], 401);
        }

        $validation = $this->validationService->validateRequest($request, UpdatePinnedMenuRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof UpdatePinnedMenuRequestDto) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['error' => $validation->getFirstError() ?? 'Invalid pinned menu payload.'],
                422
            );
        }

        $hide = $validation->dto->hidePinnedMenu;
        $result = $this->profileService->updateHidePinnedMenu($userId, $hide);
        $status = $result['success'] ? 200 : 400;
        $body = $result['success']
            ? ['message' => $result['message'], 'hide_pinned_menu' => $hide]
            : ['error' => $result['message']];

        return $this->jsonResponse($this->psr17Factory, $body, $status);
    }

    private function isImpersonating(): bool
    {
        return $this->session->has(ImpersonationSessionManager::SESSION_IMPERSONATOR)
            || $this->session->get(ImpersonationSessionManager::SESSION_IMPERSONATOR) !== null;
    }

    private function resolveCurrentSessionToken(bool $keepCurrent): ?string
    {
        if (!$keepCurrent) {
            return null;
        }

        $sessId = (string) $this->session->getId();
        if ($sessId === '' && session_status() === PHP_SESSION_ACTIVE) {
            $sessId = session_id();
        }

        return $sessId !== '' ? $sessId : null;
    }

    private function resolveAuthUserId(ServerRequestInterface $request): int
    {
        return $this->resolveCurrentUserId($request, $this->session, $this->currentUser);
    }
}
