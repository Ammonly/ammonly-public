<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves verified client IP address and HTTP protocol version from PSR-7 request and proxy headers.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Api
 */
final readonly class AuthUserContextResolver
{
    /**
     * Resolves client IP address considering verified trusted proxy headers and CIDR subnets.
     */
    public function resolveClientIp(ServerRequestInterface $request): string
    {
        return ClientIpResolver::fromEnvironment()->resolve($request);
    }

    /**
     * Formats HTTP protocol version string.
     *
     * @param array<string, mixed> $serverParams Server parameters array.
     */
    public function formatHttpProtocol(array $serverParams): string
    {
        $rawProtocol = (string) ($serverParams['SERVER_PROTOCOL'] ?? 'HTTP/1.1');
        if (str_contains($rawProtocol, '3')) {
            return 'HTTP/3';
        }
        if (str_contains($rawProtocol, '2')) {
            return 'HTTP/2';
        }

        return $rawProtocol;
    }

    /**
     * Resolves the active AppTier from request attributes, profile constant, or request URI path.
     */
    public function resolveTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('app_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier');
        $resolved = $attr instanceof AppTier ? $attr : null;
        if ($resolved === null && is_string($attr) && $attr !== '') {
            $resolved = AppTier::tryFromProfile($attr);
        }
        if ($resolved !== null) {
            return $resolved;
        }
        if (defined('AMMONLY_APP_PROFILE')) {
            return AppTier::fromProfile((string) AMMONLY_APP_PROFILE);
        }

        return (new TierPrefixResolver())->resolveTier($request->getUri()->getPath());
    }

    /**
     * Maps an AppTier to its canonical audit-log `user_type` label.
     */
    public function canonicalUserType(AppTier $tier): string
    {
        return match (true) {
            $tier->isControlPlane()           => 'administrator',
            $tier->hasCapability('cms')       => 'cms_customer',
            $tier->hasCapability('workspace') => 'crm_user',
            default                           => $tier->value . '_user',
        };
    }

    /**
     * Resolves a WebAuthn Relying Party ID validated strictly against TrustedDomainService.
     *
     * Untrusted Host headers fail closed to the first configured canonical allowed domain.
     */
    public function resolveTrustedRpId(
        ServerRequestInterface $request,
        ?TrustedDomainService $trustedDomainService = null
    ): string {
        $service = $trustedDomainService ?? new TrustedDomainService();
        $uriHost = strtolower(trim($request->getUri()->getHost()));
        $headerHost = strtolower(trim(explode(':', $request->getHeaderLine('Host'))[0]));
        $candidate = $uriHost !== '' ? $uriHost : $headerHost;

        if ($candidate !== '' && $service->isHostTrusted($candidate, true)) {
            return $candidate;
        }

        foreach ($service->getAllowedDomains() as $domain) {
            $clean = strtolower(trim($domain, '[]'));
            if ($clean !== '' && !str_starts_with($clean, '*.')) {
                return $clean;
            }
        }

        return 'localhost';
    }
}
