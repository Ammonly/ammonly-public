<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Maps\Application\Service\IpGeolocationService;
use App\Modules\Workspace\Desk\Maps\Infrastructure\GeoIp\MaxMindMmdbReader;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves 2-letter ISO 3166-1 alpha-2 country codes in `< 1 ms` without external network I/O.
 *
 * Resolution order:
 * 1. Trusted reverse-proxy GeoIP headers (`CF-IPCountry`, `X-Country-Code`, `X-GeoIP-Country-Code`)
 *    honoured strictly when `ClientIpResolver::isTrustedServerPeer()` is true.
 * 2. Local SQL cache (`{prefix}core_ip_geo_cache`) + local MaxMind `.mmdb` database (`City` or `Country`).
 *
 * @package App\Core\Security\Http
 */
final readonly class ClientCountryResolver
{
    private const array BLOCKED_PSEUDO_CODES = ['XX', 'T1', 'ZZ', 'AA'];
    private const array COUNTRY_HEADERS = ['CF-IPCountry', 'X-Country-Code', 'X-GeoIP-Country-Code'];
    private const array SERVER_COUNTRY_KEYS = [
        'HTTP_CF_IPCOUNTRY',
        'HTTP_X_COUNTRY_CODE',
        'HTTP_X_GEOIP_COUNTRY_CODE',
    ];

    private ClientIpResolver $ipResolver;
    private ?IpGeolocationService $geoService;

    public function __construct(
        ?ClientIpResolver $ipResolver = null,
        ?IpGeolocationService $geoService = null,
        ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?string $projectRoot = null,
    ) {
        $this->ipResolver = $ipResolver ?? ClientIpResolver::fromEnvironment();
        $this->geoService = $geoService ?? $this->createDefaultLocalGeoService($pdo, $tablePrefix, $projectRoot);
    }

    public function resolveFromRequest(ServerRequestInterface $request, ?string $resolvedIp = null): ?string
    {
        if ($this->ipResolver->isTrustedServerPeer($request->getServerParams())) {
            foreach (self::COUNTRY_HEADERS as $header) {
                $normalized = self::normalizeIsoCountryCode($request->getHeaderLine($header));
                if ($normalized !== null) {
                    return $normalized;
                }
            }
        }

        $ip = $resolvedIp ?? $this->ipResolver->resolve($request);

        return $this->resolveFromIp($ip);
    }

    /** @param array<string, mixed> $serverParams */
    public function resolveFromServerParams(array $serverParams, ?string $resolvedIp = null): ?string
    {
        if ($this->ipResolver->isTrustedServerPeer($serverParams)) {
            foreach (self::SERVER_COUNTRY_KEYS as $key) {
                $raw = isset($serverParams[$key]) ? (string) $serverParams[$key] : '';
                $normalized = self::normalizeIsoCountryCode($raw);
                if ($normalized !== null) {
                    return $normalized;
                }
            }
        }

        $ip = $resolvedIp ?? $this->ipResolver->resolveServerParams($serverParams);

        return $this->resolveFromIp($ip);
    }

    public function resolveFromIp(?string $ipAddress): ?string
    {
        $cleanIp = trim((string) $ipAddress);
        if ($cleanIp === '' || $this->geoService === null) {
            return null;
        }

        $dto = $this->geoService->resolveIpLocalOnly($cleanIp);

        return self::normalizeIsoCountryCode($dto?->countryCode);
    }

    public static function normalizeIsoCountryCode(?string $rawCode): ?string
    {
        $upper = strtoupper(trim((string) $rawCode));
        if (preg_match('/^[A-Z]{2}$/', $upper) !== 1) {
            return null;
        }

        return in_array($upper, self::BLOCKED_PSEUDO_CODES, true) ? null : $upper;
    }

    private function createDefaultLocalGeoService(
        ?PDO $pdo,
        ?string $tablePrefix,
        ?string $projectRoot,
    ): ?IpGeolocationService {
        $mmdbPath = $this->discoverLocalMmdbPath($projectRoot);
        if ($pdo === null && $mmdbPath === null) {
            return null;
        }

        $reader = $mmdbPath !== null ? new MaxMindMmdbReader($mmdbPath) : null;
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();

        return new IpGeolocationService(
            pdo:                $pdo,
            mmdbReader:         $reader,
            tablePrefix:        $prefix,
            enableHttpFallback: false
        );
    }

    private function discoverLocalMmdbPath(?string $projectRoot): ?string
    {
        $root = $projectRoot ?? dirname(__DIR__, 4);
        $candidates = [
            $root . '/storage/geoip/GeoLite2-City.mmdb',
            $root . '/storage/geoip/GeoLite2-Country.mmdb',
            $root . '/storage/geoip/dbip-country-lite.mmdb',
        ];

        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }
}
