<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Fail-Closed Request Tier Resolver.
 *
 * Deterministically determines the target architectural tier for an incoming HTTP request
 * based strictly on URL path segments, subdomain hosts, or trusted gateway attributes.
 *
 * @package App\Core\Tier\Application\Service
 */
class RequestTierResolver
{
    private const string API_V1_PREFIX = '/api/v1/';

    /**
     * Resolves the application tier and normalized path for the incoming request.
     *
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @return TierResolutionResult Resolution result with tier and normalized path.
     */
    public function resolve(ServerRequestInterface $request): TierResolutionResult
    {
        $rawPath = $request->getUri()->getPath();
        $pathTier = $this->resolveTierFromPath($rawPath);
        $headerTier = $this->resolveTierFromHeader($request);
        $hostTier = $this->resolveTierFromHost($request);
        $attrTier = $this->resolveTierFromAttribute($request);

        // Check for conflicting explicit tier claims
        $claims = array_filter([$pathTier, $headerTier, $hostTier, $attrTier]);
        if (!empty($claims)) {
            $uniqueValues = array_unique(array_map(static fn (AppTier $t): string => $t->value, $claims));
            if (count($uniqueValues) > 1) {
                return TierResolutionResult::error(
                    'TIER_CONFLICT',
                    'Conflicting tier specifications detected between URL path and headers.'
                );
            }
        }

        $effectiveTier = $pathTier ?? $headerTier ?? $attrTier ?? $hostTier;

        if ($effectiveTier === null) {
            $fallback = $this->resolveFallbackTier($request);
            if ($fallback !== null) {
                $effectiveTier = $fallback;
            }
        }

        if ($effectiveTier === null) {
            return TierResolutionResult::error(
                'TIER_REQUIRED',
                'Explicit tier identifier (/api/v1/{panel|helpdesk|crm}/*) is required for REST API calls.'
            );
        }

        $normalizedPath = $this->stripTierPrefixFromPath($rawPath, $effectiveTier);

        return TierResolutionResult::ok($effectiveTier, $normalizedPath);
    }

    /**
     * Resolves tier directly from URL path segment (e.g. /api/v1/crm/* -> AppTier::Crm).
     */
    public function resolveTierFromPath(string $path): ?AppTier
    {
        $tiers = [
            'panel'    => AppTier::Panel,
            'helpdesk' => AppTier::Helpdesk,
            'crm'      => AppTier::Crm,
            'shop'     => AppTier::Shop,
        ];

        foreach ($tiers as $folder => $tier) {
            $pfx = self::API_V1_PREFIX . $folder;
            if ($path === $pfx || str_starts_with($path, $pfx . '/')) {
                return $tier;
            }
            $webPfx = '/' . $folder . self::API_V1_PREFIX;
            if (str_starts_with($path, $webPfx)) {
                return $tier;
            }
        }

        return null;
    }

    /**
     * Strips versioned tier segment from API path to normalize to /api/v1/* handler routes.
     */
    public function stripTierPrefixFromPath(string $path, AppTier $tier): string
    {
        $folder = $tier->folderName();
        $pfx = self::API_V1_PREFIX . $folder;

        if ($path === $pfx || str_starts_with($path, $pfx . '/')) {
            return self::API_V1_PREFIX . ltrim(substr($path, strlen($pfx)), '/');
        }

        $webPfx = '/' . $folder . self::API_V1_PREFIX;
        if (str_starts_with($path, $webPfx)) {
            return self::API_V1_PREFIX . substr($path, strlen($webPfx));
        }

        return $path;
    }

    /**
     * Resolves tier from trusted request attributes.
     */
    private function resolveTierFromAttribute(ServerRequestInterface $request): ?AppTier
    {
        $attr = $request->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }

        $tierAttr = $request->getAttribute('tier');
        $resolved = match (true) {
            $tierAttr instanceof AppTier => $tierAttr,
            is_string($tierAttr) && $tierAttr !== ''
                => AppTier::tryFrom($tierAttr) ?? AppTier::tryFromProfile($tierAttr),
            default => null,
        };
        if ($resolved !== null) {
            return $resolved;
        }

        $basePath = strtolower(trim((string) $request->getAttribute('base_path', ''), '/'));

        return $basePath !== '' ? AppTier::tryFromProfile($basePath) : null;
    }

    /**
     * Resolves tier from HTTP Host or trusted proxy forwarded host headers.
     */
    private function resolveTierFromHost(ServerRequestInterface $request): ?AppTier
    {
        $host = ClientIpResolver::fromEnvironment()->resolveHost($request);

        return $host !== '' ? AppTier::tryFromHost($host) : null;
    }

    /**
     * Resolves tier from explicit X-Ammonly-Tier or X-Tier header.
     */
    private function resolveTierFromHeader(ServerRequestInterface $request): ?AppTier
    {
        $header = $request->getHeaderLine('X-Ammonly-Tier')
            ?: $request->getHeaderLine('X-Tier')
            ?: $request->getHeaderLine('X-App-Tier');
        if ($header !== '') {
            return AppTier::tryFromProfile($header);
        }

        return null;
    }

    /**
     * Resolves default tier for localhost / internal loopback requests without domain indicator.
     */
    private function resolveFallbackTier(ServerRequestInterface $request): ?AppTier
    {
        $host = $request->getHeaderLine('Host') ?: $request->getUri()->getHost();
        $clean = strtolower(trim(explode(':', $host)[0]));

        if ($clean === '' || $clean === 'localhost' || $clean === '127.0.0.1') {
            return (defined('AMMONLY_APP_PROFILE') ? AppTier::tryFromProfile(AMMONLY_APP_PROFILE) : null)
                ?? AppTier::Panel;
        }

        return null;
    }
}
