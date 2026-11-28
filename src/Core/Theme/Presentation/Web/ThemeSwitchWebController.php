<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Template\Application\Service\TierShellTemplateResolver;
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
 * Handles runtime switching between active tier shell templates (Tabler, WCAG, Storefront, imported Joomla 6),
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
        $tier = UiPreferencesContract::resolveTier($request, $this->session);
        $validation = $this->validator->validateRequest($request, SwitchThemeRequestDto::class);
        $dto = $validation->isValid() ? $validation->getDto() : null;
        $rawTheme = $dto instanceof SwitchThemeRequestDto ? ($dto->theme ?? $dto->uiTheme) : null;
        $validTheme = UiPreferencesContract::resolveThemeForTier($tier, $rawTheme);

        if ($this->session !== null && $this->session->isActive()) {
            $this->session->set(self::SESSION_KEY, $validTheme);
            $userId = (int) ($this->session->get('user_id') ?? ($this->session->get('shop_customer_id') ?? 0));
            if ($userId > 0 && $this->shellResolver !== null) {
                $this->shellResolver->saveUserPreferredTemplate($userId, $validTheme);
            }
        }

        $cookieHeader = UiPreferencesContract::buildSetCookieHeader(
            self::COOKIE_KEY,
            $validTheme,
            ClientIpResolver::isHttps($request),
            tier: $tier,
        );

        $explicitReturn = $dto instanceof SwitchThemeRequestDto ? trim((string) ($dto->returnUrl ?? '')) : '';
        $target = ($explicitReturn !== '' && SafeRedirectPathNormalizer::isSafe($explicitReturn))
            ? $explicitReturn
            : $this->resolveRefererRedirect($request);

        return $this->responseFactory->createResponse(302)
            ->withHeader('Location', $target)
            ->withAddedHeader('Set-Cookie', $cookieHeader);
    }

    private function resolveRefererRedirect(ServerRequestInterface $request): string
    {
        $resolvedHost = ClientIpResolver::fromEnvironment()->resolveHost($request);
        $trustedHost = ($resolvedHost !== '' && $this->trustedDomains->isHostTrusted($resolvedHost))
            ? $resolvedHost
            : '';
        $target = SafeRedirectPathNormalizer::normalizeReferer(
            $request->getHeaderLine('Referer'),
            $trustedHost,
            self::ROUTE_DASHBOARD
        );

        return str_contains($target, '/login') ? self::ROUTE_DASHBOARD : $target;
    }
}
