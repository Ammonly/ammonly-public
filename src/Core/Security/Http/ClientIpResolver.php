<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver;

/**
 * Resolves the originating client IP address of a request.
 *
 * Forwarding headers (X-Real-IP, X-Forwarded-For) are honoured only when the immediate peer
 * (REMOTE_ADDR) is a trusted reverse proxy. Trusted proxies support exact addresses and CIDR
 * ranges (rule AUTH-07). X-Forwarded-For is walked right-to-left, skipping trusted hops.
 *
 * @package App\Core\Security\Http
 */
final readonly class ClientIpResolver
{
    private const string LOCAL_IP = '127.0.0.1';
    private const array DEFAULT_TRUSTED_PROXIES = [self::LOCAL_IP, '::1'];
    private const string ENV_TRUSTED_PROXIES = 'TRUSTED_PROXIES';
    private const string ENV_TRUST_REAL_IP = 'TRUST_X_REAL_IP';

    /**
     * ClientIpResolver constructor.
     *
     * @param list<string> $trustedProxies    Exact IP addresses or CIDR ranges of trusted reverse proxies.
     * @param bool         $trustRealIpHeader Whether to honour X-Real-IP as fallback when X-Forwarded-For is absent.
     */
    public function __construct(
        private array $trustedProxies = self::DEFAULT_TRUSTED_PROXIES,
        private bool $trustRealIpHeader = false
    ) {
    }

    /**
     * Creates a resolver using default local proxies plus the comma separated TRUSTED_PROXIES variable.
     */
    public static function fromEnvironment(): self
    {
        $raw = (string) ($_ENV[self::ENV_TRUSTED_PROXIES] ?? getenv(self::ENV_TRUSTED_PROXIES) ?: '');
        $extra = array_filter(array_map('trim', explode(',', $raw)), static fn(string $v): bool => $v !== '');
        $rawTrustRealIp = strtolower(trim(
            (string) ($_ENV[self::ENV_TRUST_REAL_IP] ?? getenv(self::ENV_TRUST_REAL_IP) ?: '')
        ));
        $trustRealIp = in_array($rawTrustRealIp, ['1', 'true', 'yes', 'on'], true);

        return new self(array_values(array_unique([...self::DEFAULT_TRUSTED_PROXIES, ...$extra])), $trustRealIp);
    }

    /**
     * Resolves the client IP address for rate limiting, auditing and logging.
     *
     * A missing REMOTE_ADDR (CLI, internal sub-requests) is treated as the local loopback peer.
     *
     * @param ServerRequestInterface $request Incoming request.
     * @return string Validated client IP address.
     */
    public function resolve(ServerRequestInterface $request): string
    {
        $proxyAttrIp = $request->getAttribute(TrustedHostsNetworkResolver::ATTRIBUTE_REQUEST_CLIENT_IP);
        if (is_string($proxyAttrIp) && filter_var($proxyAttrIp, FILTER_VALIDATE_IP) !== false) {
            return $proxyAttrIp;
        }

        $serverParams = $request->getServerParams();
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? self::LOCAL_IP));
        $peer = filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : self::LOCAL_IP;
        $realIp = $request->getHeaderLine('X-Real-IP');
        if ($realIp === '') {
            $realIp = (string) ($serverParams['HTTP_X_REAL_IP'] ?? '');
        }
        $forwardedFor = $request->getHeaderLine('X-Forwarded-For');
        if ($forwardedFor === '') {
            $forwardedFor = (string) ($serverParams['HTTP_X_FORWARDED_FOR'] ?? '');
        }

        return $this->isTrustedPeer($serverParams)
            ? ($this->extractForwardedFromHeaders($realIp, $forwardedFor) ?? $peer)
            : $peer;
    }

    /**
     * Resolves the client IP address from raw server parameters (`REMOTE_ADDR`, `HTTP_X_*`).
     *
     * @param array<string, mixed> $serverParams Raw server parameter map.
     * @return string Validated client IP address.
     */
    public function resolveServerParams(array $serverParams): string
    {
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? self::LOCAL_IP));
        $peer = filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : self::LOCAL_IP;
        if (!$this->isTrustedPeer($serverParams)) {
            return $peer;
        }

        return $this->extractForwardedFromHeaders(
            (string) ($serverParams['HTTP_X_REAL_IP'] ?? ''),
            (string) ($serverParams['HTTP_X_FORWARDED_FOR'] ?? '')
        ) ?? $peer;
    }

    /**
     * Resolves the effective request host, honouring `X-Forwarded-Host` only from trusted proxies.
     *
     * @param ServerRequestInterface $request Incoming request.
     * @return string Effective host string (empty when no host claim is present).
     */
    public function resolveHost(ServerRequestInterface $request): string
    {
        $forwarded = $this->isTrustedPeer($request->getServerParams())
            ? $this->lastForwardedHost($request->getHeaderLine('X-Forwarded-Host'))
            : '';
        $fallback = trim($request->getHeaderLine('Host') ?: $request->getUri()->getHost());

        return $forwarded !== '' ? $forwarded : $fallback;
    }

    /**
     * Resolves the effective host from raw server parameters (`HTTP_X_FORWARDED_HOST` / `HTTP_HOST`).
     *
     * @param array<string, mixed> $serverParams Raw server parameter map.
     * @return string Effective host string.
     */
    public function resolveServerHost(array $serverParams): string
    {
        $forwarded = $this->isTrustedPeer($serverParams)
            ? $this->lastForwardedHost((string) ($serverParams['HTTP_X_FORWARDED_HOST'] ?? ''))
            : '';

        return $forwarded !== '' ? $forwarded : trim((string) ($serverParams['HTTP_HOST'] ?? ''));
    }

    /**
     * Checks whether a PSR-7 request arrived over HTTPS, honouring `X-Forwarded-Proto` only from trusted proxies.
     */
    public static function isHttps(ServerRequestInterface $request): bool
    {
        return self::fromEnvironment()->isRequestHttps($request);
    }

    /**
     * Checks whether raw server parameters indicate HTTPS, honouring `HTTP_X_FORWARDED_PROTO` only from trusted peers.
     *
     * @param array<string, mixed>|null $serverParams Raw server parameter map (defaults to `$_SERVER`).
     */
    public static function isServerHttps(?array $serverParams = null): bool
    {
        return self::fromEnvironment()->isServerParamsHttps($serverParams ?? $_SERVER);
    }

    /**
     * Resolves canonical scheme (`http` or `https`), honouring `X-Forwarded-Proto` only from trusted proxies.
     */
    public static function resolveScheme(ServerRequestInterface $request): string
    {
        return self::fromEnvironment()->resolveRequestScheme($request);
    }

    public function isRequestHttps(ServerRequestInterface $request): bool
    {
        $serverParams = $request->getServerParams();
        if (strtolower($request->getUri()->getScheme()) === 'https' || $this->hasDirectTlsServerParams($serverParams)) {
            return true;
        }
        if (!$this->isTrustedPeer($serverParams)) {
            return false;
        }
        $rawProto = $request->getHeaderLine('X-Forwarded-Proto')
            ?: (string) ($serverParams['HTTP_X_FORWARDED_PROTO'] ?? '');

        return $this->lastForwardedProto($rawProto) === 'https';
    }

    /** @param array<string, mixed> $serverParams */
    public function isServerParamsHttps(array $serverParams): bool
    {
        if ($this->hasDirectTlsServerParams($serverParams)) {
            return true;
        }
        if (!$this->isTrustedPeer($serverParams)) {
            return false;
        }

        return $this->lastForwardedProto((string) ($serverParams['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public function resolveRequestScheme(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        if ($this->isTrustedPeer($serverParams)) {
            $rawProto = $request->getHeaderLine('X-Forwarded-Proto')
                ?: (string) ($serverParams['HTTP_X_FORWARDED_PROTO'] ?? '');
            $proto = $this->lastForwardedProto($rawProto);
            if ($proto === 'https' || $proto === 'http') {
                return $proto;
            }
        }
        if ($this->hasDirectTlsServerParams($serverParams) || strtolower($request->getUri()->getScheme()) === 'https') {
            return 'https';
        }

        return strtolower($request->getUri()->getScheme()) === 'http' ? 'http' : 'https';
    }

    /** @param array<string, mixed> $serverParams */
    private function hasDirectTlsServerParams(array $serverParams): bool
    {
        $https = strtolower(trim((string) ($serverParams['HTTPS'] ?? '')));

        return ($https !== '' && $https !== 'off' && $https !== '0')
            || (int) ($serverParams['SERVER_PORT'] ?? 0) === 443
            || strtolower(trim((string) ($serverParams['REQUEST_SCHEME'] ?? ''))) === 'https';
    }

    private function lastForwardedProto(string $rawProto): string
    {
        $entries = array_values(array_filter(
            array_map('trim', explode(',', $rawProto)),
            static fn(string $entry): bool => $entry !== ''
        ));

        return $entries !== [] ? strtolower($entries[array_key_last($entries)]) : '';
    }

    /**
     * Checks whether an IP address belongs to the configured trusted proxy list.
     */
    public function isTrustedProxy(string $ip): bool
    {
        return array_any(
            $this->trustedProxies,
            static fn(string $range): bool => IpRangeMatcher::matches($ip, $range)
        );
    }

    /**
     * Checks whether the immediate peer in server parameters is a valid trusted reverse proxy.
     * Fails closed when `REMOTE_ADDR` is missing or empty.
     *
     * @param array<string, mixed> $serverParams Raw server parameter map.
     */
    public function isTrustedServerPeer(array $serverParams): bool
    {
        return $this->isTrustedPeer($serverParams);
    }

    /**
     * Checks whether the immediate peer in server parameters is a valid trusted reverse proxy.
     *
     * @param array<string, mixed> $serverParams Raw server parameter map.
     */
    private function isTrustedPeer(array $serverParams): bool
    {
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? ''));

        return $remoteAddr !== ''
            && filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false
            && $this->isTrustedProxy($remoteAddr);
    }

    private function lastForwardedHost(string $rawForwardedHost): string
    {
        $entries = array_values(array_filter(
            array_map('trim', explode(',', $rawForwardedHost)),
            static fn(string $entry): bool => $entry !== ''
        ));

        return $entries !== [] ? $entries[array_key_last($entries)] : '';
    }

    /**
     * Extracts the client IP from forwarding headers set by a trusted proxy.
     *
     * Walks `X-Forwarded-For` right-to-left skipping trusted hops as the primary source.
     * Falls back to `X-Real-IP` only when explicitly enabled via `$trustRealIpHeader`.
     */
    private function extractForwardedFromHeaders(string $rawRealIp, string $rawForwardedFor): ?string
    {
        if (trim($rawForwardedFor) !== '') {
            $hops = array_reverse(array_map('trim', explode(',', $rawForwardedFor)));
            $resolved = array_find(
                $hops,
                fn(string $hop): bool => filter_var($hop, FILTER_VALIDATE_IP) !== false && !$this->isTrustedProxy($hop)
            );
            if ($resolved !== null) {
                return $resolved;
            }
        }

        if ($this->trustRealIpHeader) {
            $realIp = trim($rawRealIp);
            if (filter_var($realIp, FILTER_VALIDATE_IP) !== false && !$this->isTrustedProxy($realIp)) {
                return $realIp;
            }
        }

        return null;
    }
}
