<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Controller;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\DTO\GuestUiPreferencesDto;
use App\Core\Translation\Domain\Repository\LanguageRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Guest-Plane Pre-Authentication UI Bootstrap & Preferences Controller.
 *
 * Serves login-screen branding/locale bootstrap (`GET /api/v1/guest/ui/bootstrap`),
 * health check (`GET /api/v1/guest/health`), and pre-login theme (`light|dark|wcag`) /
 * locale switching (`POST /api/v1/guest/ui/preferences`) persisted strictly in
 * pre-auth session and `SameSite=Lax` cookies (zero database user mutations).
 *
 * @package App\Core\Api\Presentation\Controller
 */
final readonly class GuestPreAuthPreferencesApiController
{
    use ApiResponseTrait;

    private const array ALLOWED_THEMES = ['light', 'dark', 'wcag'];
    private const array DEFAULT_LOCALES = ['en', 'en-US', 'pl', 'pl-PL'];

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?SessionInterface $session = null,
        private ?LanguageRepositoryInterface $languageRepository = null,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
    }

    public function health(): ResponseInterface
    {
        return $this->jsonSuccess($this->responseFactory, [
            'plane'  => 'guest',
            'status' => 'ok',
        ]);
    }

    public function bootstrap(ServerRequestInterface $request): ResponseInterface
    {
        $allowedLocales = $this->resolveAllowedLocales();
        $cookies = $request->getCookieParams();
        $theme = (string) ($this->session?->get('guest_theme') ?? $cookies['ammonly_theme'] ?? 'light');
        $locale = (string) ($this->session?->get('locale') ?? $cookies['ammonly_locale'] ?? 'en-US');

        return $this->jsonSuccess($this->responseFactory, [
            'theme'             => in_array($theme, self::ALLOWED_THEMES, true) ? $theme : 'light',
            'locale'            => in_array($locale, $allowedLocales, true) ? $locale : 'en-US',
            'supported_themes'  => self::ALLOWED_THEMES,
            'supported_locales' => $allowedLocales,
        ]);
    }

    public function updatePreferences(ServerRequestInterface $request): ResponseInterface
    {
        $allowedLocales = $this->resolveAllowedLocales();
        $val = $this->validationService->validateRequest($request, GuestUiPreferencesDto::class);
        $dto = $val->dto instanceof GuestUiPreferencesDto ? $val->dto : new GuestUiPreferencesDto();
        $rawTheme = $dto->theme !== null ? strtolower(trim($dto->theme)) : null;
        $rawLocale = $dto->locale !== null ? trim($dto->locale) : null;

        if ($rawTheme !== null && !in_array($rawTheme, self::ALLOWED_THEMES, true)) {
            return $this->jsonError(
                $this->responseFactory,
                'Invalid theme value; allowed: light, dark, wcag.',
                422
            );
        }
        if ($rawLocale !== null && !in_array($rawLocale, $allowedLocales, true)) {
            return $this->jsonError(
                $this->responseFactory,
                'Unsupported locale identifier.',
                422
            );
        }

        if ($rawTheme !== null) {
            $this->session?->set('guest_theme', $rawTheme);
        }
        if ($rawLocale !== null) {
            $this->session?->set('locale', $rawLocale);
        }

        $response = $this->jsonSuccess($this->responseFactory, [
            'theme'  => $rawTheme ?? (string) ($this->session?->get('guest_theme') ?? 'light'),
            'locale' => $rawLocale ?? (string) ($this->session?->get('locale') ?? 'en-US'),
        ]);

        $secureAttr = $this->isSecureRequest($request) ? '; Secure' : '';
        if ($rawTheme !== null) {
            $response = $response->withAddedHeader(
                'Set-Cookie',
                sprintf('ammonly_theme=%s; Path=/; Max-Age=31536000; SameSite=Lax%s', $rawTheme, $secureAttr)
            );
        }
        if ($rawLocale !== null) {
            $response = $response->withAddedHeader(
                'Set-Cookie',
                sprintf('ammonly_locale=%s; Path=/; Max-Age=31536000; SameSite=Lax%s', $rawLocale, $secureAttr)
            );
        }

        return $response;
    }

    /** @return list<string> */
    private function resolveAllowedLocales(): array
    {
        if ($this->languageRepository === null) {
            return self::DEFAULT_LOCALES;
        }
        $rows = $this->languageRepository->getActiveLanguages();
        $dynamic = [];
        foreach ($rows as $row) {
            foreach ([(string) ($row['code'] ?? ''), (string) ($row['locale'] ?? '')] as $raw) {
                $norm = str_replace('_', '-', trim($raw));
                if ($norm !== '') {
                    $dynamic[] = $norm;
                    $dynamic[] = explode('-', $norm)[0];
                }
            }
        }

        return $dynamic !== []
            ? array_values(array_unique(array_merge(self::DEFAULT_LOCALES, $dynamic)))
            : self::DEFAULT_LOCALES;
    }

    private function isSecureRequest(ServerRequestInterface $request): bool
    {
        return \App\Core\Security\Http\ClientIpResolver::isHttps($request);
    }
}
