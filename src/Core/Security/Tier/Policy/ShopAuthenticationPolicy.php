<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Contract\TierAuthenticationPolicyInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\ApiAuthConfigLoader;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authentication and route access policy for Shop Tier (Tier 4: Storefront & Customer Portal).
 *
 * @package App\Core\Security\Tier\Policy
 */
final readonly class ShopAuthenticationPolicy implements TierAuthenticationPolicyInterface
{
    private const array PRIVATE_CUSTOMER_PREFIXES = [
        '/shop/account',
        '/account',
        '/shop/orders',
        '/orders',
        '/api/v1/shop/account',
        '/api/v1/shop/orders',
    ];

    private const array ADMIN_BACKOFFICE_PREFIXES = [
        '/shop/system',
        '/system',
        '/shop/settings',
        '/settings',
        '/shop/modules',
        '/modules',
        '/shop/admin',
        '/admin',
        '/shop/logs',
        '/logs',
        '/shop/reports',
        '/reports',
        '/shop/customers',
        '/customers',
        '/shop/companies',
        '/companies',
        '/shop/contacts',
        '/contacts',
        '/shop/htmx',
        '/htmx',
        '/shop/dav',
        '/dav',
        '/shop/impersonation',
        '/impersonation',
        '/shop/auth/impersonate',
        '/auth/impersonate',
        '/shop/mail',
        '/mail',
        '/shop/pdf',
        '/pdf',
        '/shop/sync',
        '/sync',
        '/shop/debugging',
        '/debugging',
        '/api/v1/shop/admin',
        '/api/v1/shop/system',
        '/api/v1/shop/settings',
    ];

    private const array PUBLIC_API_PREFIXES = [
        '/api/v1/auth/login',
        '/api/v1/shop/auth',
        '/api/v1/shop/cart',
        '/api/v1/shop/catalog',
        '/api/v1/shop/checkout',
        '/api/v1/shop/webhooks',
        '/api/v1/shop/tax',
        '/api/v1/shop/vat',
        '/api/v1/shop/products',
        '/api/v1/shop/categories',
        '/api/v1/shop/pages',
        '/api/v1/shop/chat/questions',
        '/api/v1/shop/inquiries/start',
    ];

    public function __construct(private ?string $systemApiToken = null)
    {
    }

    public function tier(): AppTier
    {
        return AppTier::from('shop');
    }

    /**
     * Checks whether the path requires authentication (fail-close for private customer, backoffice, or admin API).
     */
    public function requiresAuthentication(string $path, ?ServerRequestInterface $request = null): bool
    {
        return !$this->isPublicRoute($path, $request);
    }

    /**
     * Checks whether the path belongs to a private customer portal or API endpoint.
     */
    public function isCustomerRoute(string $path): bool
    {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);

        return $cleanPath !== null && $this->matchesPrefixList($cleanPath, self::PRIVATE_CUSTOMER_PREFIXES);
    }

    /**
     * Determines if a route is publicly accessible at the HTTP middleware gate.
     *
     * All non-admin, non-customer-portal Storefront & CMS web routes pass through dynamically
     * so that `StorefrontMenuRouterService` and `StorefrontViewAccessPolicy` evaluate
     * database-driven `view_access` (`guest`, `public`, `private`) per menu item, article, or category.
     */
    public function isPublicRoute(string $path, ?ServerRequestInterface $request = null): bool
    {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);
        if ($cleanPath === null) {
            return false;
        }

        if ($this->isGuestOrderLookup($cleanPath, $request)) {
            return true;
        }

        $isPrivateOrBackoffice = $this->matchesPrefixList($cleanPath, self::PRIVATE_CUSTOMER_PREFIXES)
            || $this->matchesPrefixList($cleanPath, self::ADMIN_BACKOFFICE_PREFIXES);

        return !$isPrivateOrBackoffice && (
            !str_starts_with($cleanPath, '/api/')
            || PublicSsoAndWebAuthnRouteMatcher::matchesTier($cleanPath, 'shop')
            || $this->matchesPrefixList($cleanPath, self::PUBLIC_API_PREFIXES)
        );
    }

    private function isGuestOrderLookup(string $cleanPath, ?ServerRequestInterface $request): bool
    {
        return $request !== null
            && strtoupper($request->getMethod()) === 'GET'
            && preg_match('#^/api/v1/shop/orders/[a-z0-9_-]+$#', $cleanPath) === 1
            && trim((string) ($request->getQueryParams()['key'] ?? '')) !== '';
    }

    /**
     * Returns the default login path for the Shop tier.
     */
    public function loginPath(): string
    {
        return '/shop/login';
    }

    public function resolveLoginUrl(ServerRequestInterface $request): string
    {
        $baseAttr = $request->getAttribute('base_path');
        if ($baseAttr !== null && is_string($baseAttr) && $baseAttr !== '') {
            return rtrim($baseAttr, '/') . '/login';
        }

        $host = $request->getUri()->getHost();
        $baseUri = AppTier::from('shop')->baseUri($host);

        return ($baseUri !== '' ? rtrim($baseUri, '/') : '/shop') . '/login';
    }

    /**
     * @param list<string> $prefixes
     */
    private function matchesPrefixList(string $cleanPath, array $prefixes): bool
    {
        return array_any(
            $prefixes,
            static fn(string $prefix): bool =>
                $cleanPath === $prefix || str_starts_with($cleanPath, $prefix . '/')
        );
    }

    public function isValidApiToken(string $token, ServerRequestInterface $request): bool
    {
        if ($token === '') {
            return false;
        }

        $expectedToken = ($this->systemApiToken !== null && $this->systemApiToken !== '')
            ? $this->systemApiToken
            : ApiAuthConfigLoader::getSystemApiToken();

        return $expectedToken !== '' && hash_equals($expectedToken, $token);
    }
}
