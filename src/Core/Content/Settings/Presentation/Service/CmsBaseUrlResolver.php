<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\TierMountPrefixResolver;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Shared\Http\Psr7HostHeaderNormalizer;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves canonical external storefront base URL (`https://<domain>`) and profile path prefix (`''` vs `'/cms'`).
 *
 * Prevents relative `<link rel="canonical">`, `og:url`, and `og:image` attributes while handling duplicate
 * PSR-7 `Host` headers and multi-server standalone-node configurations (`domains.tiers.shop` / `domains.base_url`).
 */
final readonly class CmsBaseUrlResolver
{
    public static function resolveBaseUrl(
        ServerRequestInterface $request,
        ?TrustedDomainService $trustedDomainService = null,
    ): string {
        $trusted = $trustedDomainService ?? new TrustedDomainService();
        $normalizedReq = Psr7HostHeaderNormalizer::normalize($request);
        $rawHost = ClientIpResolver::fromEnvironment()->resolveHost($normalizedReq);
        if ($rawHost === '') {
            $rawHost = Psr7HostHeaderNormalizer::extractSingleConsistentHost($normalizedReq);
        }

        if ($rawHost !== '' && $trusted->isHostTrusted($rawHost)) {
            $scheme = ClientIpResolver::resolveScheme($normalizedReq);
            [$cleanHost, $headerPort] = self::splitHostAndPort($rawHost);
            $uriPort = $normalizedReq->getUri()->getPort();
            $port = $headerPort ?? $uriPort;
            $portSuffix = ($port !== null && $port !== 80 && $port !== 443) ? ":{$port}" : '';

            return "{$scheme}://{$cleanHost}{$portSuffix}";
        }

        return self::resolveConfiguredFallbackBaseUrl();
    }

    public static function resolveShopPathPrefix(
        ?ServerRequestInterface $request = null,
        string $activeProfile = '',
    ): string {
        if ($request !== null) {
            $attrBase = $request->getAttribute('base_path');
            if (is_string($attrBase)) {
                $trimmed = rtrim(trim($attrBase), '/');
                return $trimmed === '' ? '' : '/' . ltrim($trimmed, '/');
            }
        }

        $tier = ActiveTierContext::tier();
        $envProfile = (string) (
            $_SERVER['AMMONLY_APP_PROFILE'] ?? $_ENV['AMMONLY_APP_PROFILE'] ?? getenv('AMMONLY_APP_PROFILE') ?: ''
        );
        $constProfile = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '';
        $isStandaloneNode = in_array($tier->value, [$activeProfile, $constProfile, $envProfile], true);

        $path = $request !== null ? $request->getUri()->getPath() : '';
        $tierRoute = $tier->route();
        if ($tierRoute !== '/' && ($path === $tierRoute || str_starts_with($path, $tierRoute . '/'))) {
            return $tierRoute;
        }

        return TierMountPrefixResolver::resolve($tier, $path, $isStandaloneNode);
    }

    public static function qualifyUrl(string $pathOrUrl, string $baseUrl): string
    {
        $cleanBase = rtrim(trim($baseUrl), '/');
        $isRelPath = $pathOrUrl !== '' && str_starts_with($pathOrUrl, '/') && !str_starts_with($pathOrUrl, '//');
        if ($cleanBase === '' || !$isRelPath) {
            return $pathOrUrl;
        }

        return $cleanBase . $pathOrUrl;
    }

    /**
     * Builds shared Twig SEO/base-URL view context keys for any web-feature tier controller or synchronizer.
     *
     * @return array{app_base_url: string, shop_path_prefix: string, tier_base_path: string, base_path: string}
     */
    public static function buildSeoViewGlobals(
        ServerRequestInterface $request,
        string $activeProfile = '',
        ?TrustedDomainService $trustedDomainService = null,
    ): array {
        $prefix = self::resolveShopPathPrefix($request, $activeProfile);

        return [
            'app_base_url'     => self::resolveBaseUrl($request, $trustedDomainService),
            'shop_path_prefix' => $prefix,
            'tier_base_path'   => $prefix,
            'base_path'        => $prefix,
        ];
    }

    private static function resolveConfiguredFallbackBaseUrl(): string
    {
        $config = InstallerConfigLoader::load();
        $domains = is_array($config['domains'] ?? null) ? $config['domains'] : [];
        $tiers = is_array($domains['tiers'] ?? null) ? $domains['tiers'] : [];
        $activeKey = ActiveTierContext::tier()->value;

        $candidates = [
            is_string($tiers[$activeKey] ?? null) ? $tiers[$activeKey] : '',
            is_string($tiers['cms'] ?? null) ? $tiers['cms'] : '',
            is_string($domains['base_url'] ?? null) ? $domains['base_url'] : '',
            (string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? '')),
            (string) (getenv('APP_BASE_URL') ?: ($_ENV['APP_BASE_URL'] ?? '')),
        ];

        foreach ($candidates as $candidate) {
            $clean = rtrim(trim($candidate), '/');
            if ($clean === '' || !preg_match('#^https?://[a-z0-9.\[\]:-]+$#i', $clean)) {
                continue;
            }
            $host = strtolower((string) parse_url($clean, PHP_URL_HOST));
            if ($host !== '' && $host !== 'ingress') {
                return $clean;
            }
        }

        return 'https://localhost';
    }

    /**
     * @return array{0: string, 1: ?int}
     */
    private static function splitHostAndPort(string $rawHost): array
    {
        $trimmed = trim($rawHost);
        if (str_starts_with($trimmed, '[')) {
            $endBracket = strpos($trimmed, ']');
            if ($endBracket !== false) {
                $ipv6 = strtolower(substr($trimmed, 0, $endBracket + 1));
                $rest = substr($trimmed, $endBracket + 1);
                $port = str_starts_with($rest, ':') && ctype_digit(substr($rest, 1))
                    ? (int) substr($rest, 1)
                    : null;

                return [$ipv6, $port];
            }
        }

        $parts = explode(':', $trimmed, 2);
        $host = strtolower(trim($parts[0]));
        $port = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : null;

        return [$host, $port];
    }
}
