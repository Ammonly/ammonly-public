<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterCustomerPreferencesDto;
use App\Modules\Cms\Start\Settings\Application\DTO\CmsPrivacyClearDto;
use App\Modules\Cms\Start\Settings\Application\DTO\CmsPrivacyConsentDto;
use App\Modules\Cms\Start\Settings\Application\DTO\CmsPrivacyPreferencesDto;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Shared\Infrastructure\Validation\ValidationResult;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Shared PSR-7 responder, DTO validator, and Twig view-context builder for Shop privacy controllers.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Web
 */
final readonly class CmsPrivacyHttpResponder
{
    private const string CACHE_CONTROL_PRIVATE = 'no-store, no-cache, must-revalidate, private';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?RequestValidationService $validator = null,
        private ?CmsCatalogService $catalogService = null,
        private ?CmsCartService $cartService = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?CmsConfigService $configService = null,
        private ?CmsCustomerAccountService $customerService = null
    ) {
    }

    public function resolveCustomerId(ServerRequestInterface $request): ?int
    {
        return $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
    }

    public function ensureSessionActive(): bool
    {
        if ($this->session === null) {
            return false;
        }
        if (!$this->session->isActive()) {
            $this->session->open();
        }

        return $this->session->isActive();
    }

    public function wantsJsonOrFragment(ServerRequestInterface $request): bool
    {
        $xhr = strtolower($request->getHeaderLine('X-Requested-With'));
        $accept = strtolower($request->getHeaderLine('Accept'));

        return $xhr === 'xmlhttprequest' || str_contains($accept, 'application/json');
    }

    /**
     * @return ValidationResult<CmsPrivacyConsentDto>
     */
    public function validateConsentDto(ServerRequestInterface $request): ValidationResult
    {
        return ($this->validator ?? new RequestValidationService())
            ->validateRequest($request, CmsPrivacyConsentDto::class);
    }

    /**
     * @return ValidationResult<CmsPrivacyPreferencesDto>
     */
    public function validatePreferencesDto(ServerRequestInterface $request): ValidationResult
    {
        return ($this->validator ?? new RequestValidationService())
            ->validateRequest($request, CmsPrivacyPreferencesDto::class);
    }

    /**
     * @return ValidationResult<CmsPrivacyClearDto>
     */
    public function validateClearDto(ServerRequestInterface $request): ValidationResult
    {
        return ($this->validator ?? new RequestValidationService())
            ->validateRequest($request, CmsPrivacyClearDto::class);
    }

    /**
     * @return ValidationResult<CmsNewsletterCustomerPreferencesDto>
     */
    public function validateNewsletterPreferencesDto(ServerRequestInterface $request): ValidationResult
    {
        return ($this->validator ?? new RequestValidationService())
            ->validateRequest($request, CmsNewsletterCustomerPreferencesDto::class);
    }

    /**
     * @param array<string, mixed> $vars
     * @param list<string>         $cookies
     */
    public function renderHtml(
        ServerRequestInterface $request,
        string $template,
        array $vars,
        int $status = 200,
        array $cookies = []
    ): ResponseInterface {
        $locale = (string) ($request->getAttribute('storefront_locale')
            ?? ($vars['privacy']['preferences']['locale'] ?? 'pl'));
        $cartToken = (string) ($request->getCookieParams()['ammonly_cart_id'] ?? '');
        $customerId = $this->resolveCustomerId($request);
        $cartCount = $this->cartService !== null
            ? $this->cartService->getCartItemCount($cartToken, $customerId)
            : 0;
        $visitorCtx = ['is_authenticated' => $customerId !== null, 'user_id' => $customerId];
        $categories = $this->catalogService !== null
            ? $this->catalogService->filterAccessibleCategories(
                $this->catalogService->getAllCategories(),
                new \App\Core\Security\Tier\Policy\CmsViewAccessPolicy(),
                $visitorCtx
            )
            : [];
        $customer = $vars['customer'] ?? CmsWebContextHelper::resolveCustomer(
            $request,
            $this->sessionManager,
            $this->session,
            $this->customerService
        );
        $themeMode = CmsThemeModeResolver::resolveThemeMode($request, 'dark', $this->session);

        $baseContext = [
            'current_locale' => $locale,
            'categories'     => $categories,
            'cart_count'     => $cartCount,
            'customer'       => $customer,
            'theme_mode'     => $themeMode,
            'style_config'   => ['theme_mode' => $themeMode],
            'storefront_config' => ($this->configService ?? new CmsConfigService())->toTwigArray($locale),
            'visitor_context'   => [
                'is_authenticated' => $customerId !== null,
                'user_id'          => $customerId,
            ],
        ];

        $html = $this->twig->render($template, array_merge($baseContext, $vars));
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', self::CACHE_CONTROL_PRIVATE)
            ->withHeader('Pragma', 'no-cache');
        $response->getBody()->write($html);

        return $this->appendCookies($response, $cookies);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string>         $cookies
     */
    public function json(array $payload, int $status = 200, array $cookies = []): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', self::CACHE_CONTROL_PRIVATE)
            ->withHeader('Pragma', 'no-cache');
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->appendCookies($response, $cookies);
    }

    public function redirect(string $location, int $status = 302): ResponseInterface
    {
        return $this->responseFactory->createResponse($status)
            ->withHeader('Location', $location)
            ->withHeader('Cache-Control', self::CACHE_CONTROL_PRIVATE);
    }

    /**
     * @param list<string> $cookies
     */
    private function appendCookies(ResponseInterface $response, array $cookies): ResponseInterface
    {
        foreach ($cookies as $header) {
            if ($header !== '') {
                $response = $response->withAddedHeader('Set-Cookie', $header);
            }
        }

        return $response;
    }
}
