<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use App\Core\Portal\Account\Application\Service\{CmsCustomerAccountService, CmsCustomerSessionManager};
use App\Core\Commerce\Cart\Application\Service\CmsCartService;
use App\Core\Commerce\Cart\Domain\Model\Cart;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\{Category, Product};
use App\Core\Content\Pages\Application\Service\UrlRedirectService;
use App\Core\Content\Settings\Application\DTO\CmsReturnUrlDto;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Sso\Application\Service\SsoPublicProviderCatalogService;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Translation\Presentation\Twig\TwigTranslationExtension;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\TranslatorInterface;

/** Shared request/view-model helper for Tier 4 Shop storefront Web controllers. */
final class CmsWebContextHelper
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string COOKIE_CART = 'ammonly_cart_id';
    private const string FLASH_REVIEW_ERROR = 'shop_review_error';
    private const string FLASH_REVIEW_SUCCESS = 'shop_review_success';

    /** @return array<string, mixed> */
    public static function buildVisitorContext(
        ServerRequestInterface $request, ?CmsCustomerSessionManager $sessionManager,
        ?SessionInterface $session, mixed $customer = null
    ): array {
        $isCustomerObj = $customer instanceof \App\Core\Portal\Account\Domain\Model\CmsCustomer;
        $customerId = $sessionManager?->getAuthenticatedCustomerId($request, $session)
            ?? ($isCustomerObj ? $customer->id : null);
        $ctx = [
            'is_authenticated' => $customerId !== null, 'user_id' => $customerId, 'client_id' => $customerId,
            'identity_space' => 'customer', 'is_customer' => $customerId !== null,
        ];
        if ($isCustomerObj) {
            return self::enrichVisitorContextFromCustomer($ctx, $customer, $request, $sessionManager, $session);
        }
        $custData = null;
        if (is_array($customer)) {
            $custData = $customer;
        } elseif ($customerId !== null) {
            $custData = $sessionManager?->getCustomerSessionData($request, $session);
        }

        return is_array($custData) ? self::enrichVisitorContextFromArray($ctx, $custData) : $ctx;
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private static function enrichVisitorContextFromCustomer(
        array $ctx,
        \App\Core\Portal\Account\Domain\Model\CmsCustomer $customer,
        ServerRequestInterface $request,
        ?CmsCustomerSessionManager $sessionManager,
        ?SessionInterface $session,
    ): array {
        $sessionManager?->syncHydratedCustomerSnapshot($session, $customer);
        $verifiedEmail = $customer->emailVerified && !$customer->isVirtual();
        $verifiedB2b = $verifiedEmail && $customer->b2bMembershipVerified;
        $ctx['email_verified'] = $verifiedEmail;
        $ctx['is_verified_b2b'] = $verifiedB2b;
        $ctx['is_b2b'] = $verifiedB2b;
        $ctx['profile_id'] = $customer->profileId;
        $ctx['access_id'] = $customer->accessId;
        $sessSnap = $sessionManager?->getCustomerSessionData($request, $session);
        if (is_array($sessSnap) && !empty($sessSnap['company_id'])) {
            $ctx['company_id'] = (int) $sessSnap['company_id'];
        }

        return $ctx;
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $custData
     * @return array<string, mixed>
     */
    private static function enrichVisitorContextFromArray(array $ctx, array $custData): array
    {
        if (array_key_exists('email_verified', $custData)) {
            $ctx['email_verified'] = (bool) $custData['email_verified'];
        }
        if (array_key_exists('is_verified_b2b', $custData) || array_key_exists('b2b_membership_verified', $custData)) {
            $verifiedB2b = !empty($custData['is_verified_b2b']) || !empty($custData['b2b_membership_verified']);
            $ctx['is_verified_b2b'] = $verifiedB2b;
            $ctx['is_b2b'] = $verifiedB2b;
        } elseif (!empty($custData['is_b2b'])) {
            $ctx['is_b2b'] = true;
        }
        if (!empty($custData['company_id'])) {
            $ctx['company_id'] = (int) $custData['company_id'];
        }

        return $ctx;
    }

    public static function resolveCustomer(
        ServerRequestInterface $request, ?CmsCustomerSessionManager $sessionManager,
        ?SessionInterface $session, ?CmsCustomerAccountService $customerService
    ): mixed {
        $customerId = $sessionManager?->getAuthenticatedCustomerId($request, $session);
        if ($customerId === null) { return null; }
        if ($customerService === null) {
            return $sessionManager?->getCustomerSessionData($request, $session);
        }
        $cust = $customerService->getCustomer($customerId);
        $sessionManager?->syncHydratedCustomerSnapshot($session, $cust);
        return $cust;
    }

    public static function resolveActiveCart(
        ServerRequestInterface $request, ?CmsCartService $cartService,
        ?CmsCustomerSessionManager $sessionManager, ?SessionInterface $session
    ): ?Cart {
        if ($cartService === null) { return null; }

        return $cartService->findExistingCart(
            (string) ($request->getCookieParams()[self::COOKIE_CART] ?? ''),
            $sessionManager?->getAuthenticatedCustomerId($request, $session)
        );
    }

    public static function resolveCatalogPerPage(TwigEnvironment $twig): int
    {
        $cfg = $twig->getGlobals()['storefront_config'] ?? null;
        $val = is_array($cfg) ? (int) ($cfg['catalog_per_page'] ?? 12) : 12;
        return ($val >= 1 && $val <= 100) ? $val : 12;
    }

    public static function translateLabel(TwigEnvironment $twig, string $key, string $fallback): string
    {
        if (!$twig->hasExtension(TwigTranslationExtension::class)) {
            return $fallback;
        }
        $ext = $twig->getExtension(TwigTranslationExtension::class);
        $translated = $ext->translateMessage($key, 'cms');

        return $translated !== null && $translated !== '' && $translated !== $key ? $translated : $fallback;
    }

    /** @param list<Category> $categories */
    public static function findCategoryInTree(
        array $categories, string $slug = '', ?int $categoryId = null
    ): ?Category {
        foreach ($categories as $cat) {
            if (($categoryId !== null && $cat->id === $categoryId) || ($slug !== '' && $cat->slug === $slug)) {
                return $cat;
            }
            $found = $cat->children !== [] ? self::findCategoryInTree($cat->children, $slug, $categoryId) : null;
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /** @param list<Category> $allCategories @return list<int> */
    public static function collectCategorySubtreeIds(Category $category, array $allCategories = []): array
    {
        return \App\Core\Content\Application\Service\CategoryTreeWalker::collectSubtreeIds($category, $allCategories);
    }

    /** @return list<Product> */
    public static function resolveRelatedProducts(CmsCatalogService $catalogService, Product $product): array
    {
        $pool = $product->categoryId !== null
            ? $catalogService->getActiveProducts(categoryId: $product->categoryId, limit: 5) : [];
        if (count($pool) < 5) {
            $pool = array_merge($pool, $catalogService->getActiveProducts(limit: 8));
        }
        [$selected, $seen] = [[], [$product->id => true]];
        foreach ($pool as $item) {
            if (!isset($seen[$item->id]) && count($selected) < 4) {
                $selected[] = $item;
                $seen[$item->id] = true;
            }
        }
        return $selected;
    }

    /** @return array{0: bool, 1: ?string} */
    public static function consumeReviewFlash(ServerRequestInterface $request, ?SessionInterface $session): array
    {
        $success = !empty($request->getQueryParams()['review_success']);
        $error = null;
        if ($session !== null && $session->has(self::FLASH_REVIEW_SUCCESS)) {
            $success = (bool) $session->get(self::FLASH_REVIEW_SUCCESS);
            $session->remove(self::FLASH_REVIEW_SUCCESS);
        }
        if ($session !== null && $session->has(self::FLASH_REVIEW_ERROR)) {
            $error = (string) $session->get(self::FLASH_REVIEW_ERROR);
            $session->remove(self::FLASH_REVIEW_ERROR);
        }
        return [$success, $error];
    }

    public static function resolveSafeShopReturnUrl(
        ServerRequestInterface $request, string $fallback = '/cms/account'
    ): string {
        $validated = (new RequestValidationService())->validateRequest($request, CmsReturnUrlDto::class);
        if (!$validated->isValid) {
            return $fallback;
        }
        $dtoUrl = $validated->dto instanceof CmsReturnUrlDto ? $validated->dto->returnUrl : '';
        $rawQueryUrl = $request->getQueryParams()['return_url'] ?? null;
        $queryUrl = is_string($rawQueryUrl) ? trim($rawQueryUrl) : '';
        $candidate = $dtoUrl !== '' ? $dtoUrl : $queryUrl;
        return (SafeRedirectPathNormalizer::isSafe($candidate) && str_starts_with($candidate, '/cms'))
            ? $candidate : $fallback;
    }

    public static function buildExpiredCartCookieHeader(
        ?ServerRequestInterface $request,
        string $cookieName = self::COOKIE_CART
    ): string {
        $isSecure = $request !== null && \App\Core\Security\Http\ClientIpResolver::isHttps($request);

        return $cookieName
            . '=; Path=/; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; HttpOnly; SameSite=Lax'
            . ($isSecure ? '; Secure' : '');
    }

    public static function createHtmlResponse(
        ResponseFactoryInterface $responseFactory,
        string $html,
        int $status = 200
    ): ResponseInterface {
        $response = $responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    /**
     * @param array<string, mixed> $state
     * @param array{is_authenticated: bool, user_id: ?int} $visitorCtx
     * @return array<string, mixed>
     */
    public static function filterCatalogStateForVisitor(
        CmsCatalogService $catalogService,
        TierVisibilityAccessPolicy $policy,
        array $state,
        array $visitorCtx
    ): array {
        $allCategories = is_array($state['categories'] ?? null) ? $state['categories'] : [];
        $currCat = $state['current_category'] ?? null;
        if ($currCat instanceof Category && !$policy->canAccess($currCat->viewAccess, $visitorCtx)) {
            $state['current_category'] = null;
            $state['products'] = [];
            $state['total_count'] = 0;
            $state['total_pages'] = 1;
        } else {
            $rawProducts = is_array($state['products'] ?? null) ? $state['products'] : [];
            $filteredProducts = $catalogService->filterProductsByCategoryAccess(
                $rawProducts,
                $allCategories,
                $policy,
                $visitorCtx
            );
            $removedDelta = max(0, count($rawProducts) - count($filteredProducts));
            if ($removedDelta > 0) {
                $perPage = max(1, (int) ($state['per_page'] ?? 12));
                $adjTotal = max(count($filteredProducts), ((int) ($state['total_count'] ?? 0)) - $removedDelta);
                $state['total_count'] = $adjTotal;
                $state['total_pages'] = max(1, (int) ceil($adjTotal / $perPage));
            }
            $state['products'] = $filteredProducts;
        }
        $state['categories'] = $catalogService->filterAccessibleCategories($allCategories, $policy, $visitorCtx);

        return $state;
    }

    public static function resolveTwigTemplate(
        TwigEnvironment $twig, ?ViewTemplateResolverService $resolver,
        string $targetType, ?int $templateId, string $fallback
    ): string {
        $resolved = $resolver?->resolveViewTemplate($targetType, $templateId);
        return ($resolved !== null && $twig->getLoader()->exists($resolved['twig_template']))
            ? $resolved['twig_template'] : $fallback;
    }

    public static function resolveCatalogModeTwig(TwigEnvironment $twig, string $viewMode): string
    {
        if ($viewMode === 'matrix' && $twig->getLoader()->exists('cms/catalog_b2b_table.twig')) {
            return 'cms/catalog_b2b_table.twig';
        }
        return ($viewMode === 'list' && $twig->getLoader()->exists('cms/catalog_list.twig'))
            ? 'cms/catalog_list.twig' : 'cms/catalog.twig';
    }

    /** @return array<string, mixed> */
    public static function buildAuthViewData(
        ServerRequestInterface $request,
        CmsCatalogService $catalogService,
        CmsCartService $cartService,
        CmsCustomerSessionManager $sessionManager,
        ?SessionInterface $session = null,
        ?SsoPublicProviderCatalogService $ssoProviderCatalog = null,
        string $fallbackReturnUrl = '/cms/account'
    ): array {
        $rawCookie = $request->getCookieParams()[self::COOKIE_CART] ?? '';
        $tok = is_string($rawCookie) && $rawCookie !== '' && $rawCookie !== 'guest'
            ? $rawCookie
            : bin2hex(random_bytes(16));
        $cartCount = $cartService->getCartItemCount(
            $tok,
            $sessionManager->getAuthenticatedCustomerId($request, $session)
        );
        $theme = CmsThemeModeResolver::resolveThemeMode($request, 'dark');
        $providers = $ssoProviderCatalog !== null
            ? $ssoProviderCatalog->listActivePublicSummaries(ActiveTierContext::tier()->tierId())
            : [];

        $baseStyle = is_array($request->getAttribute('storefront_base_style'))
            ? $request->getAttribute('storefront_base_style') : [];
        return array_merge(CmsBaseUrlResolver::buildSeoViewGlobals($request), [
            'active_tier' => 'cms', 'is_shop_auth' => true, 'shop_theme_mode' => $theme,
            'current_path' => $request->getUri()->getPath(), 'cart_items_count' => $cartCount,
            'cart_count' => $cartCount, 'categories' => $catalogService->getAllCategories(),
            'return_url' => self::resolveSafeShopReturnUrl($request, $fallbackReturnUrl),
            'sso_providers' => $providers,
            'style_config' => array_merge($baseStyle, [
                'header_variant' => 'minimal_checkout', 'theme_mode' => $theme,
                'show_topbar' => false, 'show_footer' => true,
            ]),
        ]);
    }

    public static function resolveShopLocale(ServerRequestInterface $request): string
    {
        $loc = strtolower(substr(trim((string) ($request->getAttribute('storefront_locale') ?? '')), 0, 2));
        return preg_match('/^[a-z]{2}$/', $loc) === 1 ? $loc : 'en';
    }

    public static function translateShopKey(
        ?TranslatorInterface $translator, string $key, string $locale, string $fallback
    ): string {
        $translated = $translator?->translate($key, [], 'cms', $locale) ?? $key;
        return $translated !== $key ? $translated : $fallback;
    }

    /** @param array<string, mixed> $baseContext */
    public static function resolveMissingCatalogEntityResponse(
        ServerRequestInterface $request, ResponseFactoryInterface $responseFactory,
        TwigEnvironment $twig, ?UrlRedirectService $redirectService,
        array $baseContext, string $legacyFallbackUrl = '/cms/products'
    ): ResponseInterface {
        if ($redirectService === null) {
            return $responseFactory->createResponse(302)->withHeader('Location', $legacyFallbackUrl);
        }

        $path = $request->getUri()->getPath();
        $shopPrefix = '/cms/';
        $hasPrefix = str_starts_with($path, $shopPrefix);
        $candidates = array_values(array_unique([
            $path,
            $hasPrefix ? $path : $shopPrefix . ltrim($path, '/'),
            $hasPrefix ? substr($path, 4) : $path,
        ]));
        foreach ($candidates as $candidate) {
            $rule = $redirectService->resolveRedirect($candidate);
            if ($rule !== null && SafeRedirectPathNormalizer::isSafe($rule['new_url'])) {
                return $responseFactory->createResponse($rule['status_code'])
                    ->withHeader('Location', $rule['new_url']);
            }
        }
        $redirectService->recordNotFoundHit($path);

        return $twig->getLoader()->exists('cms/404.twig')
            ? self::createHtmlResponse(
                $responseFactory,
                $twig->render('cms/404.twig', array_merge($baseContext, ['page_title' => '404 Not Found'])),
                404
            )
            : $responseFactory->createResponse(404);
    }
}
