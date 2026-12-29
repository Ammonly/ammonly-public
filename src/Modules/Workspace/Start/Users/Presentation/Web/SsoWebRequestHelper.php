<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Tier, session-binding, Shop session, and redirect helper for SsoWebController.
 */
final readonly class SsoWebRequestHelper
{
    public const string SESSION_SSO_BINDING_KEY = 'sso_session_binding';
    private const string SESSION_CMS_CUSTOMER_KEY = 'cms_customer_id';
    private const string COOKIE_SSO_BIND_PREFIX = 'ammonly_sso_bind_';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CurrentUser $currentUser,
        private ?SessionInterface $session = null,
        private ?object $cmsAccountService = null,
        private ?object $cmsSessionManager = null
    ) {
    }

    /**
     * @param array<string, mixed> $userData
     */
    public function establishShopSession(array $userData, ?string $returnPath): ResponseInterface
    {
        $customerId = (int) ($userData['user_id'] ?? 0);
        $customer = $this->loadCmsCustomer($customerId);
        if ($customer !== null && $this->session !== null) {
            $authLogId = isset($userData['auth_log_id']) && is_numeric($userData['auth_log_id'])
                ? (int) $userData['auth_log_id']
                : null;
            $authMethod = SessionAuthMethod::normalize($userData['auth_method'] ?? null, true);
            $this->persistCmsCustomerSession($this->session, $customer, $customerId, $authLogId, $authMethod);
            if (!empty($userData['mfa_enrollment_required'])) {
                $this->session->set('mfa_enrollment_required', true);
                return $this->redirect('/cms/account/security?mfa_setup=1');
            }
            $this->session->remove('mfa_enrollment_required');
        }

        return $this->redirect($returnPath ?? '/cms/account');
    }

    private function loadCmsCustomer(int $customerId): ?object
    {
        if ($customerId <= 0 || $this->cmsAccountService === null) {
            return null;
        }

        return method_exists($this->cmsAccountService, 'getCustomer')
            ? $this->cmsAccountService->getCustomer($customerId)
            : null;
    }

    private function persistCmsCustomerSession(
        SessionInterface $session,
        object $customer,
        int $customerId,
        ?int $authLogId,
        SessionAuthMethod $authMethod
    ): void {
        if ($this->cmsSessionManager !== null && method_exists($this->cmsSessionManager, 'login')) {
            $this->cmsSessionManager->login($session, $customer, $authLogId, $authMethod);
            return;
        }
        $session->set(self::SESSION_CMS_CUSTOMER_KEY, $customerId);
        $session->set('auth_method', $authMethod->value);
        if ($authLogId !== null) {
            $session->set('auth_log_id', $authLogId);
        }
    }

    public function ensureSessionBindingToken(): ?string
    {
        if ($this->session === null) {
            return null;
        }
        $existing = $this->session->get(self::SESSION_SSO_BINDING_KEY);
        if (is_string($existing) && strlen($existing) >= 32) {
            return $existing;
        }
        $token = bin2hex(random_bytes(32));
        $this->session->set(self::SESSION_SSO_BINDING_KEY, $token);

        return $token;
    }

    public function readSessionBindingToken(?ServerRequestInterface $request = null, ?AppTier $tier = null): ?string
    {
        $existing = $this->session?->get(self::SESSION_SSO_BINDING_KEY);
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }
        if ($request !== null && $tier !== null) {
            $cookieName = self::COOKIE_SSO_BIND_PREFIX . $tier->value;
            $cookies = $request->getCookieParams();
            $cookieVal = $cookies[$cookieName] ?? null;
            if (is_string($cookieVal) && preg_match('/^[a-f0-9]{64}$/', $cookieVal) === 1) {
                return $cookieVal;
            }
        }

        return $this->session === null ? null : '';
    }

    public function attachBindingCookie(
        ResponseInterface $response,
        AppTier $tier,
        ?string $token,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($token === null || $token === '') {
            return $response;
        }
        $isHttps = strtolower($request->getUri()->getScheme()) === 'https';
        $sameSite = $isHttps ? 'SameSite=None; Secure' : 'SameSite=Lax';
        $cookie = sprintf(
            '%s=%s; Max-Age=600; Path=/; HttpOnly; %s',
            self::COOKIE_SSO_BIND_PREFIX . $tier->value,
            rawurlencode($token),
            $sameSite
        );

        return $response->withAddedHeader('Set-Cookie', $cookie);
    }

    public function clearBindingCookie(
        ResponseInterface $response,
        AppTier $tier,
        ServerRequestInterface $request
    ): ResponseInterface {
        $isHttps = strtolower($request->getUri()->getScheme()) === 'https';
        $sameSite = $isHttps ? 'SameSite=None; Secure' : 'SameSite=Lax';
        $cookie = sprintf(
            '%s=; Max-Age=0; Path=/; HttpOnly; %s',
            self::COOKIE_SSO_BIND_PREFIX . $tier->value,
            $sameSite
        );

        return $response->withAddedHeader('Set-Cookie', $cookie);
    }

    public function terminateCurrentSession(AppTier $tier): void
    {
        if ($tier->hasCapability('cms') && $this->session !== null) {
            if ($this->cmsSessionManager !== null && method_exists($this->cmsSessionManager, 'logout')) {
                $this->cmsSessionManager->logout($this->session);
            } else {
                $this->session->remove(self::SESSION_CMS_CUSTOMER_KEY);
                $this->session->destroy();
            }
            return;
        }
        $this->session?->destroy();
        $this->currentUser->logout();
    }

    public function resolveSessionUserId(AppTier $tier, ServerRequestInterface $request): ?int
    {
        if ($tier->hasCapability('cms')) {
            if (
                $this->cmsSessionManager !== null
                && method_exists($this->cmsSessionManager, 'getAuthenticatedCustomerId')
            ) {
                return $this->cmsSessionManager->getAuthenticatedCustomerId($request, $this->session);
            }
            $cid = (int) ($this->session?->get(self::SESSION_CMS_CUSTOMER_KEY) ?? 0);

            return $cid > 0 ? $cid : null;
        }
        $uid = (int) ($this->session?->get('user_id') ?? 0);

        return $uid > 0 ? $uid : null;
    }

    public function resolveTier(ServerRequestInterface $request): AppTier
    {
        $path = $request->getUri()->getPath();
        $attr = $request->getAttribute('tier') ?? $request->getAttribute('request_tier');
        $explicit = $this->matchFolderTier($path) ?? ($attr instanceof AppTier ? $attr : null);
        if ($explicit !== null) {
            return $explicit;
        }

        return defined('AMMONLY_APP_PROFILE')
            ? AppTier::fromProfile((string) AMMONLY_APP_PROFILE)
            : (new TierPrefixResolver())->resolveTier($path);
    }

    private function matchFolderTier(string $path): ?AppTier
    {
        foreach (AppTier::cases() as $candidate) {
            if (str_starts_with($path, '/' . $candidate->folderName() . '/')) {
                return $candidate;
            }
        }

        return null;
    }

    public function resolveBasePath(AppTier $tier, ServerRequestInterface $request): string
    {
        $baseAttr = $request->getAttribute('base_path');
        if (is_string($baseAttr) && $baseAttr !== '') {
            return rtrim($baseAttr, '/');
        }

        return $tier->baseUri($request->getUri()->getHost());
    }

    public function resolveTierBaseUrl(AppTier $tier, ServerRequestInterface $request): string
    {
        return AppUrlResolver::resolveTierUrl($tier, $request) ?? ('/' . $tier->folderName());
    }

    public function resolveLoginPath(AppTier $tier, ServerRequestInterface $request): string
    {
        return $this->resolveBasePath($tier, $request) . '/login';
    }

    public function redirectToLoginWithError(
        AppTier $tier,
        ServerRequestInterface $request,
        string $errorKey
    ): ResponseInterface {
        return $this->redirect($this->resolveLoginPath($tier, $request) . '?error=' . rawurlencode($errorKey));
    }

    public function redirect(string $location): ResponseInterface
    {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $location);
    }
}
