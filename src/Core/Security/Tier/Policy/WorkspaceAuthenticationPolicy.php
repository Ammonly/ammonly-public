<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Contract\TierAuthenticationPolicyInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authentication and route access policy for Workspace Tier (Tier 2: Internal Operational Workspace).
 *
 * @package App\Core\Security\Tier\Policy
 */
final readonly class WorkspaceAuthenticationPolicy implements TierAuthenticationPolicyInterface
{
    private const array PUBLIC_EXACT = [
        '/workspace/login',
        '/workspace/forgot-password',
        '/workspace/reset-password',
        '/workspace/unlock-account',
        '/workspace/auth/request-unlock',
        '/workspace/mfa/verify',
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
        '/api/v1/workspace/auth/login',
        '/api/v1/workspace/auth/mfa-verify',
        '/api/v1/workspace/auth/forgot-password',
        '/api/v1/workspace/auth/reset-password',
    ];

    private const array PUBLIC_PREFIXES = [
        '/workspace/assets/',
        '/assets/',
        '/public/',
    ];

    public function __construct()
    {
    }

    public function tier(): AppTier
    {
        return AppTier::from('workspace');
    }

    public function isPublicRoute(string $path, ServerRequestInterface $request): bool
    {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);
        if ($cleanPath === null) {
            return false;
        }
        if (
            in_array($cleanPath, self::PUBLIC_EXACT, true)
            || PublicSsoAndWebAuthnRouteMatcher::matchesTier($cleanPath, 'workspace')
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

        return AppTier::from('workspace')->baseUri($host) . '/login';
    }

    public function isValidApiToken(string $token, ServerRequestInterface $request): bool
    {
        unset($token, $request);

        return false;
    }
}
