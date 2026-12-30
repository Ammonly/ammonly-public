<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Contract\TierAuthenticationPolicyInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierCapability;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Capability-driven HTTP authentication & route access policy for ANY tier (`workspace`, `cms`, `t4_..tN_`).
 *
 * Replaces hardcoded `CmsAuthenticationPolicy` with zero hardcoded tier names or `/cms` strings:
 * - Honors `guest_access`, `public_registration`, `content_publishing`, `commerce_storefront`,
 *   `self_service_portal`, and `shared_grants` dynamically for `/{tierSlug}/*` and `/api/v1/{tierSlug}/*`.
 * - Fails closed on private `/account/*`, `/orders/*`, and backoffice routes on every tier.
 */
final readonly class CapabilityDrivenTierAuthenticationPolicy implements TierAuthenticationPolicyInterface
{
    private const string API_PREFIX = '/api/';
    private const string API_V1_PREFIX = '/api/v1/';
    private const string LOGIN_SUFFIX = '/login';
    private const string AUTH_SEGMENT = '/auth';

    private const array PRIVATE_ACCOUNT_SEGMENTS = [
        '/account',
        '/orders',
    ];

    private const array BACKOFFICE_SEGMENTS = [
        '/system', '/settings', '/modules', '/admin', '/logs', '/reports',
        '/customers', '/companies', '/contacts', '/htmx', '/dav',
        '/impersonation', '/auth/impersonate', '/mail', '/pdf', '/sync', '/debugging',
    ];

    private const array CONTENT_PUBLIC_API_SEGMENTS = [
        '/pages', '/categories', '/newsletter',
    ];

    private const array COMMERCE_PUBLIC_API_SEGMENTS = [
        '/guest', '/cart', '/catalog', '/checkout', '/webhooks',
        '/tax', '/vat', '/products', '/chat/questions', '/inquiries/start',
    ];

    public function __construct(
        private AppTier $targetTier,
    ) {
    }

    public function tier(): AppTier
    {
        return $this->targetTier;
    }

    public function requiresAuthentication(string $path, ?ServerRequestInterface $request = null): bool
    {
        return !$this->isPublicRoute($path, $request);
    }

    public function isProtectedAccountRoute(string $path): bool
    {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);

        return $cleanPath !== null && $this->matchesPrefixList($cleanPath, $this->buildPrivateAccountPrefixes());
    }

    public function isPublicRoute(string $path, ?ServerRequestInterface $request = null): bool
    {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);
        if ($cleanPath === null) {
            return false;
        }
        $slug = $this->targetTier->folderName();
        $isCorsPreflight = $request !== null
            && strtoupper($request->getMethod()) === 'OPTIONS'
            && $this->isCorsApiPath($cleanPath);
        if ($isCorsPreflight
            || $this->isAlwaysPublicAuthOrAssetRoute($cleanPath, $slug)
            || $this->isSharedGrantRoute($cleanPath, $slug)
        ) {
            return true;
        }

        return $this->targetTier->hasCapability(TierCapability::GuestAccess->value)
            && $this->isGuestAccessibleFeatureRoute($cleanPath, $slug);
    }

    public function loginPath(): string
    {
        return '/' . $this->targetTier->folderName() . self::LOGIN_SUFFIX;
    }

    public function resolveLoginUrl(ServerRequestInterface $request): string
    {
        $baseAttr = $request->getAttribute('base_path');
        if (is_string($baseAttr) && trim($baseAttr) !== '') {
            return rtrim($baseAttr, '/') . self::LOGIN_SUFFIX;
        }
        $baseUri = $this->targetTier->baseUri($request->getUri()->getHost());

        return ($baseUri !== '' ? rtrim($baseUri, '/') : ('/' . $this->targetTier->folderName())) . self::LOGIN_SUFFIX;
    }

    public function isValidApiToken(string $token, ServerRequestInterface $request): bool
    {
        unset($token, $request);

        return false;
    }

    private function isGuestAccessibleFeatureRoute(string $cleanPath, string $slug): bool
    {
        $isProtected = $this->matchesPrefixList($cleanPath, $this->buildPrivateAccountPrefixes())
            || $this->matchesPrefixList($cleanPath, $this->buildBackofficePrefixes());
        if ($isProtected) {
            return false;
        }

        return !str_starts_with($cleanPath, self::API_PREFIX)
            || PublicSsoAndWebAuthnRouteMatcher::matchesTier($cleanPath, $slug)
            || $this->matchesPrefixList($cleanPath, $this->buildPublicApiPrefixes($slug));
    }

    private function isCorsApiPath(string $cleanPath): bool
    {
        $slug = $this->targetTier->folderName();

        return str_starts_with($cleanPath, self::API_PREFIX)
            || str_starts_with($cleanPath, '/' . $slug . self::API_PREFIX)
            || str_starts_with($cleanPath, '/dav/');
    }

    private function isAlwaysPublicAuthOrAssetRoute(string $cleanPath, string $slug): bool
    {
        $apiTier = self::API_V1_PREFIX . $slug;
        $exact = [
            self::LOGIN_SUFFIX, '/forgot-password', '/reset-password', '/unlock-account',
            self::AUTH_SEGMENT . self::LOGIN_SUFFIX, '/auth/forgot-password', '/auth/reset-password',
            '/auth/request-unlock', '/auth/mfa', '/auth/mfa-verify', '/mfa/verify',
            '/' . $slug . self::LOGIN_SUFFIX, '/' . $slug . '/forgot-password', '/' . $slug . '/reset-password',
            '/' . $slug . '/unlock-account', '/' . $slug . '/auth/request-unlock', '/' . $slug . '/mfa/verify',
            self::API_V1_PREFIX . 'auth' . self::LOGIN_SUFFIX, self::API_V1_PREFIX . 'auth/mfa-verify',
            self::API_V1_PREFIX . 'auth/forgot-password', self::API_V1_PREFIX . 'auth/reset-password',
            $apiTier . self::AUTH_SEGMENT . self::LOGIN_SUFFIX, $apiTier . '/auth/mfa-verify',
            $apiTier . '/auth/forgot-password', $apiTier . '/auth/reset-password',
            '/.well-known/caldav', '/.well-known/carddav',
            '/' . $slug . '/.well-known/caldav', '/' . $slug . '/.well-known/carddav',
        ];
        if ($this->targetTier->hasCapability(TierCapability::PublicRegistration->value)) {
            array_push(
                $exact,
                '/register',
                '/' . $slug . '/register',
                '/account/verify-email',
                '/' . $slug . '/account/verify-email'
            );
        }

        return in_array($cleanPath, $exact, true)
            || PublicSsoAndWebAuthnRouteMatcher::matchesTier($cleanPath, $slug)
            || str_starts_with($cleanPath, '/assets/')
            || str_starts_with($cleanPath, '/public/')
            || str_starts_with($cleanPath, '/' . $slug . '/assets/')
            || ($this->targetTier->hasCapability(TierCapability::PublicRegistration->value)
                && $this->matchesPrefixList($cleanPath, [$apiTier . self::AUTH_SEGMENT]));
    }

    private function isSharedGrantRoute(string $cleanPath, string $slug): bool
    {
        if (!$this->targetTier->hasCapability(TierCapability::SharedGrants->value)) {
            return false;
        }
        $pattern = '#^(?:/' . preg_quote($slug, '#') . ')?/s/[A-Za-z0-9._-]+(?:/(?:unlock|submit|download))?$#';

        return preg_match($pattern, $cleanPath) === 1;
    }

    /** @return list<string> */
    private function buildPrivateAccountPrefixes(): array
    {
        $slug = $this->targetTier->folderName();
        $prefixes = [self::API_V1_PREFIX . 'auth/session-status', self::API_V1_PREFIX . 'auth/session-keepalive'];
        foreach (self::PRIVATE_ACCOUNT_SEGMENTS as $seg) {
            $prefixes[] = '/' . $slug . $seg;
            $prefixes[] = $seg;
            $prefixes[] = self::API_V1_PREFIX . $slug . $seg;
        }

        return $prefixes;
    }

    /** @return list<string> */
    private function buildBackofficePrefixes(): array
    {
        $slug = $this->targetTier->folderName();
        $apiTier = self::API_V1_PREFIX . $slug;
        $prefixes = [$apiTier . '/admin', $apiTier . '/system', $apiTier . '/settings'];
        foreach (self::BACKOFFICE_SEGMENTS as $seg) {
            $prefixes[] = '/' . $slug . $seg;
            $prefixes[] = $seg;
        }

        return $prefixes;
    }

    /** @return list<string> */
    private function buildPublicApiPrefixes(string $slug): array
    {
        $base = self::API_V1_PREFIX . $slug;
        $prefixes = [self::API_V1_PREFIX . 'auth' . self::LOGIN_SUFFIX, $base . self::AUTH_SEGMENT];
        if ($this->targetTier->hasCapability(TierCapability::ContentPublishing->value)) {
            foreach (self::CONTENT_PUBLIC_API_SEGMENTS as $seg) {
                $prefixes[] = $base . $seg;
            }
        }
        if ($this->targetTier->hasCapability(TierCapability::CommerceStorefront->value)) {
            foreach (self::COMMERCE_PUBLIC_API_SEGMENTS as $seg) {
                $prefixes[] = $base . $seg;
            }
        }

        return $prefixes;
    }

    /** @param list<string> $prefixes */
    private function matchesPrefixList(string $cleanPath, array $prefixes): bool
    {
        return array_any(
            $prefixes,
            static fn(string $prefix): bool => $cleanPath === $prefix || str_starts_with($cleanPath, $prefix . '/')
        );
    }
}
