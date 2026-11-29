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
 * Generic authentication and route access policy for declarative extension workload tiers.
 *
 * @package App\Core\Security\Tier\Policy
 */
final readonly class WorkloadTierAuthenticationPolicy implements TierAuthenticationPolicyInterface
{
    private const string LOGIN_SUFFIX = '/login';
    private const string PORTAL_PREFIX = '/portal/';
    private const string DAV_PREFIX = '/dav/';
    private const string API_V1_PREFIX = '/api/v1/';

    private const array ROOT_PUBLIC_EXACT = [
        '/auth/login',
        '/auth/forgot-password',
        '/auth/reset-password',
        '/auth/request-unlock',
        '/unlock-account',
        '/auth/mfa',
        '/auth/mfa-verify',
        self::API_V1_PREFIX . 'auth/login',
        self::API_V1_PREFIX . 'auth/mfa-verify',
        self::API_V1_PREFIX . 'auth/forgot-password',
        self::API_V1_PREFIX . 'auth/reset-password',
        '/.well-known/caldav',
        '/.well-known/carddav',
    ];

    private const array TIER_PUBLIC_SUFFIXES = [
        self::LOGIN_SUFFIX,
        '/forgot-password',
        '/reset-password',
        '/unlock-account',
        '/auth/request-unlock',
        '/mfa/verify',
        '/.well-known/caldav',
        '/.well-known/carddav',
    ];

    private const array TIER_API_PUBLIC_SUFFIXES = [
        '/auth/login',
        '/auth/mfa-verify',
        '/auth/forgot-password',
        '/auth/reset-password',
    ];

    public function __construct(
        private AppTier $workloadTier,
        private ?string $systemApiToken = null,
    ) {
    }

    public function tier(): AppTier
    {
        return $this->workloadTier;
    }

    public function isPublicRoute(string $path, ServerRequestInterface $request): bool
    {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);
        if ($cleanPath === null) {
            return false;
        }
        $slug = $this->workloadTier->folderName();

        return $this->isPublicPreflight($cleanPath, $slug, $request->getMethod())
            || $this->isExactPublicEndpoint($cleanPath, $slug)
            || array_any(
                $this->buildPublicPrefixes($slug),
                static fn(string $p): bool => str_starts_with($cleanPath, $p)
            );
    }

    private function isPublicPreflight(string $cleanPath, string $slug, string $method): bool
    {
        if (strtoupper($method) !== 'OPTIONS') {
            return false;
        }
        $corsPrefixes = [
            '/api/',
            '/' . $slug . '/api/',
            self::PORTAL_PREFIX,
            '/' . $slug . self::PORTAL_PREFIX,
            self::DAV_PREFIX,
        ];

        return array_any($corsPrefixes, static fn(string $p): bool => str_starts_with($cleanPath, $p));
    }

    private function isExactPublicEndpoint(string $cleanPath, string $slug): bool
    {
        return in_array($cleanPath, self::ROOT_PUBLIC_EXACT, true)
            || PublicSsoAndWebAuthnRouteMatcher::matchesTier($cleanPath, $this->workloadTier->value)
            || array_any(self::TIER_PUBLIC_SUFFIXES, static fn(string $s): bool => $cleanPath === '/' . $slug . $s)
            || array_any(
                self::TIER_API_PUBLIC_SUFFIXES,
                static fn(string $s): bool => $cleanPath === self::API_V1_PREFIX . $slug . $s
            );
    }

    /** @return list<string> */
    private function buildPublicPrefixes(string $slug): array
    {
        return [
            '/' . $slug . '/assets/',
            '/assets/',
            '/public/',
            '/calendar/rsvp/',
            '/' . $slug . '/calendar/rsvp/',
            self::PORTAL_PREFIX,
            '/' . $slug . self::PORTAL_PREFIX,
            self::API_V1_PREFIX . 'portal/',
            self::API_V1_PREFIX . $slug . self::PORTAL_PREFIX,
            self::API_V1_PREFIX . 'integrations/',
            self::API_V1_PREFIX . $slug . '/integrations/',
            '/api/webservice/',
            '/' . $slug . '/api/webservice/',
            self::DAV_PREFIX,
            '/' . $slug . self::DAV_PREFIX,
        ];
    }

    public function resolveLoginUrl(ServerRequestInterface $request): string
    {
        $baseAttr = $request->getAttribute('base_path');
        if ($baseAttr !== null && is_string($baseAttr) && $baseAttr !== '') {
            return rtrim($baseAttr, '/') . self::LOGIN_SUFFIX;
        }

        return $this->workloadTier->baseUri($request->getUri()->getHost()) . self::LOGIN_SUFFIX;
    }

    public function isValidApiToken(string $token, ServerRequestInterface $request): bool
    {
        unset($request);
        if ($token === '') {
            return false;
        }
        $expectedToken = ($this->systemApiToken !== null && $this->systemApiToken !== '')
            ? $this->systemApiToken
            : ApiAuthConfigLoader::getSystemApiToken();

        return $expectedToken !== '' && hash_equals($expectedToken, $token);
    }
}
