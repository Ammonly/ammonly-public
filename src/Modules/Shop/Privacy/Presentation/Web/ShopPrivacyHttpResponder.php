<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Privacy\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Newsletter\Application\DTO\ShopNewsletterCustomerPreferencesDto;
use App\Modules\Shop\Privacy\Application\DTO\ShopPrivacyClearDto;
use App\Modules\Shop\Privacy\Application\DTO\ShopPrivacyConsentDto;
use App\Modules\Shop\Privacy\Application\DTO\ShopPrivacyPreferencesDto;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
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
 * @package App\Modules\Shop\Privacy\Presentation\Web
 */
final readonly class ShopPrivacyHttpResponder
{
    private const string CACHE_CONTROL_PRIVATE = 'no-store, no-cache, must-revalidate, private';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?RequestValidationService $validator = null,
        private ?ShopCatalogService $catalogService = null,
        private ?ShopCartService $cartService = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?StorefrontConfigService $configService = null,
        private ?ShopCustomerAccountService $customerService = null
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
     * @return ValidationResult<ShopPrivacyConsentDto>
     */
    public function validateConsentDto(ServerRequestInterface $request): ValidationResult
    {
        return ($this->validator ?? new RequestValidationService())
            ->validateRequest($request, ShopPrivacyConsentDto::class);
    }

    /**
     * @return ValidationResult<ShopPrivacyPreferencesDto>
     */
    public function validatePreferencesDto(ServerRequestInterface $request): ValidationResult
    {
        return ($this->validator ?? new RequestValidationService())
            ->validateRequest($request, ShopPrivacyPreferencesDto::class);
    }

    /**
     * @return ValidationResult<ShopPrivacyClearDto>
     */
    public function validateClearDto(ServerRequestInterface $request): ValidationResult
    {
        return ($this->validator ?? new RequestValidationService())
            ->validateRequest($request, ShopPrivacyClearDto::class);
    }

    /**
     * @return ValidationResult<ShopNewsletterCustomerPreferencesDto>
     */
    public function validateNewsletterPreferencesDto(ServerRequestInterface $request): ValidationResult
    {
        return ($this->validator ?? new RequestValidationService())
            ->validateRequest($request, ShopNewsletterCustomerPreferencesDto::class);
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
                new \App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy(),
                $visitorCtx
            )
            : [];
        $customer = $vars['customer'] ?? StorefrontWebContextHelper::resolveCustomer(
            $request,
            $this->sessionManager,
            $this->session,
            $this->customerService
        );
        $themeMode = StorefrontThemeModeResolver::resolveThemeMode($request, 'dark', $this->session);

        $baseContext = [
            'current_locale' => $locale,
            'categories'     => $categories,
            'cart_count'     => $cartCount,
            'customer'       => $customer,
            'theme_mode'     => $themeMode,
            'style_config'   => ['theme_mode' => $themeMode],
            'storefront_config' => ($this->configService ?? new StorefrontConfigService())->toTwigArray($locale),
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
