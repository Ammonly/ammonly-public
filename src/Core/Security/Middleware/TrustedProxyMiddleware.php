<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\IpRangeMatcher;
use App\Core\Security\Http\Rfc7239ForwardedHeaderParser;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 middleware resolving client IP, scheme, host, and port behind trusted reverse proxies.
 *
 * Natively parses RFC 7239 `Forwarded` header chains and delegates `X-Forwarded-*` extraction
 * to `ClientIpResolver` across exact IP and CIDR trusted proxy hops (`IpRangeMatcher`).
 *
 * @package App\Core\Security\Middleware
 */
final readonly class TrustedProxyMiddleware implements MiddlewareInterface
{
    public const string ATTRIBUTE_REQUEST_CLIENT_IP = ClientIpResolver::ATTRIBUTE_REQUEST_CLIENT_IP;

    private const array DEFAULT_TRUSTED_IPS = ['127.0.0.1', '::1'];
    private const string ENV_TRUST_FORWARDED_HEADER = 'TRUST_FORWARDED_HEADER';

    /** @var list<string> */
    private array $trustedProxies;

    private ClientIpResolver $clientIpResolver;
    private TrustedDomainService $trustedDomainService;

    /**
     * @param list<string>              $trustedProxies       List of trusted proxy IPs or CIDR ranges.
     * @param ClientIpResolver|null     $clientIpResolver     Optional client IP resolver fallback.
     * @param bool                      $trustForwardedHeader Whether to honour RFC 7239 `Forwarded` header.
     * @param TrustedDomainService|null $trustedDomainService Host allowlist validator for forwarded hosts.
     */
    public function __construct(
        array $trustedProxies = self::DEFAULT_TRUSTED_IPS,
        ?ClientIpResolver $clientIpResolver = null,
        private bool $trustForwardedHeader = false,
        ?TrustedDomainService $trustedDomainService = null,
    ) {
        $normalized = array_values(array_filter(
            array_map('trim', $trustedProxies),
            static fn(string $entry): bool => $entry !== ''
        ));
        $effectiveProxies = $normalized !== [] ? $normalized : self::DEFAULT_TRUSTED_IPS;

        $this->trustedProxies = $effectiveProxies;
        $this->clientIpResolver = $clientIpResolver ?? new ClientIpResolver($effectiveProxies);
        $this->trustedDomainService = $trustedDomainService ?? new TrustedDomainService();
    }

    /**
     * Creates middleware configured from `TRUSTED_PROXIES`, `TRUST_X_REAL_IP`, and `TRUST_FORWARDED_HEADER`.
     */
    public static function fromEnvironment(): self
    {
        return new self(
            ClientIpResolver::trustedProxiesFromEnvironment(),
            ClientIpResolver::fromEnvironment(),
            self::trustForwardedHeaderFromEnvironment(),
        );
    }

    /**
     * Returns whether RFC 7239 `Forwarded` header parsing is explicitly enabled via `TRUST_FORWARDED_HEADER`.
     */
    public static function trustForwardedHeaderFromEnvironment(): bool
    {
        $raw = strtolower(trim(
            (string) ($_ENV[self::ENV_TRUST_FORWARDED_HEADER] ?? getenv(self::ENV_TRUST_FORWARDED_HEADER) ?: '')
        ));

        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Resolves forwarded client IP and URI authority/scheme when `REMOTE_ADDR` matches `trustedProxies`.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $remoteAddr = trim((string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''));
        $isTrusted = $remoteAddr !== ''
            && filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false
            && IpRangeMatcher::matchesAny($remoteAddr, $this->trustedProxies);

        if (!$isTrusted) {
            return $handler->handle(
                $request->withAttribute(self::ATTRIBUTE_REQUEST_CLIENT_IP, $this->clientIpResolver->resolve($request))
            );
        }

        $forwardedHeader = $this->trustForwardedHeader ? trim($request->getHeaderLine('Forwarded')) : '';
        $resolved = $forwardedHeader !== ''
            ? $this->resolveRfc7239Forwarded($request, $forwardedHeader, $remoteAddr)
            : $this->resolveXForwarded($request);

        return $handler->handle($resolved);
    }

    private function resolveRfc7239Forwarded(
        ServerRequestInterface $request,
        string $forwardedHeader,
        string $fallbackPeer
    ): ServerRequestInterface {
        $chain = Rfc7239ForwardedHeaderParser::parse($forwardedHeader, $fallbackPeer, $this->trustedProxies);
        if ($chain === null) {
            return $request->withAttribute(self::ATTRIBUTE_REQUEST_CLIENT_IP, $fallbackPeer);
        }
        $updatedUri = $this->applyForwardedUri($request->getUri(), $chain['proto'], $chain['host'], null);

        return $request
            ->withUri($updatedUri)
            ->withAttribute(self::ATTRIBUTE_REQUEST_CLIENT_IP, $chain['ip']);
    }

    private function resolveXForwarded(ServerRequestInterface $request): ServerRequestInterface
    {
        $clientIp = $this->clientIpResolver->resolve($request);
        $scheme = Rfc7239ForwardedHeaderParser::normalizeScheme(
            $this->clientIpResolver->resolveRequestScheme($request)
        );
        $resolvedHost = $this->clientIpResolver->resolveHost($request);
        $port = Rfc7239ForwardedHeaderParser::parseValidPort(
            Rfc7239ForwardedHeaderParser::rightmostToken($request->getHeaderLine('X-Forwarded-Port'))
        );

        $updatedUri = $this->applyForwardedUri(
            $request->getUri(),
            $scheme,
            $resolvedHost !== '' ? $resolvedHost : null,
            $port
        );

        return $request
            ->withUri($updatedUri)
            ->withAttribute(self::ATTRIBUTE_REQUEST_CLIENT_IP, $clientIp);
    }

    private function applyForwardedUri(
        UriInterface $uri,
        ?string $scheme,
        ?string $hostHeader,
        ?int $explicitPort
    ): UriInterface {
        $next = $scheme !== null ? $uri->withScheme($scheme) : $uri;
        if ($hostHeader === null) {
            return $explicitPort !== null ? $next->withPort($explicitPort) : $next;
        }
        $hostParts = Rfc7239ForwardedHeaderParser::splitHostAndPort($hostHeader);
        if ($hostParts !== null && $this->trustedDomainService->isHostTrusted($hostParts['host'], true)) {
            $next = $next->withHost($hostParts['host'])->withPort($explicitPort ?? $hostParts['port']);
        }

        return $next;
    }
}
