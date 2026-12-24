<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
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
        if ($this->isVerifiedControlPlaneInterTierRequest($request) || $this->hasFreshInteractiveSession($request)) {
            return $handler->handle($request);
        }

        return $this->buildSudoRequiredResponse($request);
    }

    private function hasFreshInteractiveSession(ServerRequestInterface $request): bool
    {
        $session = $this->resolveSession($request);
        $userId = $session !== null ? $this->resolveUserId($request) : null;

        return $session !== null
            && $userId !== null
            && $this->reAuthService->hasFreshAuth($session, $this->maxAgeSeconds);
    }

    private function isVerifiedControlPlaneInterTierRequest(ServerRequestInterface $request): bool
    {
        $issuer = $request->getAttribute('issuer_tier');

        return $request->getAttribute('tier_signature_verified') === true
            && $request->getAttribute('actor_token_verified') === true
            && $issuer instanceof AppTier
            && $issuer->isControlPlane()
            && $this->resolveUserId($request) !== null;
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
        return MfaStepUpResponseBuilder::build($this->responseFactory, $enrolled, $request);
    }

    /**
     * Builds HTTP 403 Forbidden response indicating sudo elevation is mandatory.
     */
    private function buildSudoRequiredResponse(ServerRequestInterface $request): ResponseInterface
    {
        $response = (new ApiJsonResponder($this->responseFactory))->payload([
            'status'       => false,
            'success'      => false,
            'http_status'  => 403,
            'error'        => 'SUDO_REQUIRED',
            'error_code'   => 'SUDO_REQUIRED',
            'message'      => self::ERROR_MESSAGE,
            'require_sudo' => true,
        ], 403);

        return $request->hasHeader('HX-Request')
            ? $response->withHeader('HX-Trigger', '{"requireSudo":true}')
            : $response;
    }
}
