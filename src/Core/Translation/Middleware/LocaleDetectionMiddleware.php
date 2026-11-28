<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Translation\Application\Context\LocaleContext;
use App\Core\Translation\Domain\Contract\LocaleContextInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Locale Detection Middleware.
 *
 * Resolves user locale from session, authenticated identity, or Accept-Language header.
 *
 * @package App\Core\Translation\Middleware
 */
final readonly class LocaleDetectionMiddleware implements MiddlewareInterface
{
    /** @var string Session storage key for selected locale. */
    public const string SESSION_KEY = 'app_locale';

    /**
     * LocaleDetectionMiddleware constructor.
     *
     * @param LocaleContextInterface $localeContext Locale context manager.
     * @param TranslatorInterface $translator Yii3 translator service.
     * @param SessionInterface $session Session interface.
     */
    public function __construct(
        private LocaleContextInterface $localeContext,
        private TranslatorInterface $translator,
        private SessionInterface $session
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $resolvedLocale = $this->resolveLocale($request);
        $this->localeContext->setLocale($resolvedLocale);
        $this->translator->setLocale($this->localeContext->getLocale());

        return $handler->handle($request);
    }

    /**
     * Resolves target locale in priority order: Session -> Auth -> Accept-Language -> Default.
     *
     * @param ServerRequestInterface $request HTTP server request.
     * @return string Resolved locale code.
     */
    private function resolveLocale(ServerRequestInterface $request): string
    {
        return $this->resolveQueryLocale($request)
            ?? $this->resolveSessionLocale()
            ?? $this->resolveCookieLocale($request)
            ?? $this->resolveHeaderOrDefault($request);
    }

    private function resolveCookieLocale(ServerRequestInterface $request): ?string
    {
        $tier = UiPreferencesContract::resolveTier($request, $this->session);
        $cookies = $request->getCookieParams();
        $cookieLocale = UiPreferencesContract::readTierCookie($cookies, UiPreferencesContract::COOKIE_LOCALE, $tier);
        if (is_string($cookieLocale) && $cookieLocale !== '' && $this->localeContext->isValidLocale($cookieLocale)) {
            if ($this->session->isActive()) {
                $this->session->set(self::SESSION_KEY, $cookieLocale);
            }
            return $cookieLocale;
        }

        return null;
    }

    private function resolveQueryLocale(ServerRequestInterface $request): ?string
    {
        $queryParams = $request->getQueryParams();
        $queryLocale = strtolower(trim((string) ($queryParams['lang'] ?? $queryParams['locale'] ?? '')));
        if ($queryLocale !== '' && $this->localeContext->isValidLocale($queryLocale)) {
            if ($this->session->isActive()) {
                $this->session->set(self::SESSION_KEY, $queryLocale);
            }
            return $queryLocale;
        }

        return null;
    }

    private function resolveSessionLocale(): ?string
    {
        if ($this->session->isActive()) {
            $sessionLocale = (string) $this->session->get(self::SESSION_KEY, '');
            if ($sessionLocale !== '' && $this->localeContext->isValidLocale($sessionLocale)) {
                return $sessionLocale;
            }
        }

        return null;
    }

    private function resolveHeaderOrDefault(ServerRequestInterface $request): string
    {
        $acceptHeader = $request->getHeaderLine('Accept-Language');
        if ($acceptHeader !== '') {
            $detected = $this->detectFromAcceptHeader($acceptHeader);
            if ($detected !== null) {
                if ($this->session->isActive()) {
                    $this->session->set(self::SESSION_KEY, $detected);
                }
                return $detected;
            }
        }

        return LocaleContext::DEFAULT_LOCALE;
    }

    /**
     * Parses and matches Accept-Language header against active languages.
     *
     * @param string $header Raw Accept-Language header value.
     * @return string|null Matching active language code or null.
     */
    private function detectFromAcceptHeader(string $header): ?string
    {
        $activeLanguages = $this->localeContext->getActiveLanguages();
        $parts = explode(',', $header);

        foreach ($parts as $part) {
            $langTag = trim(explode(';', $part)[0]);
            $primaryLang = strtolower(explode('-', $langTag)[0]);

            if (isset($activeLanguages[$primaryLang])) {
                return $primaryLang;
            }
        }

        return null;
    }
}
