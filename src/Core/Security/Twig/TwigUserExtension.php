<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use App\Core\Security\Middleware\QueryParameterGuardMiddleware;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Modules\User\Application\Service\UiModeResolver;
use App\Modules\User\Application\Service\UserImpersonationService;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Attribute\AsTwigFunction;
use Twig\Extension\GlobalsInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Twig Extension for Authenticated User Session Access and Request-Scoped UI Preferences.
 *
 * Exposes `current_user()`, memoized `current_user_profile()`, and UI preference globals
 * without reading raw `$_GET`/`$_COOKIE` superglobals.
 *
 * @package App\Core\Security\Twig
 */
final class TwigUserExtension extends AbstractAttributeTwigExtension implements
    GlobalsInterface,
    RequestMemoryResettableInterface
{
    /** @var array<int, array<string, mixed>|null> Per-request memoized user profiles keyed by user ID. */
    private array $profileCache = [];

    /** @var array<string, mixed> Sanitized request query parameters for UI preference resolution. */
    private array $requestQueryParams = [];

    /** @var array<string, mixed> Sanitized request cookies for UI preference resolution. */
    private array $requestCookieParams = [];

    private ?ServerRequestInterface $boundRequest = null;

    public function __construct(
        private readonly ?SessionInterface $session = null,
        private readonly ?UserRepositoryInterface $userRepository = null,
        private ?UserImpersonationService $impersonationService = null
    ) {
    }

    public function setImpersonationService(UserImpersonationService $impersonationService): void
    {
        $this->impersonationService = $impersonationService;
    }

    /**
     * Binds request-scoped sanitized UI preference attributes from PSR-7 request (zero superglobal reads).
     */
    public function bindRequest(ServerRequestInterface $request): void
    {
        $this->resetRequestMemory();
        $this->boundRequest = $request;
        $attr = $request->getAttribute(QueryParameterGuardMiddleware::ATTR_UI_PREFERENCES);
        if (is_array($attr)) {
            $this->requestQueryParams = is_array($attr['query'] ?? null) ? $attr['query'] : [];
            $this->requestCookieParams = is_array($attr['cookies'] ?? null) ? $attr['cookies'] : [];

            return;
        }

        $this->requestQueryParams = $request->getQueryParams();
        $this->requestCookieParams = $request->getCookieParams();
    }

    /**
     * Explicitly binds sanitized query and cookie preference arrays for the active request.
     *
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed> $cookieParams
     */
    public function setUiPreferenceContext(array $queryParams, array $cookieParams): void
    {
        $this->requestQueryParams = $queryParams;
        $this->requestCookieParams = $cookieParams;
    }

    /** {@inheritdoc} */
    public function resetRequestMemory(): void
    {
        $this->profileCache = [];
        $this->requestQueryParams = [];
        $this->requestCookieParams = [];
        $this->boundRequest = null;
    }

    /**
     * @return array<string, mixed> User session data array.
     */
    #[AsTwigFunction('current_user')]
    public function getCurrentUser(): array
    {
        if ($this->session === null) {
            return [];
        }
        if ($this->session->has('user')) {
            $user = $this->session->get('user');
            if (is_array($user)) {
                return $user;
            }
        }

        return $this->resolveShopCustomerUser();
    }

    /** @return array<string, mixed> */
    private function resolveShopCustomerUser(): array
    {
        if ($this->session === null) {
            return [];
        }
        $cust = $this->session->get('shop_customer');
        if (is_array($cust) && !empty($cust['id'])) {
            return $cust;
        }
        $custId = (int) ($this->session->get('shop_customer_id') ?? 0);
        $name = (string) $this->session->get('shop_customer_name', '');

        return $custId > 0 ? [
            'id' => $custId, 'name' => $name, 'username' => $name,
            'email' => (string) $this->session->get('shop_customer_email', ''),
        ] : [];
    }

    #[AsTwigFunction('current_user_name')]
    public function getCurrentUserName(string $fallback = 'Guest'): string
    {
        $user = $this->getCurrentUser();
        $name = (string) ($user['username'] ?? $user['name'] ?? '');

        return $name !== '' ? $name : $fallback;
    }

    #[AsTwigFunction('current_user_email')]
    public function getCurrentUserEmail(string $fallback = ''): string
    {
        $user = $this->getCurrentUser();

        return (string) ($user['email'] ?? $fallback);
    }

    #[AsTwigFunction('current_user_initial')]
    public function getCurrentUserInitial(): string
    {
        $name = $this->getCurrentUserName('');

        return $name === '' ? 'A' : mb_strtoupper(mb_substr($name, 0, 1));
    }

    /**
     * Returns full profile details for currently authenticated user, memoized per request.
     *
     * @return array<string, mixed> User profile data dictionary.
     */
    #[AsTwigFunction('current_user_profile')]
    public function getCurrentUserProfile(): array
    {
        $user = $this->getCurrentUser();
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0 || $this->userRepository === null) {
            return $user;
        }

        if (!array_key_exists($userId, $this->profileCache)) {
            $this->profileCache[$userId] = $this->loadFormattedProfile($userId);
        }

        return $this->profileCache[$userId] ?? $user;
    }

    /** @return array<string, mixed>|null */
    private function loadFormattedProfile(int $userId): ?array
    {
        $profile = $this->userRepository?->getUserProfile($userId);
        if ($profile === null) {
            return null;
        }

        $firstName = (string) ($profile['first_name'] ?? '');
        $lastName = (string) ($profile['last_name'] ?? '');
        $fullName = trim($firstName . ' ' . $lastName);
        if ($fullName === '') {
            $fullName = (string) ($profile['c_cn'] ?? $profile['username'] ?? 'User');
        }
        $profile['full_name'] = $fullName;
        $profile['initial'] = mb_strtoupper(mb_substr($fullName, 0, 1, 'UTF-8'), 'UTF-8');
        $sessionUser = $this->getCurrentUser();
        if (empty($profile['profile_name']) && !empty($sessionUser['profile_name'])) {
            $profile['profile_name'] = (string) $sessionUser['profile_name'];
        }
        $profile['timezone'] = !empty($profile['timezone'])
            ? (string) $profile['timezone']
            : 'Europe/Warsaw';

        return $profile;
    }

    #[AsTwigFunction('current_user_timezone')]
    public function getCurrentUserTimezone(string $fallback = 'Europe/Warsaw'): string
    {
        $profile = $this->getCurrentUserProfile();
        $tz = trim((string) ($profile['timezone'] ?? ''));

        return $tz !== '' ? $tz : $fallback;
    }

    #[AsTwigFunction('is_impersonating')]
    public function isImpersonating(): bool
    {
        return $this->session !== null && $this->session->has('impersonator_user');
    }

    /** @return array<string, mixed> */
    #[AsTwigFunction('impersonator_user')]
    public function getImpersonatorUser(): array
    {
        if ($this->session !== null && $this->session->has('impersonator_user')) {
            $imp = $this->session->get('impersonator_user');
            if (is_array($imp)) {
                return $imp;
            }
        }

        return [];
    }

    #[AsTwigFunction('can_impersonate')]
    public function canImpersonate(): bool
    {
        $user = $this->getCurrentUser();
        $userId = (int) ($user['id'] ?? 0);
        if ($this->isImpersonating() || $userId <= 0 || $this->impersonationService === null) {
            return false;
        }

        return $this->impersonationService->hasAnyImpersonationRights($userId);
    }

    /**
     * @return array<int, array{id: int, username: string, email: string, is_superuser: bool, label: string}>
     */
    #[AsTwigFunction('impersonatable_users')]
    public function getImpersonatableUsers(): array
    {
        if ($this->isImpersonating()) {
            return [];
        }

        $user = $this->getCurrentUser();
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0 || $this->impersonationService === null) {
            return [];
        }

        return $this->impersonationService->getSwitchableUsersFor($userId);
    }

    /**
     * @return array<int, array{id: int, username: string, email: string, is_superuser: bool, label: string}>
     */
    #[AsTwigFunction('user_impersonation_targets')]
    public function getUserImpersonationTargets(int $userId): array
    {
        if ($userId <= 0 || $this->impersonationService === null) {
            return [];
        }

        $targetIds = $this->impersonationService->getGrantsForUser($userId);

        return $targetIds !== [] ? $this->impersonationService->findUsersByIds($targetIds) : [];
    }

    /**
     * @return array<int, array{id: int, username: string, email: string, is_superuser: bool, label: string}>
     */
    #[AsTwigFunction('user_impersonation_sources')]
    public function getUserImpersonationSources(int $targetUserId): array
    {
        if ($targetUserId <= 0 || $this->impersonationService === null) {
            return [];
        }

        return $this->impersonationService->getActorsForTargetUser($targetUserId);
    }

    /** {@inheritdoc} */
    public function getGlobals(): array
    {
        return [
            'active_theme'      => $this->getActiveTheme(),
            'active_theme_mode' => $this->getActiveThemeMode(),
            'user_ui_mode'      => $this->getUserUiMode(),
            'active_font_size'  => $this->getActiveFontSize(),
        ];
    }

    public function getExplicitActiveTheme(): ?string
    {
        $tier = UiPreferencesContract::resolveTier($this->boundRequest, $this->session);
        $candidates = [
            $this->requestQueryParams['theme'] ?? ($this->requestQueryParams['ui_theme'] ?? null),
            $this->session?->get(UiPreferencesContract::SESSION_THEME),
            UiPreferencesContract::readTierCookie(
                $this->requestCookieParams,
                UiPreferencesContract::COOKIE_THEME,
                $tier
            ),
        ];
        foreach ($candidates as $raw) {
            if (is_string($raw) && trim($raw) !== '' && UiPreferencesContract::isValidTheme($raw, $tier)) {
                return strtolower(trim($raw));
            }
        }

        return null;
    }

    public function getActiveTheme(): string
    {
        $tier = UiPreferencesContract::resolveTier();

        return UiPreferencesContract::resolveTheme(
            $this->requestQueryParams['theme'] ?? ($this->requestQueryParams['ui_theme'] ?? null),
            $this->session?->get(UiPreferencesContract::SESSION_THEME),
            UiPreferencesContract::readTierCookie(
                $this->requestCookieParams,
                UiPreferencesContract::COOKIE_THEME,
                $tier
            ),
        );
    }

    public function getActiveThemeMode(): string
    {
        $tier = UiPreferencesContract::resolveTier();

        return UiPreferencesContract::resolveThemeMode(
            $this->requestQueryParams['theme_mode'] ?? null,
            $this->session?->get(UiPreferencesContract::SESSION_THEME_MODE),
            UiPreferencesContract::readTierCookie(
                $this->requestCookieParams,
                UiPreferencesContract::COOKIE_THEME_MODE,
                $tier
            ),
        );
    }

    public function getActiveFontSize(): string
    {
        $tier = UiPreferencesContract::resolveTier();

        return UiPreferencesContract::resolveFontSize(
            $this->requestQueryParams['font_size'] ?? null,
            $this->session?->get(UiPreferencesContract::SESSION_FONT_SIZE),
            UiPreferencesContract::readTierCookie(
                $this->requestCookieParams,
                UiPreferencesContract::COOKIE_FONT_SIZE,
                $tier
            ),
        );
    }

    #[AsTwigFunction('user_ui_mode')]
    public function getUserUiMode(): string
    {
        return UiModeResolver::resolve($this->boundRequest, $this->session);
    }

    #[AsTwigFunction('is_mobile_mode')]
    public function isMobileMode(): bool
    {
        return $this->getUserUiMode() === UiModeResolver::MODE_MOBILE;
    }

    #[AsTwigFunction('is_tablet_mode')]
    public function isTabletMode(): bool
    {
        return $this->getUserUiMode() === UiModeResolver::MODE_TABLET;
    }

    #[AsTwigFunction('is_desktop_mode')]
    public function isDesktopMode(): bool
    {
        $mode = $this->getUserUiMode();

        return $mode === UiModeResolver::MODE_DESKTOP || $mode === UiModeResolver::MODE_STANDARD;
    }
}
