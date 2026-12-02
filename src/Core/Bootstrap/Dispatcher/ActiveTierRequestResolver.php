<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves the active AppTier for a PSR-7 request while resisting untrusted Host spoofing.
 *
 * Host headers are honored only after proxy-aware extraction via ClientIpResolver and
 * strict allowlist verification via TrustedDomainService.
 *
 * @package App\Core\Bootstrap\Dispatcher
 */
final readonly class ActiveTierRequestResolver
{
    /**
     * Resolves active tier from request attributes, configured profile, trusted host, or environment.
     */
    public static function resolve(
        ServerRequestInterface $request,
        ?string $appProfile = null,
        ?int $actorTierId = null,
        ?TrustedDomainService $trustedDomainService = null
    ): AppTier {
        $resolved = self::resolveFromActorAndAttributes($request, $actorTierId)
            ?? self::resolveFromConfiguredProfile($appProfile)
            ?? self::resolveFromTrustedHost($request, $trustedDomainService);

        return $resolved ?? (new TierPrefixResolver())->resolveTier();
    }

    private static function resolveFromActorAndAttributes(
        ServerRequestInterface $request,
        ?int $actorTierId
    ): ?AppTier {
        if ($actorTierId !== null && $actorTierId !== AppTier::panel()->tierId()) {
            $actorTier = AppTier::tryFromTierId($actorTierId);
            if ($actorTier !== null) {
                return $actorTier;
            }
        }

        $attr = $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier')
            ?? $request->getAttribute('active_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }

        $scope = $request->getAttribute('app_scope');
        $attrTier = is_string($attr) && $attr !== '' ? AppTier::tryFromProfile($attr) : null;
        $scopeTier = is_string($scope) && $scope !== '' && $scope !== 'admin'
            ? AppTier::tryFromProfile($scope)
            : null;

        return $attrTier ?? $scopeTier;
    }

    private static function resolveFromConfiguredProfile(?string $appProfile): ?AppTier
    {
        return ($appProfile !== null && $appProfile !== '')
            ? AppTier::tryFromProfile($appProfile)
            : null;
    }

    private static function resolveFromTrustedHost(
        ServerRequestInterface $request,
        ?TrustedDomainService $trustedDomainService
    ): ?AppTier {
        $host = self::extractEffectiveHost($request);
        if ($host === '') {
            return null;
        }

        $domainService = $trustedDomainService ?? new TrustedDomainService();
        if (!$domainService->isHostTrusted($host)) {
            return null;
        }

        return AppTier::tryFromHost($host);
    }

    private static function extractEffectiveHost(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? ''));
        if ($remoteAddr !== '') {
            return trim(ClientIpResolver::fromEnvironment()->resolveHost($request));
        }

        return trim($request->getHeaderLine('Host') ?: $request->getUri()->getHost());
    }
}
