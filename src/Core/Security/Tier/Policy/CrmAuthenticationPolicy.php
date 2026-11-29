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
 * Authentication and route access policy for CRM Tier (Tier 3: SaaS CRM).
 *
 * @package App\Core\Security\Tier\Policy
 */
final readonly class CrmAuthenticationPolicy implements TierAuthenticationPolicyInterface
{
    private const array PUBLIC_EXACT = [
        '/crm/login',
        '/crm/forgot-password',
        '/crm/reset-password',
        '/crm/unlock-account',
        '/crm/auth/request-unlock',
        '/crm/mfa/verify',
        '/auth/login',
        '/auth/forgot-password',
        '/auth/reset-password',
        '/auth/request-unlock',
        '/unlock-account',
        '/auth/mfa',
        '/auth/mfa-verify',
        '/api/v1/auth/login',
        '/api/v1/auth/mfa-verify',
        '/api/v1/auth/forgot-password',
        '/api/v1/auth/reset-password',
        '/api/v1/crm/auth/login',
        '/api/v1/crm/auth/mfa-verify',
        '/api/v1/crm/auth/forgot-password',
        '/api/v1/crm/auth/reset-password',
    ];

    private const array PUBLIC_PREFIXES = [
        '/crm/assets/',
        '/assets/',
        '/public/',
        '/calendar/rsvp/',
        '/crm/calendar/rsvp/',
    ];

    public function __construct(private ?string $systemApiToken = null)
    {
    }

    public function tier(): AppTier
    {
        return AppTier::from('crm');
    }

    public function isPublicRoute(string $path, ServerRequestInterface $request): bool
    {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);
        if ($cleanPath === null) {
            return false;
        }
        if (
            in_array($cleanPath, self::PUBLIC_EXACT, true)
            || PublicSsoAndWebAuthnRouteMatcher::matchesTier($cleanPath, 'crm')
        ) {
            return true;
        }

        return array_any(
            self::PUBLIC_PREFIXES,
            static fn(string $prefix): bool => str_starts_with($cleanPath, $prefix)
        );
    }

    public function resolveLoginUrl(ServerRequestInterface $request): string
    {
        $baseAttr = $request->getAttribute('base_path');
        if ($baseAttr !== null && is_string($baseAttr) && $baseAttr !== '') {
            return rtrim($baseAttr, '/') . '/login';
        }

        $host = $request->getUri()->getHost();
        return AppTier::from('crm')->baseUri($host) . '/login';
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
