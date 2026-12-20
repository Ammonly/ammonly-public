<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ServerRequestInterface;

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
    public const string ATTRIBUTE_REQUEST_CLIENT_IP = 'requestClientIp';
    public const string HEADER_FORWARDED_FOR = 'X-Forwarded-For';

    private const string LOCAL_IP = '127.0.0.1';
    private const array DEFAULT_TRUSTED_PROXIES = [self::LOCAL_IP, '::1'];
    private const string ENV_TRUSTED_PROXIES = 'TRUSTED_PROXIES';
    private const string ENV_TRUST_REAL_IP = 'TRUST_X_REAL_IP';
    private const string ENV_TRUST_FORWARDED = 'TRUST_FORWARDED_HEADER';

    public function __construct(
        private array $trustedProxies = self::DEFAULT_TRUSTED_PROXIES,
        private bool $trustRealIpHeader = false,
        private bool $trustForwardedHeader = false
    ) {
    }

    public static function fromEnvironment(): self
    {
        $rawFwd = strtolower(trim(
            (string) ($_ENV[self::ENV_TRUST_FORWARDED] ?? getenv(self::ENV_TRUST_FORWARDED) ?: '')
        ));
        return new self(
            self::trustedProxiesFromEnvironment(),
            self::trustRealIpFromEnvironment(),
            in_array($rawFwd, ['1', 'true', 'yes', 'on'], true)
        );
    }

    /**
     * Returns default local proxies merged with validated entries from TRUSTED_PROXIES.
     *
     * @return list<string>
     */
    public static function trustedProxiesFromEnvironment(): array
    {
        $raw = (string) ($_ENV[self::ENV_TRUSTED_PROXIES] ?? getenv(self::ENV_TRUSTED_PROXIES) ?: '');

        return array_values(array_unique([...self::DEFAULT_TRUSTED_PROXIES, ...self::parseTrustedProxiesList($raw)]));
    }

    /**
     * Returns whether X-Real-IP fallback is explicitly enabled via TRUST_X_REAL_IP.
     */
    public static function trustRealIpFromEnvironment(): bool
    {
        $rawTrustRealIp = strtolower(trim(
            (string) ($_ENV[self::ENV_TRUST_REAL_IP] ?? getenv(self::ENV_TRUST_REAL_IP) ?: '')
        ));

        return in_array($rawTrustRealIp, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Parses a comma-separated list of trusted proxy IPs or strict CIDRs (rejecting wildcards and /0 ranges).
     *
     * @return list<string>
     */
    public static function parseTrustedProxiesList(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn(string $entry): bool => self::isValidTrustedProxyEntry($entry)
        )));
    }

    /**
     * Validates a single trusted proxy IP address or CIDR subnet, rejecting wildcards, aliases, and /0 prefixes.
     */
    public static function isValidTrustedProxyEntry(string $entry): bool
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
     * Resolves the client IP address for rate limiting, auditing and logging.
     *
     * A missing REMOTE_ADDR (CLI, internal sub-requests) is treated as the local loopback peer.
     *
     * @param ServerRequestInterface $request Incoming request.
     * @return string Validated client IP address.
     */
    public function resolve(ServerRequestInterface $request): string
    {
        $proxyAttrIp = $request->getAttribute(self::ATTRIBUTE_REQUEST_CLIENT_IP);
        if (is_string($proxyAttrIp) && filter_var($proxyAttrIp, FILTER_VALIDATE_IP) !== false) {
            return $proxyAttrIp;
        }

        $serverParams = $request->getServerParams();
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? self::LOCAL_IP));
        $peer = filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : self::LOCAL_IP;
        if (!$this->isTrustedPeer($serverParams)) {
            return $peer;
        }
        $forwarded = $request->getHeaderLine('Forwarded') ?: (string) ($serverParams['HTTP_FORWARDED'] ?? '');
        if ($this->trustForwardedHeader && trim($forwarded) !== '') {
            $chain = Rfc7239ForwardedHeaderParser::parse($forwarded, $peer, $this->trustedProxies);
            $resolved = $chain !== null ? $chain['ip'] : $peer;
        } else {
            $realIp = $request->getHeaderLine('X-Real-IP') ?: (string) ($serverParams['HTTP_X_REAL_IP'] ?? '');
            $fwdFor = $request->getHeaderLine('X-Forwarded-For')
                ?: (string) ($serverParams['HTTP_X_FORWARDED_FOR'] ?? '');
            $resolved = $this->extractForwardedFromHeaders($realIp, $fwdFor) ?? $peer;
        }

        return $resolved;
    }

    /** @param array<string, mixed> $serverParams */
    public function resolveServerParams(array $serverParams): string
    {
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? self::LOCAL_IP));
        $peer = filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : self::LOCAL_IP;
        if (!$this->isTrustedPeer($serverParams)) {
            return $peer;
        }
        $forwarded = (string) ($serverParams['HTTP_FORWARDED'] ?? '');
        if ($this->trustForwardedHeader && trim($forwarded) !== '') {
            $chain = Rfc7239ForwardedHeaderParser::parse($forwarded, $peer, $this->trustedProxies);
            return $chain !== null ? $chain['ip'] : $peer;
        }

        return $this->extractForwardedFromHeaders(
            (string) ($serverParams['HTTP_X_REAL_IP'] ?? ''),
            (string) ($serverParams['HTTP_X_FORWARDED_FOR'] ?? '')
        ) ?? $peer;
    }

    /**
     * Resolves the effective request host, honouring `Forwarded` / `X-Forwarded-Host` only from trusted proxies.
     */
    public function resolveHost(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        $chain = $this->parseTrustedForwardedChain($serverParams, $request);
        $forwarded = $chain['host'] ?? ($this->isTrustedPeer($serverParams)
            ? Rfc7239ForwardedHeaderParser::rightmostToken($request->getHeaderLine('X-Forwarded-Host'))
            : '');
        $fallback = trim($request->getHeaderLine('Host') ?: $request->getUri()->getHost());

        return $forwarded !== '' ? $forwarded : $fallback;
    }

    /**
     * Resolves the effective host from raw server parameters (`HTTP_FORWARDED`, `HTTP_X_FORWARDED_HOST`, `HTTP_HOST`).
     *
     * @param array<string, mixed> $serverParams
     */
    public function resolveServerHost(array $serverParams): string
    {
        $chain = $this->parseTrustedForwardedChain($serverParams);
        $forwarded = $chain['host'] ?? ($this->isTrustedPeer($serverParams)
            ? Rfc7239ForwardedHeaderParser::rightmostToken((string) ($serverParams['HTTP_X_FORWARDED_HOST'] ?? ''))
            : '');

        return $forwarded !== '' ? $forwarded : trim((string) ($serverParams['HTTP_HOST'] ?? ''));
    }

    /** Checks whether a PSR-7 request arrived over HTTPS, honouring forwarded headers only from trusted proxies. */
    public static function isHttps(ServerRequestInterface $request): bool
    {
        return self::fromEnvironment()->isRequestHttps($request);
    }

    /** @param array<string, mixed>|null $serverParams */
    public static function isServerHttps(?array $serverParams = null): bool
    {
        return self::fromEnvironment()->isServerParamsHttps($serverParams ?? $_SERVER);
    }

    /** Resolves canonical scheme (`http` or `https`), honouring forwarded headers only from trusted proxies. */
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
        $chain = $this->parseTrustedForwardedChain($serverParams, $request);
        $rawProto = $request->getHeaderLine('X-Forwarded-Proto')
            ?: (string) ($serverParams['HTTP_X_FORWARDED_PROTO'] ?? '');
        $proto = $chain['proto'] ?? strtolower(Rfc7239ForwardedHeaderParser::rightmostToken($rawProto));

        return $proto === 'https';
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
        $chain = $this->parseTrustedForwardedChain($serverParams);
        $proto = $chain['proto'] ?? strtolower(
            Rfc7239ForwardedHeaderParser::rightmostToken((string) ($serverParams['HTTP_X_FORWARDED_PROTO'] ?? ''))
        );

        return $proto === 'https';
    }

    public function resolveRequestScheme(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        if ($this->isTrustedPeer($serverParams)) {
            $chain = $this->parseTrustedForwardedChain($serverParams, $request);
            $rawProto = $request->getHeaderLine('X-Forwarded-Proto')
                ?: (string) ($serverParams['HTTP_X_FORWARDED_PROTO'] ?? '');
            $proto = $chain['proto'] ?? strtolower(Rfc7239ForwardedHeaderParser::rightmostToken($rawProto));
            if ($proto === 'https' || $proto === 'http') {
                return $proto;
            }
        }
        if ($this->hasDirectTlsServerParams($serverParams) || strtolower($request->getUri()->getScheme()) === 'https') {
            return 'https';
        }

        return strtolower($request->getUri()->getScheme()) === 'http' ? 'http' : 'https';
    }

    /**
     * @param array<string, mixed> $serverParams
     * @return array{ip: string, proto: ?string, host: ?string}|null
     */
    private function parseTrustedForwardedChain(
        array $serverParams,
        ?ServerRequestInterface $request = null,
    ): ?array {
        if (!$this->trustForwardedHeader || !$this->isTrustedPeer($serverParams)) {
            return null;
        }
        $fromRequest = $request !== null ? $request->getHeaderLine('Forwarded') : '';
        $raw = $fromRequest !== '' ? $fromRequest : (string) ($serverParams['HTTP_FORWARDED'] ?? '');
        if (trim($raw) === '') {
            return null;
        }
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? self::LOCAL_IP));
        $peer = filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : self::LOCAL_IP;

        return Rfc7239ForwardedHeaderParser::parse($raw, $peer, $this->trustedProxies);
    }

    /** @param array<string, mixed> $serverParams */
    private function hasDirectTlsServerParams(array $serverParams): bool
    {
        $https = strtolower(trim((string) ($serverParams['HTTPS'] ?? '')));

        return ($https !== '' && $https !== 'off' && $https !== '0')
            || (int) ($serverParams['SERVER_PORT'] ?? 0) === 443
            || strtolower(trim((string) ($serverParams['REQUEST_SCHEME'] ?? ''))) === 'https';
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

    /**
     * Extracts the client IP from forwarding headers set by a trusted proxy.
     *
     * Walks `X-Forwarded-For` right-to-left skipping trusted hops as the primary source.
     * Falls back to `X-Real-IP` only when explicitly enabled via `$trustRealIpHeader`.
     */
    private function extractForwardedFromHeaders(string $rawRealIp, string $rawForwardedFor): ?string
    {
        if (trim($rawForwardedFor) !== '') {
            return $this->walkForwardedForHops($rawForwardedFor, $rawRealIp);
        }

        return $this->resolveRealIpFallback($rawRealIp);
    }

    /**
     * Walks `X-Forwarded-For` right-to-left and fails closed immediately at the first invalid hop.
     */
    private function walkForwardedForHops(string $rawForwardedFor, string $rawRealIp): ?string
    {
        $hops = array_reverse(array_map('trim', explode(',', $rawForwardedFor)));
        foreach ($hops as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                return null;
            }
            if (!$this->isTrustedProxy($hop)) {
                return $hop;
            }
        }

        return $this->resolveRealIpFallback($rawRealIp);
    }

    private function resolveRealIpFallback(string $rawRealIp): ?string
    {
        if (!$this->trustRealIpHeader) {
            return null;
        }
        $realIp = trim($rawRealIp);

        return filter_var($realIp, FILTER_VALIDATE_IP) !== false && !$this->isTrustedProxy($realIp)
            ? $realIp
            : null;
    }
}
