<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Csrf\YiiSessionCsrfTokenManager;
use App\Core\Security\Sso\Application\Service\SsoPublicProviderCatalogService;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Template\Application\Service\TierShellTemplateResolver;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Application\Service\UiModeResolver;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Establishes authenticated user sessions, step-up timestamps, and UI preference cookies
 * after successful local, MFA, or federated SSO authentication on Tiers 1–3.
 */
final readonly class AuthSessionEstablisher
{
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CurrentUser $currentUser,
        private ?SessionInterface $session = null
    ) {
    }

    /**
     * Regenerates session ID, populates tier-bound identity state, logs into `CurrentUser`,
     * and redirects to `$redirectTarget` with synchronized UI preference cookies.
     *
     * @param array<string, mixed> $userData
     * @param array<string, string> $prefs
     * @param list<string> $allowedLocales
     */
    public function establishAndRedirect(
        array $userData,
        AppTier $tier,
        string $redirectTarget,
        array $prefs = [],
        array $allowedLocales = UiPreferencesContract::ALLOWED_LOCALES,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $userId = (int) ($userData['user_id'] ?? 0);
        $dbLocale = (string) ($userData['locale'] ?? UiPreferencesContract::DEFAULT_LOCALE);
        $dbTemplate = is_string($userData['preferred_template_code'] ?? null)
            ? trim($userData['preferred_template_code'])
            : null;
        $resolvedPrefs = [
            'ui_mode'    => UiPreferencesContract::resolveDevice($prefs['ui_mode'] ?? null),
            'theme'      => UiPreferencesContract::resolveTheme($prefs['theme'] ?? null, $dbTemplate),
            'theme_mode' => UiPreferencesContract::resolveThemeMode($prefs['theme_mode'] ?? null),
            'font_size'  => UiPreferencesContract::resolveFontSize($prefs['font_size'] ?? null),
            'locale'     => UiPreferencesContract::resolveLocale($allowedLocales, $prefs['locale'] ?? null, $dbLocale),
        ];
        $isActive = ((string) ($userData['status'] ?? 'active')) === 'active'
            && ((int) ($userData['special_access'] ?? 1) === 1);
        $mfaEnrollmentRequired = !empty($userData['mfa_enrollment_required']);

        if ($this->session !== null) {
            $this->populateSessionState(
                $this->session,
                $userData,
                $tier,
                $resolvedPrefs,
                $userId,
                $isActive,
                $mfaEnrollmentRequired
            );
        }

        $effectiveRedirect = $mfaEnrollmentRequired
            ? $this->resolveMfaEnrollmentUrl($tier, $request)
            : $redirectTarget;

        $this->currentUser->login(new Identity($userId, $resolvedPrefs['locale']));
        $response = $this->responseFactory->createResponse(302)->withHeader('Location', $effectiveRedirect);

        return UiPreferencesContract::appendAllPreferenceCookies(
            $response,
            $resolvedPrefs,
            $request !== null && \App\Core\Security\Http\ClientIpResolver::isHttps($request),
            $tier->value
        );
    }

    /**
     * @param array<string, mixed> $userData
     * @param array<string, string> $resolvedPrefs
     */
    private function populateSessionState(
        SessionInterface $session,
        array $userData,
        AppTier $tier,
        array $resolvedPrefs,
        int $userId,
        bool $isActive,
        bool $mfaEnrollmentRequired
    ): void {
        $authLogId = (int) ($userData['auth_log_id'] ?? 0);
        $session->regenerateId();
        $session->set(YiiSessionCsrfTokenManager::SESSION_CSRF_KEY, bin2hex(random_bytes(32)));
        $session->set('user_id', $userId);
        $session->set('user', [
            'id'             => $userId,
            'username'       => (string) ($userData['username'] ?? ''),
            'email'          => (string) ($userData['email'] ?? ''),
            'is_superuser'   => (bool) ($userData['is_superuser'] ?? false),
            'status'         => (string) ($userData['status'] ?? 'active'),
            'special_access' => (int) ($userData['special_access'] ?? 1),
            'is_active'      => $isActive,
            'profile_id'     => isset($userData['profile_id']) ? (int) $userData['profile_id'] : null,
            'access_id'      => isset($userData['access_id']) ? (int) $userData['access_id'] : null,
            'is_user_user'   => !$tier->isControlPlane(),
            'user_tier'      => $tier->value,
        ]);
        UiPreferencesContract::storeInSession($session, $resolvedPrefs);
        $now = time();
        $isMfaVerified = !empty($userData['is_mfa_verified']);
        $session->set('last_activity', $now);
        $session->set(ReAuthenticationService::SESSION_AUTH_TIME_KEY, $now);
        if ($isMfaVerified) {
            $session->set(ReAuthenticationService::SESSION_MFA_STEPUP_TIME_KEY, $now);
        }
        $session->set('auth_tier_id', $tier->tierId());
        $session->set('auth_tier_name', $tier->value);
        $session->set('auth_tier_prefix', $tier->prefix());
        if ($authLogId > 0) {
            $session->set('auth_log_id', $authLogId);
        }
        $session->set('auth_method', SessionAuthMethod::normalize($userData['auth_method'] ?? null, true)->value);
        $session->set('is_mfa_verified', $isMfaVerified);
        $this->syncPasswordFingerprint($session, $userData);
        if ($mfaEnrollmentRequired) {
            $session->set('mfa_enrollment_required', true);
        } else {
            $session->remove('mfa_enrollment_required');
        }
    }

    /** @param array<string, mixed> $userData */
    private function syncPasswordFingerprint(SessionInterface $session, array $userData): void
    {
        $explicitFp = $userData['password_fingerprint'] ?? null;
        if (is_string($explicitFp) && $explicitFp !== '') {
            $session->set('password_fingerprint', $explicitFp);
            return;
        }
        $rawHash = $userData['password_hash'] ?? null;
        if (is_string($rawHash) && $rawHash !== '') {
            $session->set('password_fingerprint', hash('sha256', $rawHash));
            return;
        }

        $session->remove('password_fingerprint');
    }

    public function resolveTier(?ServerRequestInterface $request = null): AppTier
    {
        $tierAttr = $request?->getAttribute('app_tier')
            ?? $request?->getAttribute('tier')
            ?? $request?->getAttribute('request_tier');
        $resolved = $tierAttr instanceof AppTier ? $tierAttr : null;
        if ($resolved === null && is_string($tierAttr) && $tierAttr !== '') {
            $resolved = AppTier::tryFromProfile($tierAttr);
        }
        if ($resolved !== null) {
            return $resolved;
        }
        if (defined('AMMONLY_APP_PROFILE')) {
            return AppTier::fromProfile((string) AMMONLY_APP_PROFILE);
        }

        return (new TierPrefixResolver())->resolveTier((string) ($request?->getUri()->getPath() ?? ''));
    }

    public function resolveBasePath(?ServerRequestInterface $request = null): string
    {
        $baseAttr = $request?->getAttribute('base_path');

        return is_string($baseAttr)
            ? $baseAttr
            : $this->resolveTier($request)->baseUri($request?->getUri()->getHost());
    }

    /** @return list<string> */
    public function resolveAllowedLocales(TwigEnvironment $twig): array
    {
        $available = $twig->getGlobals()['available_languages'] ?? null;
        if (!is_array($available)) {
            return UiPreferencesContract::ALLOWED_LOCALES;
        }
        $codes = [];
        foreach ($available as $key => $item) {
            $code = strtolower(is_array($item) ? (string) ($item['code'] ?? $key) : (string) $key);
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        return $codes !== [] ? array_values(array_unique($codes)) : UiPreferencesContract::ALLOWED_LOCALES;
    }

    /** @param array<string, string>|null $prefs @return array<string, mixed> */
    public function buildGuestUiVars(
        TwigEnvironment $twig,
        ?SsoPublicProviderCatalogService $ssoProviderCatalog,
        ?TierShellTemplateResolver $shellTemplateResolver,
        ?ServerRequestInterface $request = null,
        ?array $prefs = null
    ): array {
        $resolvedPrefs = $prefs ?? UiPreferencesContract::resolveGuestPreferences(
            $request,
            null,
            UiModeResolver::resolve($request, null),
            $this->resolveAllowedLocales($twig),
        );
        $tier = $this->resolveTier($request);
        $providers = $ssoProviderCatalog !== null
            ? $ssoProviderCatalog->listActivePublicSummaries($tier->tierId())
            : [];
        $activeTheme = $resolvedPrefs['theme'] ?? UiPreferencesContract::DEFAULT_THEME;
        $vars = [
            'active_tier'       => $tier->value,
            'active_theme'      => $activeTheme,
            'active_theme_mode' => $resolvedPrefs['theme_mode'] ?? UiPreferencesContract::DEFAULT_THEME_MODE,
            'user_ui_mode'      => $resolvedPrefs['ui_mode'] ?? UiPreferencesContract::DEFAULT_DEVICE,
            'active_font_size'  => $resolvedPrefs['font_size'] ?? UiPreferencesContract::DEFAULT_FONT_SIZE,
            'base_path'         => $this->resolveBasePath($request),
            'sso_providers'     => $providers,
        ];
        if ($shellTemplateResolver !== null) {
            $vars['active_shell_template'] = $shellTemplateResolver->resolveActiveShell(
                $activeTheme,
                null,
                TierShellTemplateResolver::CONTEXT_LOGIN
            );
            $vars['available_shell_templates'] = $shellTemplateResolver->listSwitchableTemplates();
        }

        return $vars;
    }

    private function resolveMfaEnrollmentUrl(AppTier $tier, ?ServerRequestInterface $request): string
    {
        $baseAttr = $request?->getAttribute('base_path');
        $basePath = is_string($baseAttr)
            ? rtrim($baseAttr, '/')
            : rtrim($tier->baseUri($request?->getUri()->getHost()), '/');

        return $basePath . '/profile?mfa_setup=1';
    }
}
