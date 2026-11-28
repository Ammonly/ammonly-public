<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\IpRangeMatcher;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\ProxyMiddleware\Exception\InvalidConnectionChainItemException;
use Yiisoft\ProxyMiddleware\Exception\RfcProxyParseException;
use Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver;

/**
 * PSR-15 middleware resolving client IP, scheme, host, and port behind trusted reverse proxies.
 *
 * Wraps `Yiisoft\ProxyMiddleware\TrustedHostsNetworkResolver` (RFC 7239 `Forwarded` + `X-Forwarded-*`)
 * while supporting CIDR subnet ranges (e.g. `172.16.0.0/12`, `10.0.0.0/8`) via `IpRangeMatcher`
 * and delegating multi-hop client IP extraction to `ClientIpResolver`.
 *
 * @package App\Core\Security\Middleware
 */
final readonly class TrustedProxyMiddleware implements MiddlewareInterface
{
    private const array DEFAULT_TRUSTED_IPS = ['127.0.0.1', '::1'];

    /** @var list<string> */
    private array $trustedProxies;

    /** @var list<string> */
    private array $exactTrustedIps;

    private TrustedHostsNetworkResolver $networkResolver;
    private ClientIpResolver $clientIpResolver;

    /**
     * @param list<string>          $trustedProxies   List of trusted proxy IPs, network aliases, or CIDR ranges.
     * @param ClientIpResolver|null $clientIpResolver Optional client IP resolver fallback.
     */
    public function __construct(
        array $trustedProxies = self::DEFAULT_TRUSTED_IPS,
        ?ClientIpResolver $clientIpResolver = null,
    ) {
        $normalized = array_values(array_filter(
            array_map('trim', $trustedProxies),
            static fn(string $entry): bool => $entry !== ''
        ));
        $effectiveProxies = $normalized !== [] ? $normalized : self::DEFAULT_TRUSTED_IPS;

        $exactIps = array_values(array_filter(
            $effectiveProxies,
            static fn(string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false
        ));

        $this->trustedProxies = $effectiveProxies;
        $this->exactTrustedIps = $exactIps;
        $this->networkResolver = $exactIps !== []
            ? (new TrustedHostsNetworkResolver())->withTrustedIps($exactIps)
            : new TrustedHostsNetworkResolver();
        $this->clientIpResolver = $clientIpResolver ?? new ClientIpResolver($effectiveProxies);
    }

    /**
     * Creates middleware configured from the `TRUSTED_PROXIES` environment variable.
     */
    public static function fromEnvironment(): self
    {
        $raw = (string) ($_ENV['TRUSTED_PROXIES'] ?? getenv('TRUSTED_PROXIES') ?: '');
        $extra = array_filter(array_map('trim', explode(',', $raw)), static fn(string $v): bool => $v !== '');
        $proxies = array_values(array_unique([...self::DEFAULT_TRUSTED_IPS, ...$extra]));

        return new self($proxies, new ClientIpResolver($proxies));
    }

    /**
     * Processes the incoming request through `TrustedHostsNetworkResolver` when `REMOTE_ADDR`
     * matches `trustedProxies` (including CIDR ranges), and guarantees a validated client IP attribute.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $remoteAddr = trim((string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''));
        if ($remoteAddr === '' || !IpRangeMatcher::matchesAny($remoteAddr, $this->trustedProxies)) {
            $untrustedRequest = $request->withAttribute(
                TrustedHostsNetworkResolver::ATTRIBUTE_REQUEST_CLIENT_IP,
                $this->clientIpResolver->resolve($request)
            );
            return $handler->handle($untrustedRequest);
        }

        $resolvedRequest = $this->resolveTrustedChainRequest($request, $remoteAddr);
        $clientIp = $resolvedRequest->getAttribute(TrustedHostsNetworkResolver::ATTRIBUTE_REQUEST_CLIENT_IP);
        $fallbackIp = $this->clientIpResolver->resolve($request);
        if ($this->shouldReplaceClientIp($clientIp, $fallbackIp)) {
            $resolvedRequest = $resolvedRequest->withAttribute(
                TrustedHostsNetworkResolver::ATTRIBUTE_REQUEST_CLIENT_IP,
                $fallbackIp
            );
        }

        return $handler->handle($resolvedRequest);
    }

    private function resolveTrustedChainRequest(
        ServerRequestInterface $request,
        string $remoteAddr
    ): ServerRequestInterface {
        $capturingHandler = new class implements RequestHandlerInterface {
            public ?ServerRequestInterface $capturedRequest = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->capturedRequest = $request;
                return new Response(200);
            }
        };

        $resolver = $this->buildRequestNetworkResolver($request, $remoteAddr);
        try {
            $resolver->process($request, $capturingHandler);
            return $capturingHandler->capturedRequest ?? $request;
        } catch (RfcProxyParseException | InvalidConnectionChainItemException) {
            return $request;
        }
    }

    private function buildRequestNetworkResolver(
        ServerRequestInterface $request,
        string $remoteAddr
    ): TrustedHostsNetworkResolver {
        $matchedIps = $this->extractMatchedProxyIps($request, $remoteAddr);
        $combinedIps = array_values(array_unique([...$this->exactTrustedIps, ...$matchedIps]));

        return $combinedIps !== []
            ? $this->networkResolver->withTrustedIps($combinedIps)
            : $this->networkResolver;
    }

    /**
     * @return list<string>
     */
    private function extractMatchedProxyIps(ServerRequestInterface $request, string $remoteAddr): array
    {
        $candidates = [$remoteAddr];
        $forwarded = $request->getHeaderLine('Forwarded');
        if ($forwarded !== '' && preg_match_all('/\bfor\s*=\s*"?\[?([a-f\d:.]+)\]?/i', $forwarded, $matches) > 0) {
            foreach ($matches[1] as $hop) {
                $candidates[] = trim($hop);
            }
        }

        return array_values(array_filter(
            $candidates,
            fn(string $ip): bool =>
                filter_var($ip, FILTER_VALIDATE_IP) !== false
                && IpRangeMatcher::matchesAny($ip, $this->trustedProxies)
        ));
    }

    private function shouldReplaceClientIp(mixed $clientIp, string $fallbackIp): bool
    {
        if (!is_string($clientIp) || filter_var($clientIp, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        return IpRangeMatcher::matchesAny($clientIp, $this->trustedProxies) && $fallbackIp !== $clientIp;
    }
}
