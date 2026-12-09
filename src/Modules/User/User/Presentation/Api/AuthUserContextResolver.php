<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\IpRangeMatcher;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver;

/**
 * Resolves verified client IP address and HTTP protocol version from PSR-7 request and proxy headers.
 *
 * @package App\Modules\User\Presentation\Api
 */
final readonly class AuthUserContextResolver
{
    private const string IP_LOCALHOST = '127.0.0.1';
    private const array DEFAULT_TRUSTED_PROXIES = [self::IP_LOCALHOST, '::1'];

    /**
     * Resolves client IP address considering verified trusted proxy headers and CIDR subnets.
     */
    public function resolveClientIp(ServerRequestInterface $request): string
    {
        $proxyAttrIp = $request->getAttribute(TrustedHostsNetworkResolver::ATTRIBUTE_REQUEST_CLIENT_IP);
        if (is_string($proxyAttrIp) && filter_var($proxyAttrIp, FILTER_VALIDATE_IP) !== false) {
            return $proxyAttrIp;
        }

        $serverParams = $request->getServerParams();
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? self::IP_LOCALHOST));
        $trustedProxies = $this->resolveTrustedProxies();

        if (
            filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false
            && IpRangeMatcher::matchesAny($remoteAddr, $trustedProxies)
        ) {
            $proxyIp = $this->extractProxyIp($request, $serverParams, $trustedProxies);
            if ($proxyIp !== null) {
                return $proxyIp;
            }
        }

        return filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : self::IP_LOCALHOST;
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
        return match ($tier) {
            AppTier::panel()    => 'administrator',
            AppTier::helpdesk() => 'helpdesk_user',
            AppTier::crm()      => 'crm_user',
            AppTier::shop()     => 'shop_customer',
            default             => $tier->value . '_user',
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

    /**
     * @return list<string>
     */
    private function resolveTrustedProxies(): array
    {
        $trustedEnv = (string) ($_ENV['TRUSTED_PROXIES'] ?? getenv('TRUSTED_PROXIES') ?: '');
        $trustedProxies = self::DEFAULT_TRUSTED_PROXIES;
        if ($trustedEnv !== '') {
            $extra = array_filter(
                array_map('trim', explode(',', $trustedEnv)),
                fn(string $entry): bool => $this->isValidTrustedProxyEntry($entry)
            );
            $trustedProxies = array_values(array_unique(array_merge($trustedProxies, $extra)));
        }

        return $trustedProxies;
    }

    private function isValidTrustedProxyEntry(string $entry): bool
    {
        if ($entry === '' || $entry === '*') {
            return false;
        }
        if (!str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        [$subnet, $bits] = explode('/', $entry, 2);
        $maxBits = str_contains($subnet, ':') ? 128 : 32;

        return filter_var($subnet, FILTER_VALIDATE_IP) !== false
            && ctype_digit($bits)
            && (int) $bits >= 1
            && (int) $bits <= $maxBits;
    }

    /**
     * Extracts rightmost-untrusted client IP from `X-Forwarded-For` before falling back to `X-Real-IP`.
     *
     * @param array<string, mixed> $serverParams
     * @param list<string> $trustedProxies
     */
    private function extractProxyIp(
        ServerRequestInterface $request,
        array $serverParams,
        array $trustedProxies
    ): ?string {
        $forwarded = trim($request->getHeaderLine('X-Forwarded-For'));
        if ($forwarded === '' && !empty($serverParams['HTTP_X_FORWARDED_FOR'])) {
            $forwarded = trim((string) $serverParams['HTTP_X_FORWARDED_FOR']);
        }
        if ($forwarded !== '') {
            $validHops = array_values(array_filter(
                array_map('trim', explode(',', $forwarded)),
                static fn(string $hop): bool => filter_var($hop, FILTER_VALIDATE_IP) !== false
            ));
            for ($i = count($validHops) - 1; $i >= 0; $i--) {
                if (!IpRangeMatcher::matchesAny($validHops[$i], $trustedProxies)) {
                    return $validHops[$i];
                }
            }
            if ($validHops !== []) {
                return $validHops[0];
            }
        }

        $realIp = trim($request->getHeaderLine('X-Real-IP'));
        if ($realIp === '' && !empty($serverParams['HTTP_X_REAL_IP'])) {
            $realIp = trim((string) $serverParams['HTTP_X_REAL_IP']);
        }

        return filter_var($realIp, FILTER_VALIDATE_IP) !== false ? $realIp : null;
    }
}
