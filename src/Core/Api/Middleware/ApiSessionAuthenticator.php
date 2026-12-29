<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Authenticates REST API requests using active browser sessions (Yii3 CurrentUser / SessionInterface)
 * strictly from PSR-7 cookie parameters (zero `$_COOKIE` superglobal fallback) with MFA enrollment lockdown.
 *
 * @package App\Core\Api\Middleware
 */
final readonly class ApiSessionAuthenticator
{
    use ApiResponseTrait;

    private const string DEFAULT_SESSION_EMAIL = 'session-user@internal.invalid';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?CurrentUser $currentUser = null,
        private ?SessionInterface $session = null,
    ) {
    }

    /** Exposes configured session instance for downstream middleware wiring. */
    public function getSession(): ?SessionInterface
    {
        return $this->session;
    }

    /** Authenticates request via active browser user session (CurrentUser or SessionInterface). */
    public function authenticate(
        ServerRequestInterface $request
    ): ServerRequestInterface|ResponseInterface|null {
        $userId = $this->resolveSessionUserId($request);
        if ($userId <= 0) {
            return null;
        }
        if (
            (bool) ($this->session?->get('mfa_enrollment_required') ?? false)
            && !$this->isAllowedDuringMfaEnrollment($request)
        ) {
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => false,
                'error'   => [
                    'code'    => 'MFA_ENROLLMENT_REQUIRED',
                    'message' => 'Multi-factor authentication enrollment is required.',
                ],
            ], 403);
        }

        /** @var array<string, mixed>|null $userPayload */
        $userPayload = $this->session?->get('user');
        $user = (is_array($userPayload) && !empty($userPayload['id'])) ? $userPayload : [
            'id' => $userId,
            'username' => 'user_' . $userId,
            'email' => self::DEFAULT_SESSION_EMAIL,
            'is_superuser' => (bool) ($userPayload['is_superuser'] ?? false),
            'is_active' => true,
        ];
        $authTierId = $this->resolveAuthTierId($request, $userPayload);
        $activeTier = $this->resolveActiveTier($request);
        $issuerTier = AppTier::tryFromTierId($authTierId) ?? $activeTier;

        return $request
            ->withAttribute('auth_type', 'session')
            ->withAttribute('user_id', $userId)
            ->withAttribute('user', $user)
            ->withAttribute('actor_tier_id', $authTierId)
            ->withAttribute('issuer_tier', $issuerTier->value)
            ->withAttribute('scopes', null);
    }

    public function resolveActiveTier(?ServerRequestInterface $request = null): AppTier
    {
        if ($request !== null) {
            $reqTier = $request->getAttribute('request_tier')
                ?? $request->getAttribute('tier')
                ?? $request->getAttribute('app_tier');
            if ($reqTier instanceof AppTier) {
                return $reqTier;
            }
            if (is_string($reqTier) && $reqTier !== '') {
                $resolved = AppTier::tryFromProfile($reqTier);
                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        return (new TierPrefixResolver())->resolveTier();
    }

    /** @param array<string, mixed>|null $userPayload */
    private function resolveAuthTierId(ServerRequestInterface $request, ?array $userPayload): int
    {
        $authTierId = $this->session !== null ? (int) $this->session->get('auth_tier_id', 0) : 0;
        if ($authTierId <= 0 && is_array($userPayload) && isset($userPayload['tier_id'])) {
            $authTierId = (int) $userPayload['tier_id'];
        }

        return $authTierId > 0 ? $authTierId : $this->resolveActiveTier($request)->tierId();
    }

    private function isAllowedDuringMfaEnrollment(ServerRequestInterface $request): bool
    {
        $path = $this->normalizeApiEnrollmentPath($request->getUri()->getPath());
        $allowedPaths = [
            '/api/v1/auth/logout',
            '/api/v1/auth/me',
            '/api/v1/auth/session-status',
            '/api/v1/auth/session-keepalive',
        ];
        if (in_array($path, $allowedPaths, true)) {
            return true;
        }

        foreach (['/api/v1/user/mfa', '/api/v1/user/webauthn', '/api/v1/auth/webauthn'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    private function normalizeApiEnrollmentPath(string $rawPath): string
    {
        $normalized = $rawPath;
        $tierNames = TierRegistry::names();
        foreach ($tierNames as $tierSlug) {
            $tierPrefix = '/' . $tierSlug . '/';
            if (str_starts_with($normalized, $tierPrefix)) {
                $normalized = substr($normalized, strlen($tierPrefix) - 1);
                break;
            }
        }
        $apiSubs = array_merge(
            array_map(static fn(string $s): string => $s . '/', $tierNames),
            ['platform/', 'tenant/', 'client/', 'admin/']
        );
        foreach ($apiSubs as $sub) {
            $apiSubPrefix = '/api/v1/' . $sub;
            if (str_starts_with($normalized, $apiSubPrefix)) {
                $normalized = '/api/v1/' . substr($normalized, strlen($apiSubPrefix));
                break;
            }
        }

        return rtrim($normalized, '/') ?: '/';
    }

    private function resolveSessionUserId(ServerRequestInterface $request): int
    {
        $this->ensureSessionActive($request);

        if ($this->currentUser !== null && !$this->currentUser->isGuest()) {
            return (int) $this->currentUser->getId();
        }

        $sessionUserId = ($this->session !== null && $this->session->has('user_id'))
            ? (int) $this->session->get('user_id')
            : 0;

        if ($sessionUserId <= 0) {
            $userPayload = $this->session?->get('user');
            if (is_array($userPayload) && !empty($userPayload['id'])) {
                $sessionUserId = (int) $userPayload['id'];
            }
        }
        if ($sessionUserId <= 0 && $this->resolveActiveTier($request)->hasCapability('cms')) {
            $sessionUserId = (int) ($this->session?->get('cms_customer_id') ?? 0);
        }

        return max(0, $sessionUserId);
    }

    private function ensureSessionActive(ServerRequestInterface $request): void
    {
        if ($this->session !== null && $this->session->getId() === null) {
            $cookies = $request->getCookieParams();
            $cookieName = $this->session->getName();
            $activeTier = $this->resolveActiveTier($request);
            $baseCookie = $activeTier->sessionCookieName();
            $hostCookie = $activeTier->effectiveSessionCookieName(true, true);
            $targetCookie = ($cookieName !== '' && $cookieName !== 'PHPSESSID') ? $cookieName : $baseCookie;
            $sessId = $cookies[$targetCookie] ?? $cookies[$hostCookie] ?? $cookies[$baseCookie] ?? null;

            if (is_string($sessId) && $sessId !== '') {
                $this->session->setId($sessId);
            }
        }

        if ($this->session !== null && !$this->session->isActive()) {
            try {
                $this->session->open();
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }
    }
}
