<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csrf;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Error\ErrorResponseRenderer;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Content-negotiated CSRF failure & expired-session recovery responder.
 *
 * Replaces raw `text/plain` 403 dead-ends on standard browser HTML form submissions with:
 * - Structured JSON `403` (`CSRF_TOKEN_INVALID`) for HTMX, `Accept: application/json`, and `/api/*` routes,
 * - `303 See Other` redirect to `<tier>/login?error=session_expired` for `/login` form submissions,
 * - `303 See Other` redirect to the tier home/login path when `/logout` is submitted without an active session,
 * - Localized, Tabler-styled HTML `403` recovery page with a `SafeRedirectPathNormalizer`-validated reload link
 *   for standard `Accept: text/html` browser form submissions.
 */
final readonly class CsrfForbiddenResponseRenderer
{
    private const string LOGIN_PATH = '/login';
    private const string LOGOUT_PATH = '/logout';
    private const string PLAIN_MESSAGE = 'Forbidden: Invalid or missing CSRF token.';

    private TrustedDomainService $trustedDomains;
    private string $translationsRoot;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        ?TrustedDomainService $trustedDomains = null,
        ?string $translationsRoot = null,
    ) {
        $this->trustedDomains = $trustedDomains ?? new TrustedDomainService();
        $this->translationsRoot = $translationsRoot ?? dirname(__DIR__, 4) . '/resources/translations';
    }

    public function isUnauthenticatedLogoutRequest(
        ServerRequestInterface $request,
        bool $hasAuthenticatedActor,
    ): bool {
        if ($hasAuthenticatedActor || $this->isJsonOrHtmxRequest($request)) {
            return false;
        }
        $path = $request->getUri()->getPath();

        return $path === self::LOGOUT_PATH || str_ends_with($path, self::LOGOUT_PATH);
    }

    public function render(
        ServerRequestInterface $request,
        bool $hasAuthenticatedActor = false,
        ?SessionInterface $session = null,
    ): ResponseInterface {
        if ($this->isJsonOrHtmxRequest($request)) {
            return (new ApiJsonResponder($this->responseFactory))->error(
                self::PLAIN_MESSAGE,
                403,
                null,
                'CSRF_TOKEN_INVALID',
                $request
            );
        }

        $redirect = $this->resolveAuthRedirectResponse($request, $hasAuthenticatedActor);
        if ($redirect !== null) {
            return $redirect;
        }

        return str_contains(strtolower($request->getHeaderLine('Accept')), 'text/html')
            ? $this->renderThemedHtml403($request, $hasAuthenticatedActor, $session)
            : $this->renderPlainText403();
    }

    private function resolveAuthRedirectResponse(
        ServerRequestInterface $request,
        bool $hasAuthenticatedActor,
    ): ?ResponseInterface {
        $path = $request->getUri()->getPath();
        if ($path === self::LOGIN_PATH || str_ends_with($path, self::LOGIN_PATH)) {
            $safeTarget = SafeRedirectPathNormalizer::isSafe($path) ? $path : self::LOGIN_PATH;
            if ($safeTarget === self::LOGIN_PATH) {
                $safeTarget = $this->resolveTierLoginPath($request);
            }

            return $this->responseFactory->createResponse(303)
                ->withHeader('Location', $safeTarget . '?error=session_expired');
        }

        if ($this->isUnauthenticatedLogoutRequest($request, $hasAuthenticatedActor)) {
            $target = $this->resolveLogoutRecoveryTarget($request, $path);

            return $this->responseFactory->createResponse(303)
                ->withHeader('Location', $target)
                ->withHeader('Clear-Site-Data', '"storage"');
        }

        return null;
    }

    private function renderPlainText403(): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(403);
        $response->getBody()->write(self::PLAIN_MESSAGE);

        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    private function isJsonOrHtmxRequest(ServerRequestInterface $request): bool
    {
        $lowAccept = strtolower($request->getHeaderLine('Accept'));
        $lowPath = strtolower($request->getUri()->getPath());

        return $request->hasHeader('HX-Request')
            || str_contains($lowAccept, 'application/json')
            || str_starts_with($lowPath, '/api/')
            || preg_match('#^/[a-z][a-z0-9_-]{1,23}/api(?:/|$)#', $lowPath) === 1;
    }

    private function renderThemedHtml403(
        ServerRequestInterface $request,
        bool $hasAuthenticatedActor,
        ?SessionInterface $session,
    ): ResponseInterface {
        $locale = $this->resolveLocale($request, $session);
        $labels = $this->loadLabels($locale);
        $returnHref = htmlspecialchars(
            $this->resolveSafeReturnUrl($request, $hasAuthenticatedActor),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
        $safeLang = htmlspecialchars($locale, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $badge = htmlspecialchars($labels['badge'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = htmlspecialchars($labels['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = htmlspecialchars($labels['body'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $cta = htmlspecialchars($labels['cta'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = '<!DOCTYPE html><html lang="' . $safeLang . '"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>' . $badge . ' &mdash; ' . $title . '</title>'
            . '<link rel="stylesheet" href="/assets/vendor/tabler/tabler.min.css">'
            . '<link rel="stylesheet" href="/assets/css/tabler-custom.css"></head>'
            . '<body class="d-flex flex-column justify-content-center align-items-center min-vh-100 bg-light p-3">'
            . '<main class="container container-tight"><article class="card p-4 shadow-sm text-center">'
            . '<div class="mb-2"><span class="badge bg-warning-subtle text-warning fw-bold">'
            . $badge . '</span></div>'
            . '<h1 class="h3 mb-2">' . $title . '</h1>'
            . '<p class="text-secondary mb-4">' . $body . '</p>'
            . '<div><a href="' . $returnHref . '" class="btn btn-primary">' . $cta . '</a></div>'
            . '</article></main></body></html>';

        $response = $this->responseFactory->createResponse(403)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        foreach (ErrorResponseRenderer::securityHeaders() as $headerName => $headerValue) {
            $response = $response->withHeader($headerName, $headerValue);
        }
        $response->getBody()->write($html);

        return $response;
    }

    private function resolveSafeReturnUrl(ServerRequestInterface $request, bool $hasAuthenticatedActor): string
    {
        $fallback = $this->resolveFallbackReturnPath($request, $hasAuthenticatedActor);
        $explicitReturn = $this->extractSafeBodyReturnUrl($request, $fallback);
        if ($explicitReturn !== null) {
            return $explicitReturn;
        }

        $referer = trim($request->getHeaderLine('Referer'));
        if (str_starts_with($referer, '/')) {
            return $referer === '/' ? '/' : SafeRedirectPathNormalizer::normalize($referer, $fallback);
        }

        $resolvedHost = ClientIpResolver::fromEnvironment()->resolveHost($request);
        $trustedHost = ($resolvedHost !== '' && $this->trustedDomains->isHostTrusted($resolvedHost))
            ? $resolvedHost
            : 'untrusted-host.invalid';

        return SafeRedirectPathNormalizer::normalizeReferer($referer, $trustedHost, $fallback);
    }

    private function extractSafeBodyReturnUrl(ServerRequestInterface $request, string $fallback): ?string
    {
        $parsedBody = $request->getParsedBody();
        if (!is_array($parsedBody) || !is_string($parsedBody['return_url'] ?? null)) {
            return null;
        }

        $candidate = trim($parsedBody['return_url']);
        if ($candidate === '/') {
            return '/';
        }

        return ($candidate !== '' && SafeRedirectPathNormalizer::isSafe($candidate))
            ? SafeRedirectPathNormalizer::normalize($candidate, $fallback)
            : null;
    }

    private function resolveFallbackReturnPath(ServerRequestInterface $request, bool $hasAuthenticatedActor): string
    {
        $tier = $this->resolveRequestTier($request);
        if ($tier !== null && $tier->hasCapability('cms')) {
            return $this->resolveCmsHomePath($request, $tier);
        }
        if (!$hasAuthenticatedActor) {
            return $this->resolveTierLoginPath($request);
        }

        return $tier !== null ? ('/' . $tier->folderName() . '/dashboard') : '/dashboard';
    }

    private function resolveLogoutRecoveryTarget(ServerRequestInterface $request, string $path): string
    {
        $tier = $this->resolveRequestTier($request);
        if (str_contains(strtolower($path), '/account/logout') || ($tier !== null && $tier->hasCapability('cms'))) {
            return $this->resolveCmsHomePath($request, $tier ?? AppTier::cms());
        }

        return $this->resolveTierLoginPath($request);
    }

    private function resolveCmsHomePath(ServerRequestInterface $request, AppTier $cmsTier): string
    {
        $path = $request->getUri()->getPath();
        $prefix = '/' . $cmsTier->folderName();
        $baseAttr = trim((string) $request->getAttribute('base_path', ''), '/');
        if ($path === $prefix || str_starts_with($path, $prefix . '/') || $baseAttr === $cmsTier->folderName()) {
            return $prefix;
        }

        $baseUri = $cmsTier->baseUri();

        return $baseUri !== '' ? $baseUri : '/';
    }

    private function resolveTierLoginPath(ServerRequestInterface $request): string
    {
        $tier = $this->resolveRequestTier($request);

        return $tier !== null
            ? ('/' . $tier->folderName() . self::LOGIN_PATH)
            : self::LOGIN_PATH;
    }

    private function resolveRequestTier(ServerRequestInterface $request): ?AppTier
    {
        $fromAttributes = $this->resolveTierFromRequestAttributes($request);
        if ($fromAttributes !== null) {
            return $fromAttributes;
        }

        $pathTier = UiPreferencesContract::extractTierFromPath($request->getUri()->getPath());

        return $pathTier !== null ? AppTier::tryFromProfile($pathTier) : AppTier::tryFromConfiguredProfile();
    }

    private function resolveTierFromRequestAttributes(ServerRequestInterface $request): ?AppTier
    {
        $resolved = null;
        foreach (['request_tier', 'app_tier', 'tier', 'active_tier'] as $attrKey) {
            $attr = $request->getAttribute($attrKey);
            $candidate = $attr instanceof AppTier ? $attr : null;
            if ($candidate === null && is_string($attr) && $attr !== '') {
                $candidate = AppTier::tryFromProfile($attr);
            }
            if ($candidate !== null) {
                $resolved = $candidate;
                break;
            }
        }
        if ($resolved !== null) {
            return $resolved;
        }

        $basePath = strtolower(trim((string) $request->getAttribute('base_path', ''), '/'));

        return $basePath !== '' ? AppTier::tryFromProfile($basePath) : null;
    }

    private function resolveLocale(ServerRequestInterface $request, ?SessionInterface $session): string
    {
        $candidates = [
            $request->getAttribute('active_locale'),
            $request->getAttribute('storefront_locale'),
            ($session !== null && $session->isActive()) ? $session->get('app_locale') : null,
        ];
        $resolvedTier = $this->resolveRequestTier($request);
        $tierSlug = $resolvedTier !== null ? $resolvedTier->value : UiPreferencesContract::DEFAULT_TIER;
        $candidates[] = UiPreferencesContract::readTierCookie(
            $request->getCookieParams(),
            UiPreferencesContract::COOKIE_LOCALE,
            $tierSlug
        );
        foreach ($candidates as $raw) {
            $clean = is_string($raw) ? strtolower(trim($raw)) : '';
            if (preg_match('/\A[a-z]{2}\z/', $clean) === 1 && $this->hasAuthCatalog($clean)) {
                return $clean;
            }
        }

        foreach (explode(',', $request->getHeaderLine('Accept-Language')) as $segment) {
            $primary = strtolower(trim(explode('-', explode(';', $segment)[0])[0]));
            if (preg_match('/\A[a-z]{2}\z/', $primary) === 1 && $this->hasAuthCatalog($primary)) {
                return $primary;
            }
        }

        return 'en';
    }

    private function hasAuthCatalog(string $locale): bool
    {
        return SafeStoragePathResolver::resolve($this->translationsRoot, $locale . '/auth.php') !== null;
    }

    /** @return array{badge: string, title: string, body: string, cta: string} */
    private function loadLabels(string $locale): array
    {
        $defaults = [
            'badge' => '403 Forbidden',
            'title' => 'Session expired or invalid security token',
            'body'  => 'Your session expired while this page was open, or the submitted security token is no longer '
                . 'valid. Return to the previous page to reload the form and try again.',
            'cta'   => 'Return and reload',
        ];
        $catalogFile = SafeStoragePathResolver::resolve($this->translationsRoot, $locale . '/auth.php');
        if ($catalogFile === null) {
            return $defaults;
        }
        $catalog = (static fn(string $p): mixed => require $p)($catalogFile);
        if (!is_array($catalog)) {
            return $defaults;
        }

        return [
            'badge' => is_string($catalog['csrf_forbidden_badge'] ?? null)
                ? $catalog['csrf_forbidden_badge']
                : $defaults['badge'],
            'title' => is_string($catalog['csrf_session_expired_title'] ?? null)
                ? $catalog['csrf_session_expired_title']
                : $defaults['title'],
            'body'  => is_string($catalog['csrf_session_expired_body'] ?? null)
                ? $catalog['csrf_session_expired_body']
                : $defaults['body'],
            'cta'   => is_string($catalog['csrf_session_expired_cta'] ?? null)
                ? $catalog['csrf_session_expired_cta']
                : $defaults['cta'],
        ];
    }
}
