<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Template\Application\Service\TierShellTemplateResolver;
use App\Core\Theme\Application\Http\UiPreferencesHttpAdapter;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Theme\Presentation\Dto\SwitchThemeRequestDto;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Theme Switch Web Controller.
 *
 * Handles runtime switching between active tier shell templates (Tabler, WCAG, Storefront, imported shells),
 * enforcing strict per-tier theme allowlists and trusted-proxy HTTPS cookie security.
 *
 * @package App\Core\Theme\Presentation\Web
 */
final readonly class ThemeSwitchWebController
{
    private const string ROUTE_DASHBOARD = '/dashboard';
    private const string COOKIE_KEY = UiPreferencesContract::COOKIE_THEME;
    private const string SESSION_KEY = UiPreferencesContract::SESSION_THEME;

    private RequestValidationService $validator;
    private TrustedDomainService $trustedDomains;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?SessionInterface $session = null,
        private ?TierShellTemplateResolver $shellResolver = null,
        ?RequestValidationService $validator = null,
        ?TrustedDomainService $trustedDomains = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
        $this->trustedDomains = $trustedDomains ?? new TrustedDomainService();
    }

    /**
     * Switches active theme within the active tier's allowlist, persists preference, and redirects safely.
     */
    public function switchTheme(ServerRequestInterface $request): ResponseInterface
    {
        $tier = UiPreferencesHttpAdapter::resolveTier($request, $this->session);
        if ($this->shellResolver !== null) {
            UiPreferencesContract::registerTierAllowedThemes($tier, $this->shellResolver->resolveAllowedThemeSlugs());
        }
        $validation = $this->validator->validateRequest($request, SwitchThemeRequestDto::class);
        $dto = $validation->isValid() ? $validation->getDto() : null;
        $rawTheme = $dto instanceof SwitchThemeRequestDto ? ($dto->theme ?? $dto->uiTheme) : null;
        $validTheme = UiPreferencesContract::resolveThemeForTier($tier, $rawTheme);

        if ($this->session !== null && $this->session->isActive()) {
            $this->session->set(self::SESSION_KEY, $validTheme);
            $staffUserId = (int) ($this->session->get('user_id') ?? 0);
            $cmsCustomerId = (int) ($this->session->get('cms_customer_id') ?? 0);
            if ($staffUserId > 0 && $this->shellResolver !== null) {
                $this->shellResolver->saveUserPreferredTemplate($staffUserId, $validTheme);
            } elseif ($cmsCustomerId > 0 && $this->shellResolver !== null) {
                $this->shellResolver->saveCmsCustomerPreferredTemplate($cmsCustomerId, $validTheme);
            }
        }

        $explicitReturn = $dto instanceof SwitchThemeRequestDto ? trim((string) ($dto->returnUrl ?? '')) : '';
        $target = ($explicitReturn !== '' && SafeRedirectPathNormalizer::isSafe($explicitReturn))
            ? $explicitReturn
            : $this->resolveRefererRedirect($request, $tier);
        $response = $this->responseFactory->createResponse(302)->withHeader('Location', $target);
        if ($request->getAttribute('storefront_deny_pref_cookies') === true) {
            return $response;
        }

        return $response->withAddedHeader(
            'Set-Cookie',
            UiPreferencesContract::buildSetCookieHeader(
                self::COOKIE_KEY,
                $validTheme,
                ClientIpResolver::isHttps($request),
                tier: $tier,
            )
        );
    }

    private function resolveRefererRedirect(ServerRequestInterface $request, string $tier = 'panel'): string
    {
        $fallback = $tier === 'cms' ? '/cms' : self::ROUTE_DASHBOARD;
        $resolvedHost = ClientIpResolver::fromEnvironment()->resolveHost($request);
        $trustedHost = ($resolvedHost !== '' && $this->trustedDomains->isHostTrusted($resolvedHost))
            ? $resolvedHost
            : '';
        $target = SafeRedirectPathNormalizer::normalizeReferer(
            $request->getHeaderLine('Referer'),
            $trustedHost,
            $fallback
        );

        return str_contains($target, '/login') ? $fallback : $target;
    }
}
