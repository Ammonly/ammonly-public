<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Sudo Mode / Step-Up Re-Authentication Middleware.
 *
 * Enforces recent authentication freshness (re-auth via password or MFA)
 * for security-sensitive administrative operations and API endpoints.
 *
 * @package App\Core\Security\StepUp\Middleware
 */
final readonly class SudoModeMiddleware implements MiddlewareInterface
{
    private const string ERROR_MESSAGE = 'Step-up authentication required: verify password or MFA code.';

    /**
     * SudoModeMiddleware constructor.
     *
     * @param ReAuthenticationServiceInterface $reAuthService   Step-up re-authentication service.
     * @param ResponseFactoryInterface         $responseFactory PSR-17 response factory.
     * @param SessionInterface|null            $session         Optional active session instance.
     * @param CurrentUser|null                 $currentUser     Optional current user instance.
     * @param int                              $maxAgeSeconds   Custom maximum age window in seconds.
     */
    public function __construct(
        private ReAuthenticationServiceInterface $reAuthService,
        private ResponseFactoryInterface $responseFactory,
        private ?SessionInterface $session = null,
        private ?CurrentUser $currentUser = null,
        private int $maxAgeSeconds = ReAuthenticationServiceInterface::DEFAULT_FRESHNESS_WINDOW
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $session = $this->resolveSession($request);
        if ($session === null) {
            return $this->buildSudoRequiredResponse($request);
        }

        $userId = $this->resolveUserId($request);
        if ($userId === null || !$this->reAuthService->hasFreshAuth($session, $this->maxAgeSeconds)) {
            return $this->buildSudoRequiredResponse($request);
        }

        return $handler->handle($request);
    }

    /**
     * Resolves the active session from DI or request attributes.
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
    private function resolveUserId(ServerRequestInterface $request): ?int
    {
        $id = $this->resolveIdentityOrAttributeId($request);
        if ($id !== null) {
            return $id;
        }

        $session = $this->resolveSession($request);
        if ($session !== null && $session->has('user')) {
            $user = $session->get('user');
            if (is_array($user) && !empty($user['id']) && is_numeric($user['id'])) {
                return (int) $user['id'];
            }
        }

        return null;
    }

    private function resolveIdentityOrAttributeId(ServerRequestInterface $request): ?int
    {
        if ($this->currentUser !== null && !$this->currentUser->isGuest()) {
            $id = $this->currentUser->getIdentity()->getId();
            if ($id !== null && is_numeric($id) && (int) $id > 0) {
                return (int) $id;
            }
        }

        $attrId = $request->getAttribute('user_id') ?? $request->getAttribute('auth_user_id');
        if (is_numeric($attrId) && (int) $attrId > 0) {
            return (int) $attrId;
        }

        $ctx = $request->getAttribute('permission_context');
        return ($ctx instanceof \App\Core\Engine\Domain\Model\PermissionContext && $ctx->actorUserId > 0)
            ? $ctx->actorUserId
            : null;
    }

    public function getReAuthService(): ReAuthenticationServiceInterface
    {
        return $this->reAuthService;
    }

    public function resolveRequestSession(ServerRequestInterface $request): ?SessionInterface
    {
        return $this->resolveSession($request);
    }

    public function resolveRequestUserId(ServerRequestInterface $request): ?int
    {
        return $this->resolveUserId($request);
    }

    public function buildMfaDecisionResponse(ServerRequestInterface $request, bool $enrolled): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(403)
            ->withHeader('Content-Type', 'application/json');

        if ($request->hasHeader('HX-Request')) {
            $hxEvent = $enrolled ? '{"requireMfaStepUp":true}' : '{"requireMfaEnrollment":true}';
            $response = $response->withHeader('HX-Trigger', $hxEvent);
        }

        $payload = $enrolled
            ? [
                'status'              => false,
                'success'             => false,
                'error'               => 'MFA_STEP_UP_REQUIRED',
                'message'             => 'Enter your one-time MFA verification code to confirm this operation.',
                'require_sudo'        => true,
                'require_mfa_step_up' => true,
                'window_seconds'      => 300,
            ]
            : [
                'status'                 => false,
                'success'                => false,
                'error'                  => 'MFA_ENROLLMENT_REQUIRED',
                'message'                => 'This operation requires Multi-Factor Authentication (MFA). '
                    . 'Enable MFA in your account security settings first.',
                'require_mfa_enrollment' => true,
            ];

        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response->getBody()->write($encoded !== false ? $encoded : '{"error":"MFA_STEP_UP_REQUIRED"}');

        return $response;
    }

    /**
     * Builds HTTP 403 Forbidden response indicating sudo elevation is mandatory.
     */
    private function buildSudoRequiredResponse(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(403)
            ->withHeader('Content-Type', 'application/json');

        if ($request->hasHeader('HX-Request')) {
            $response = $response->withHeader('HX-Trigger', '{"requireSudo":true}');
        }

        $payload = [
            'status'       => false,
            'success'      => false,
            'error'        => 'SUDO_REQUIRED',
            'message'      => self::ERROR_MESSAGE,
            'require_sudo' => true,
        ];

        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response->getBody()->write($encoded !== false ? $encoded : '{"error":"SUDO_REQUIRED"}');

        return $response;
    }
}
