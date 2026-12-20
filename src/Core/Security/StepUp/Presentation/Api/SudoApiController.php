<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\SecurityAuditLoggerInterface;
use App\Core\Audit\Domain\Model\SecurityEventSeverity;
use App\Core\Audit\Domain\Model\SecurityEventType;
use App\Core\Security\Http\WebRouteRateLimiter;
use App\Core\Security\StepUp\DTO\SudoVerifyRequestDto;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Sudo Mode REST API Controller.
 *
 * Provides endpoints for verifying Step-Up authentication (password or MFA/TOTP),
 * checking active elevation status, and immediately dropping elevated privileges.
 *
 * @package App\Core\Security\StepUp\Presentation\Api
 */
final readonly class SudoApiController
{
    use ApiResponseTrait;

    private const string ERROR_UNAUTHORIZED = 'Unauthorized access: user identity could not be verified.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ReAuthenticationServiceInterface $reAuthService,
        private CurrentUser $currentUser,
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?SecurityAuditLoggerInterface $auditLogger = null,
    ) {
    }

    /**
     * Verifies step-up credentials (password or MFA code) to elevate sudo mode.
     */
    public function verify(ServerRequestInterface $request): ResponseInterface
    {
        $throttled = WebRouteRateLimiter::checkOrReject(
            $request,
            $this->responseFactory,
            'api_sudo_verify',
            5,
            60,
            true
        );
        $auth = $throttled ?? $this->resolveSessionAndUser($request);
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        [$session, $userId] = $auth;

        $userThrottled = WebRouteRateLimiter::checkKeyOrReject(
            $this->responseFactory,
            'api_sudo_verify_user',
            (string) $userId,
            5,
            60,
            true
        );
        if ($userThrottled !== null) {
            return $userThrottled;
        }

        return $this->validateAndElevate($request, $userId, $session);
    }

    private function validateAndElevate(
        ServerRequestInterface $request,
        int $userId,
        SessionInterface $session
    ): ResponseInterface {
        $validation = $this->validationService->validateRequest($request, SudoVerifyRequestDto::class);
        if (!$validation->isValid) {
            return $this->jsonError($this->responseFactory, 'Invalid step-up verification payload.', 422);
        }
        /** @var SudoVerifyRequestDto $dto */
        $dto = $validation->dto;
        $password = $dto->password;
        $mfaCode = $dto->resolvedMfaCode();

        return (($password === null || trim($password) === '') && $mfaCode === null)
            ? $this->jsonError($this->responseFactory, 'Provide a valid password or MFA verification code.', 422)
            : $this->executeElevation($request, $userId, $session, $password, $mfaCode);
    }

    /**
     * @return array{0: SessionInterface, 1: int}|ResponseInterface
     */
    private function resolveSessionAndUser(ServerRequestInterface $request): array|ResponseInterface
    {
        $session = $this->resolveSession($request);
        if ($session === null) {
            return $this->jsonError($this->responseFactory, 'Session unavailable.', 400);
        }

        $userId = $this->resolveCurrentUserId($request, $session);
        if ($userId === null) {
            return $this->jsonError($this->responseFactory, self::ERROR_UNAUTHORIZED, 401);
        }

        return [$session, $userId];
    }

    private function executeElevation(
        ServerRequestInterface $request,
        int $userId,
        SessionInterface $session,
        ?string $password,
        ?string $mfaCode
    ): ResponseInterface {
        $hasMfaCode = $mfaCode !== null && trim($mfaCode) !== '';
        $factor = $hasMfaCode ? 'mfa' : 'password';
        $candPassword = $hasMfaCode ? null : $password;
        $candMfa = $hasMfaCode ? $mfaCode : null;
        $elevated = $this->reAuthService instanceof ReAuthenticationService
            ? $this->reAuthService->verifyStepUpForRequest($userId, $session, $request, $candPassword, $candMfa)
            : $this->reAuthService->verifyStepUp($userId, $session, $candPassword, $candMfa);
        if (!$elevated) {
            $this->auditLogger?->log(
                SecurityEventType::AUTH_FAILURE,
                SecurityEventSeverity::MEDIUM,
                'sudo.elevation_failed',
                ['factor' => $factor],
                $request,
                $userId
            );
            return $this->jsonError($this->responseFactory, 'Invalid password or MFA verification code.', 403);
        }

        $this->auditLogger?->log(
            SecurityEventType::AUTH_SUCCESS,
            SecurityEventSeverity::LOW,
            'sudo.elevation_succeeded',
            ['factor' => $factor],
            $request,
            $userId
        );
        $remaining = $this->reAuthService->getRemainingFreshSeconds($session);

        return $this->buildJsonResponse($this->responseFactory, [
            'status'            => true,
            'success'           => true,
            'elevated'          => true,
            'remaining_seconds' => $remaining,
            'message'           => 'Step-up authentication confirmed successfully.',
        ]);
    }

    /**
     * Checks whether active session currently has elevated sudo privileges.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @return ResponseInterface PSR-7 response.
     */
    public function status(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->resolveSession($request);
        if ($this->resolveCurrentUserId($request, $session) === null) {
            return $this->jsonError($this->responseFactory, self::ERROR_UNAUTHORIZED, 401);
        }
        if ($session === null) {
            return $this->buildJsonResponse($this->responseFactory, [
                'status'            => true,
                'success'           => true,
                'elevated'          => false,
                'remaining_seconds' => 0,
            ]);
        }

        $elevated = $this->reAuthService->hasFreshAuth($session);
        $remaining = $this->reAuthService->getRemainingFreshSeconds($session);

        return $this->buildJsonResponse($this->responseFactory, [
            'status'            => true,
            'success'           => true,
            'elevated'          => $elevated,
            'remaining_seconds' => $remaining,
        ]);
    }

    /**
     * Drops elevated sudo privileges immediately.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @return ResponseInterface PSR-7 response.
     */
    public function drop(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->resolveSession($request);
        if ($this->resolveCurrentUserId($request, $session) === null) {
            return $this->jsonError($this->responseFactory, self::ERROR_UNAUTHORIZED, 401);
        }
        if ($session !== null) {
            $this->reAuthService->dropFreshAuth($session);
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'status'            => true,
            'success'           => true,
            'elevated'          => false,
            'remaining_seconds' => 0,
            'message'           => 'Elevated sudo privileges dropped successfully.',
        ]);
    }

    /**
     * Resolves session instance from DI or request attributes.
     */
    private function resolveSession(ServerRequestInterface $request): ?SessionInterface
    {
        if ($this->session !== null) {
            return $this->session;
        }

        $attrSession = $request->getAttribute('session');
        if ($attrSession instanceof SessionInterface) {
            return $attrSession;
        }

        return null;
    }

    /**
     * Resolves authenticated user ID from CurrentUser, session, or request attributes.
     */
    private function resolveCurrentUserId(ServerRequestInterface $request, ?SessionInterface $session): ?int
    {
        $id = $this->resolveIdentityOrAttributeId($request);
        if ($id !== null) {
            return $id;
        }

        $user = $session?->get('user');

        return is_array($user) && !empty($user['id']) && is_numeric($user['id'])
            ? (int) $user['id']
            : null;
    }

    private function resolveIdentityOrAttributeId(ServerRequestInterface $request): ?int
    {
        if (!$this->currentUser->isGuest()) {
            $id = $this->currentUser->getIdentity()->getId();
            if ($id !== null && is_numeric($id) && (int) $id > 0) {
                return (int) $id;
            }
        }

        $attrId = $request->getAttribute('user_id');
        return is_numeric($attrId) && (int) $attrId > 0 ? (int) $attrId : null;
    }
}
