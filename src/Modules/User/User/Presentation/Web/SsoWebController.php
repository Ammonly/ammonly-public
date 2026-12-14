<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Application\SsoAuthenticationOrchestrator;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\Application\Service\AccountLockoutManager;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\User\Application\DTO\SsoSamlAcsRequestDto;
use App\Modules\User\Application\Service\UiModeResolver;
use App\Modules\User\Presentation\Api\AuthUserContextResolver;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Browser Web controller handling multi-tier OIDC 1.0 and SAML 2.0 redirects, callbacks,
 * HTTP-POST ACS assertions, Single Logout delegation, and SP XML metadata across all 4 tiers.
 */
final readonly class SsoWebController
{
    private AuthSessionEstablisher $sessionEstablisher;
    private SsoWebRequestHelper $helper;
    private SsoLogoutWebController $logoutController;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private SsoAuthenticationOrchestrator $orchestrator,
        CurrentUser $currentUser,
        private ?SessionInterface $session = null,
        private ?ReAuthenticationServiceInterface $reAuthService = null,
        ?ShopCustomerAccountService $shopAccountService = null,
        ShopCustomerSessionManager $shopSessionManager = new ShopCustomerSessionManager(),
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?AccountLockoutManager $lockoutManager = null,
        private AuthUserContextResolver $contextResolver = new AuthUserContextResolver()
    ) {
        $this->sessionEstablisher = new AuthSessionEstablisher($this->responseFactory, $currentUser, $this->session);
        $this->helper = new SsoWebRequestHelper(
            $this->responseFactory,
            $currentUser,
            $this->session,
            $shopAccountService,
            $shopSessionManager
        );
        $this->logoutController = new SsoLogoutWebController(
            $this->orchestrator,
            $this->helper,
            $this->validationService
        );
    }

    public function redirectToIdp(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $tier = $this->helper->resolveTier($request);
        $ip = $this->contextResolver->resolveClientIp($request);
        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            return $this->helper->redirectToLoginWithError($tier, $request, 'sso_ip_blocked');
        }

        $tierBaseUrl = $this->helper->resolveTierBaseUrl($tier, $request);
        $query = $request->getQueryParams();
        $returnPath = isset($query['return_url']) && is_string($query['return_url']) ? $query['return_url'] : null;
        $stepUp = ($query['step_up'] ?? '') === '1';
        $stepUpUserId = $stepUp ? $this->helper->resolveSessionUserId($tier, $request) : null;
        $sessionBinding = $this->helper->ensureSessionBindingToken();

        try {
            $initiated = $this->orchestrator->initiateLogin(
                $slug,
                $tier,
                $tierBaseUrl,
                $returnPath,
                $stepUpUserId,
                $sessionBinding
            );

            return $this->helper->attachBindingCookie(
                $this->helper->redirect($initiated['redirect_url']),
                $tier,
                $sessionBinding,
                $request
            );
        } catch (RuntimeException) {
            return $this->helper->redirectToLoginWithError($tier, $request, 'sso_initiation_failed');
        }
    }

    public function oidcCallback(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $tier = $this->helper->resolveTier($request);
        $ip = $this->contextResolver->resolveClientIp($request);
        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            return $this->helper->redirectToLoginWithError($tier, $request, 'sso_ip_blocked');
        }

        $validated = $this->extractOidcCallbackParams($request->getQueryParams(), $tier, $request);
        if ($validated instanceof ResponseInterface) {
            return $validated;
        }

        return $this->executeOidcCallbackExchange($request, $tier, $slug, $validated['code'], $validated['state'], $ip);
    }

    public function samlAcs(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $tier = $this->helper->resolveTier($request);
        $ip = $this->contextResolver->resolveClientIp($request);
        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            return $this->helper->redirectToLoginWithError($tier, $request, 'sso_ip_blocked');
        }

        $val = $this->validationService->validateRequest($request, SsoSamlAcsRequestDto::class);
        if (!$val->isValid) {
            return $this->helper->redirectToLoginWithError($tier, $request, 'sso_invalid_saml_response');
        }

        /** @var SsoSamlAcsRequestDto $dto */
        $dto = $val->dto;

        return $this->executeSamlAcsExchange($request, $tier, $slug, $dto->samlResponse, $ip);
    }

    public function samlSlo(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        return $this->logoutController->samlSlo($request, $slug);
    }

    public function metadataXml(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $tier = $this->helper->resolveTier($request);
        try {
            $baseUrl = $this->helper->resolveTierBaseUrl($tier, $request);
            $xml = $this->orchestrator->generateSamlMetadataXml($slug, $baseUrl);
            $res = $this->responseFactory->createResponse(200)
                ->withHeader('Content-Type', 'application/samlmetadata+xml; charset=utf-8');
            $res->getBody()->write($xml);

            return $res;
        } catch (RuntimeException) {
            return $this->responseFactory->createResponse(404);
        }
    }

    /**
     * @param array<string, mixed> $query
     * @return array{code: string, state: string}|ResponseInterface
     */
    private function extractOidcCallbackParams(
        array $query,
        AppTier $tier,
        ServerRequestInterface $request
    ): array|ResponseInterface {
        if (!empty($query['error'])) {
            return $this->helper->redirectToLoginWithError($tier, $request, 'sso_idp_denied');
        }
        $code = isset($query['code']) && is_string($query['code']) ? $query['code'] : '';
        $state = isset($query['state']) && is_string($query['state']) ? $query['state'] : '';

        return ($code === '' || $state === '')
            ? $this->helper->redirectToLoginWithError($tier, $request, 'sso_invalid_callback')
            : ['code' => $code, 'state' => $state];
    }

    private function executeOidcCallbackExchange(
        ServerRequestInterface $request,
        AppTier $tier,
        string $slug,
        string $code,
        string $state,
        string $ip
    ): ResponseInterface {
        $ua = $request->getHeaderLine('User-Agent') ?: null;
        try {
            $result = $this->orchestrator->completeOidcCallback(
                $slug,
                $code,
                $state,
                $tier,
                $this->helper->resolveTierBaseUrl($tier, $request),
                $ip,
                $ua,
                $this->helper->readSessionBindingToken($request, $tier)
            );

            return $this->helper->clearBindingCookie(
                $this->completeBrowserLogin($result, $tier, $request),
                $tier,
                $request
            );
        } catch (RuntimeException) {
            $this->lockoutManager?->recordFailedAttemptAndEvaluate('sso:' . $slug, $ip, $ua ?? '', null);

            return $this->helper->redirectToLoginWithError($tier, $request, 'sso_authentication_failed');
        }
    }

    private function executeSamlAcsExchange(
        ServerRequestInterface $request,
        AppTier $tier,
        string $slug,
        string $samlResponse,
        string $ip
    ): ResponseInterface {
        $ua = $request->getHeaderLine('User-Agent') ?: null;
        try {
            $result = $this->orchestrator->completeSamlAcs(
                $slug,
                $samlResponse,
                $tier,
                $this->helper->resolveTierBaseUrl($tier, $request),
                $ip,
                $ua,
                $this->helper->readSessionBindingToken($request, $tier)
            );

            return $this->helper->clearBindingCookie(
                $this->completeBrowserLogin($result, $tier, $request),
                $tier,
                $request
            );
        } catch (RuntimeException) {
            $this->lockoutManager?->recordFailedAttemptAndEvaluate('sso:' . $slug, $ip, $ua ?? '', null);

            return $this->helper->redirectToLoginWithError($tier, $request, 'sso_saml_validation_failed');
        }
    }

    /** @param array<string, mixed> $result */
    private function completeBrowserLogin(
        array $result,
        AppTier $tier,
        ServerRequestInterface $request
    ): ResponseInterface {
        $basePath = $this->helper->resolveBasePath($tier, $request);
        $rawReturn = $result['return_path'] ?? null;
        $returnPath = is_string($rawReturn) && $rawReturn !== '' ? $rawReturn : null;
        $userData = is_array($result['data'] ?? null) ? $result['data'] : [];
        $resolvedUserId = (int) ($userData['user_id'] ?? $result['user_id'] ?? 0);

        if ($this->isBrowserLoginLocked($userData, $resolvedUserId)) {
            return $this->helper->redirectToLoginWithError($tier, $request, 'account_locked');
        }
        if (!empty($result['mfa_required'])) {
            return $this->redirectForPendingMfa($result, $tier, $basePath, $returnPath);
        }

        return $this->finalizeBrowserLogin($result, $userData, $resolvedUserId, $tier, $request, $returnPath);
    }

    /** @param array<string, mixed> $userData */
    private function isBrowserLoginLocked(array $userData, int $resolvedUserId): bool
    {
        if ($this->lockoutManager === null || $resolvedUserId <= 0) {
            return false;
        }
        $identifier = (string) ($userData['email'] ?? $userData['username'] ?? ('user:' . $resolvedUserId));

        return $this->lockoutManager->checkActiveLockout($identifier, $resolvedUserId) !== null;
    }

    /** @param array<string, mixed> $result */
    private function redirectForPendingMfa(
        array $result,
        AppTier $tier,
        string $basePath,
        ?string $returnPath
    ): ResponseInterface {
        $ticket = (string) ($result['mfa_ticket'] ?? '');
        $methods = is_array($result['mfa_methods'] ?? null) ? $result['mfa_methods'] : ['totp'];
        $pendingMethod = (SessionAuthMethod::tryFrom((string) ($result['auth_method'] ?? ''))
            ?? SessionAuthMethod::SsoOidc)->value;
        $this->session?->set('mfa_pending_auth_method', $pendingMethod);
        if ($tier->isStorefront()) {
            $this->session?->set('shop_mfa_ticket', $ticket);
            $this->session?->set('shop_mfa_methods', $methods);
            if ($returnPath !== null) {
                $this->session?->set('shop_mfa_return_url', $returnPath);
            }

            return $this->helper->redirect('/shop/login/mfa');
        }

        $this->session?->set('mfa_ticket', $ticket);
        $this->session?->set('mfa_methods', $methods);

        return $this->helper->redirect($basePath . '/mfa/verify');
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed> $userData
     */
    private function finalizeBrowserLogin(
        array $result,
        array $userData,
        int $resolvedUserId,
        AppTier $tier,
        ServerRequestInterface $request,
        ?string $returnPath
    ): ResponseInterface {
        $basePath = $this->helper->resolveBasePath($tier, $request);
        if (!empty($result['step_up_user'])) {
            return $this->completeStepUpRedirect(
                (int) $result['step_up_user'],
                $resolvedUserId,
                $tier,
                $request,
                $basePath,
                $returnPath
            );
        }

        if (!empty($result['mfa_enrollment_required'])) {
            $userData['mfa_enrollment_required'] = true;
        }
        if ($tier->isStorefront()) {
            return $this->helper->establishShopSession($userData, $returnPath);
        }
        if (!isset($userData['password_hash']) && !isset($userData['password_fingerprint'])) {
            $fp = $this->orchestrator->resolveUserPasswordFingerprint($resolvedUserId);
            if ($fp !== null) {
                $userData['password_fingerprint'] = $fp;
            }
        }

        $prefs = UiPreferencesContract::resolveGuestPreferences(
            $request,
            $this->session,
            UiModeResolver::resolve($request, $this->session)
        );

        return $this->sessionEstablisher->establishAndRedirect(
            $userData,
            $tier,
            $returnPath ?? ($basePath . '/dashboard'),
            $prefs,
            UiPreferencesContract::ALLOWED_LOCALES,
            $request
        );
    }

    private function completeStepUpRedirect(
        int $stepUpUserId,
        int $resolvedUserId,
        AppTier $tier,
        ServerRequestInterface $request,
        string $basePath,
        ?string $returnPath
    ): ResponseInterface {
        $activeUserId = $this->helper->resolveSessionUserId($tier, $request) ?? 0;
        if (
            $this->session === null || $stepUpUserId <= 0
            || $resolvedUserId !== $stepUpUserId || $activeUserId !== $stepUpUserId
        ) {
            return $this->helper->redirectToLoginWithError($tier, $request, 'sso_step_up_identity_mismatch');
        }
        $this->reAuthService?->markFreshAuth($this->session);

        $fallback = $tier->isStorefront() ? '/shop/account' : $basePath . '/dashboard';

        return $this->helper->redirect($returnPath ?? $fallback);
    }
}
