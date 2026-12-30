<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Template\Application\Service\UserLoginTemplateSyncService;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Theme\Infrastructure\Twig\ThemeAwareFilesystemLoader;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Closure;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Twig\Error\Error as TwigError;
use Yiisoft\Session\SessionInterface;

/**
 * Centralized Twig render recovery guard for visitor-selected child/imported shell themes.
 *
 * When rendering a route with a non-default theme override throws `Twig\Error\Error`, logs the failure
 * with a correlation reference ID, clears the faulty theme from loader, session, DB preference, and cookies,
 * and retries rendering once using the tier's default active shell template.
 */
final readonly class ThemeRenderFallbackService
{
    private const array THEME_QUERY_KEYS = [
        'theme', 'ui_theme', 'preview_template_id', 'preview_theme', 'pv_token',
    ];

    /**
     * @param (Closure(ServerRequestInterface): ?int)|null $customerIdResolver
     * @param list<string>                                 $extraThemeCookies
     */
    public function __construct(
        private ?TwigEnvironment $twig = null,
        private ?SessionInterface $session = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        private ?PDO $pdo = null,
        private string $tier = 'cms',
        private ?Closure $customerIdResolver = null,
        private array $extraThemeCookies = [],
    ) {
    }

    /**
     * @param Closure(ServerRequestInterface): ?ResponseInterface $renderCallback
     */
    public function executeWithFallback(
        ServerRequestInterface $request,
        Closure $renderCallback,
    ): ?ResponseInterface {
        try {
            return $renderCallback($request);
        } catch (TwigError $e) {
            if (!$this->hasRecoverableThemeOverride($request)) {
                throw $e;
            }

            $cleanRequest = $this->resetFaultyThemeOverride($request, $e);
            $retryResponse = $renderCallback($cleanRequest);

            return $retryResponse !== null
                ? $this->appendExpiredThemeCookies($request, $retryResponse)
                : null;
        }
    }

    private function hasRecoverableThemeOverride(ServerRequestInterface $request): bool
    {
        $loader = $this->twig?->getLoader();
        $hasLoaderOverride = $loader instanceof ThemeAwareFilesystemLoader && $loader->getShellSlugOverride() !== null;
        $hasAttrOverride = $request->getAttribute('storefront_theme_override') === true
            || $request->getAttribute('storefront_theme_preview') === true;
        $sessTheme = $this->readSessionTheme();
        $hasSessionOverride = $sessTheme !== null && $sessTheme !== UiPreferencesContract::DEFAULT_THEME;

        return $hasLoaderOverride
            || $hasAttrOverride
            || $hasSessionOverride
            || $this->hasRequestCookieOrQueryTheme($request)
            || $this->hasStoredDbThemeOverride($request);
    }

    private function hasRequestCookieOrQueryTheme(ServerRequestInterface $request): bool
    {
        $query = $request->getQueryParams();
        foreach (self::THEME_QUERY_KEYS as $qKey) {
            if (isset($query[$qKey]) && trim((string) $query[$qKey]) !== '') {
                return true;
            }
        }
        $cookies = $request->getCookieParams();
        foreach ($this->themeCookieNames() as $cookieName) {
            $val = isset($cookies[$cookieName]) ? strtolower(trim((string) $cookies[$cookieName])) : '';
            if ($val !== '' && $val !== UiPreferencesContract::DEFAULT_THEME) {
                return true;
            }
        }

        return false;
    }

    private function hasStoredDbThemeOverride(ServerRequestInterface $request): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        $prefix = $this->resolvePrefix();
        $defaultCode = strtolower($this->resolveDefaultShellCode());
        [$staffId, $custId] = $this->resolveAuthenticatedActorIds($request);
        $staffTpl = $staffId > 0 ? UserLoginTemplateSyncService::loadUserTemplate($this->pdo, $prefix, $staffId) : null;
        if ($staffTpl !== null && strtolower($staffTpl) !== $defaultCode) {
            return true;
        }
        $custTpl = $custId > 0
            ? UserLoginTemplateSyncService::loadCmsCustomerTemplate($this->pdo, $prefix, $custId)
            : null;

        return $custTpl !== null && strtolower($custTpl) !== $defaultCode;
    }

    private function resetFaultyThemeOverride(ServerRequestInterface $request, TwigError $e): ServerRequestInterface
    {
        $refId = bin2hex(random_bytes(6));
        error_log(sprintf(
            '[ThemeRenderFallbackService] Twig error [ref=%s] in theme override on %s; falling back to default: %s',
            $refId,
            $request->getUri()->getPath(),
            $e->getMessage()
        ));

        $loader = $this->twig?->getLoader();
        if ($loader instanceof ThemeAwareFilesystemLoader) {
            $loader->setShellSlugOverride(null);
            $loader->getThemeContext()->setActiveTheme(UiPreferencesContract::DEFAULT_THEME);
        }
        $this->templateResolver?->clearCache();

        if ($this->session !== null && $this->session->has(UiPreferencesContract::SESSION_THEME)) {
            $this->session->remove(UiPreferencesContract::SESSION_THEME);
        }
        $this->resetStoredDbThemePreferences($request);

        $cleanQuery = $request->getQueryParams();
        foreach (self::THEME_QUERY_KEYS as $qKey) {
            unset($cleanQuery[$qKey]);
        }
        $cleanCookies = $request->getCookieParams();
        foreach ($this->themeCookieNames() as $cookieName) {
            unset($cleanCookies[$cookieName]);
        }

        return $request
            ->withQueryParams($cleanQuery)
            ->withCookieParams($cleanCookies)
            ->withAttribute('storefront_theme_override', false)
            ->withAttribute('storefront_theme_preview', false);
    }

    private function resetStoredDbThemePreferences(ServerRequestInterface $request): void
    {
        if ($this->pdo === null) {
            return;
        }
        $prefix = $this->resolvePrefix();
        $defaultCode = $this->resolveDefaultShellCode();
        [$staffId, $custId] = $this->resolveAuthenticatedActorIds($request);
        if ($staffId > 0) {
            UserLoginTemplateSyncService::saveUserTemplate($this->pdo, $prefix, $staffId, $defaultCode);
        }
        if ($custId > 0) {
            UserLoginTemplateSyncService::saveCmsCustomerTemplate($this->pdo, $prefix, $custId, $defaultCode);
        }
    }

    private function appendExpiredThemeCookies(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $isHttps = ClientIpResolver::isHttps($request);
        $tierCookie = UiPreferencesContract::cookieName(UiPreferencesContract::COOKIE_THEME, $this->tier);
        $response = $response->withAddedHeader(
            'Set-Cookie',
            UiPreferencesContract::buildClearCookieHeader($tierCookie, $isHttps)
        );
        $incomingCookies = $request->getCookieParams();
        foreach ($this->extraThemeCookies as $extraName) {
            if ($extraName !== $tierCookie && array_key_exists($extraName, $incomingCookies)) {
                $response = $response->withAddedHeader(
                    'Set-Cookie',
                    UiPreferencesContract::buildClearCookieHeader($extraName, $isHttps)
                );
            }
        }

        return $response;
    }

    /** @return list<string> */
    private function themeCookieNames(): array
    {
        return array_values(array_unique([
            UiPreferencesContract::cookieName(UiPreferencesContract::COOKIE_THEME, $this->tier),
            UiPreferencesContract::COOKIE_THEME,
            ...$this->extraThemeCookies,
        ]));
    }

    private function readSessionTheme(): ?string
    {
        if ($this->session === null) {
            return null;
        }
        $raw = $this->session->get(UiPreferencesContract::SESSION_THEME);

        return is_string($raw) && trim($raw) !== '' ? strtolower(trim($raw)) : null;
    }

    /** @return array{0: int, 1: int} */
    private function resolveAuthenticatedActorIds(ServerRequestInterface $request): array
    {
        $staffId = (int) ($this->session?->get('user_id') ?? 0);
        $custId = $this->customerIdResolver !== null
            ? (int) (($this->customerIdResolver)($request) ?? 0)
            : (int) ($this->session?->get('cms_customer_id') ?? 0);

        return [$staffId, $custId];
    }

    private function resolveDefaultShellCode(): string
    {
        $row = $this->templateResolver?->getRepository()->findDefaultActiveShell();
        $code = is_array($row) ? trim((string) ($row['code'] ?? '')) : '';

        return $code !== '' ? $code : UiPreferencesContract::DEFAULT_THEME;
    }

    private function resolvePrefix(): string
    {
        return (new TierPrefixResolver())->resolveTier($this->tier)->prefix();
    }
}
