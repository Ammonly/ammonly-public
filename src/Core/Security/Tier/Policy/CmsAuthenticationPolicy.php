<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Contract\TierAuthenticationPolicyInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authentication and route access policy for CMS Tier (Tier 3: Public CMS, E-Commerce & Customer Portal).
 *
 * @package App\Core\Security\Tier\Policy
 */
final readonly class CmsAuthenticationPolicy implements TierAuthenticationPolicyInterface
{
    private const array PRIVATE_CUSTOMER_PREFIXES = [
        '/cms/account',
        '/account',
        '/cms/orders',
        '/orders',
        '/api/v1/cms/account',
        '/api/v1/cms/orders',
        '/api/v1/auth/session-status',
        '/api/v1/auth/session-keepalive',
    ];

    private const array ADMIN_BACKOFFICE_PREFIXES = [
        '/cms/system', '/system',
        '/cms/settings', '/settings',
        '/cms/modules', '/modules',
        '/cms/admin', '/admin',
        '/cms/logs', '/logs',
        '/cms/reports', '/reports',
        '/cms/customers', '/customers',
        '/cms/companies', '/companies',
        '/cms/contacts', '/contacts',
        '/cms/htmx', '/htmx',
        '/cms/dav', '/dav',
        '/cms/impersonation', '/impersonation',
        '/cms/auth/impersonate', '/auth/impersonate',
        '/cms/mail', '/mail',
        '/cms/pdf', '/pdf',
        '/cms/sync', '/sync',
        '/cms/debugging', '/debugging',
        '/api/v1/cms/admin',
        '/api/v1/cms/system',
        '/api/v1/cms/settings',
    ];

    private const array PUBLIC_API_PREFIXES = [
        '/api/v1/auth/login',
        '/api/v1/cms/auth',
        '/api/v1/cms/guest',
        '/api/v1/cms/cart',
        '/api/v1/cms/catalog',
        '/api/v1/cms/checkout',
        '/api/v1/cms/webhooks',
        '/api/v1/cms/tax',
        '/api/v1/cms/vat',
        '/api/v1/cms/products',
        '/api/v1/cms/categories',
        '/api/v1/cms/pages',
        '/api/v1/cms/newsletter',
        '/api/v1/cms/chat/questions',
        '/api/v1/cms/inquiries/start',
    ];

    public function __construct()
    {
    }

    public function tier(): AppTier
    {
        return AppTier::from('cms');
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
     * All non-admin, non-customer-portal CMS web routes pass through dynamically
     * so that `CmsMenuRouterService` and `CmsViewAccessPolicy` evaluate
     * database-driven `view_access` (`guest`, `public`, `private`) per menu item, article, or category.
     */
    public function isPublicRoute(string $path, ?ServerRequestInterface $request = null): bool
    {
        unset($request);
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);
        if ($cleanPath === null) {
            return false;
        }

        $isPrivateOrBackoffice = $this->matchesPrefixList($cleanPath, self::PRIVATE_CUSTOMER_PREFIXES)
            || $this->matchesPrefixList($cleanPath, self::ADMIN_BACKOFFICE_PREFIXES);

        return !$isPrivateOrBackoffice && (
            !str_starts_with($cleanPath, '/api/')
            || PublicSsoAndWebAuthnRouteMatcher::matchesTier($cleanPath, 'cms')
            || $this->matchesPrefixList($cleanPath, self::PUBLIC_API_PREFIXES)
        );
    }

    /**
     * Returns the default login path for the CMS tier.
     */
    public function loginPath(): string
    {
        return '/cms/login';
    }

    public function resolveLoginUrl(ServerRequestInterface $request): string
    {
        $baseAttr = $request->getAttribute('base_path');
        if ($baseAttr !== null && is_string($baseAttr) && $baseAttr !== '') {
            return rtrim($baseAttr, '/') . '/login';
        }

        $host = $request->getUri()->getHost();
        $baseUri = AppTier::from('cms')->baseUri($host);

        return ($baseUri !== '' ? rtrim($baseUri, '/') : '/cms') . '/login';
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
        unset($token, $request);

        return false;
    }
}
