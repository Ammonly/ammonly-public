<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\IpRangeMatcher;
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

    /** @var list<string> */
    private array $trustedProxies;

    private ClientIpResolver $clientIpResolver;

    /**
     * @param list<string>          $trustedProxies   List of trusted proxy IPs or CIDR ranges.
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

        $this->trustedProxies = $effectiveProxies;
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

        $forwardedHeader = trim($request->getHeaderLine('Forwarded'));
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
        $elements = $this->splitOutsideQuotes($forwardedHeader, ',');
        $chain = $elements !== [] ? $this->walkRfc7239Elements($elements, $fallbackPeer) : null;
        if ($chain === null) {
            return $request->withAttribute(self::ATTRIBUTE_REQUEST_CLIENT_IP, $fallbackPeer);
        }

        $updatedUri = $this->applyForwardedUri($request->getUri(), $chain['proto'], $chain['host'], null);

        return $request
            ->withUri($updatedUri)
            ->withAttribute(self::ATTRIBUTE_REQUEST_CLIENT_IP, $chain['ip']);
    }

    /**
     * @param list<string> $elements
     * @return array{ip: string, proto: ?string, host: ?string}|null
     */
    private function walkRfc7239Elements(array $elements, string $fallbackPeer): ?array
    {
        $clientIp = $fallbackPeer;
        $scheme = null;
        $hostHeader = null;

        for ($i = count($elements) - 1; $i >= 0; $i--) {
            $parsed = $this->parseRfc7239Element($elements[$i]);
            if ($parsed === null) {
                return null;
            }
            $scheme ??= $parsed['proto'];
            $hostHeader ??= $parsed['host'];
            if ($parsed['for'] !== null) {
                $clientIp = $parsed['for'];
                if (!IpRangeMatcher::matchesAny($clientIp, $this->trustedProxies)) {
                    break;
                }
            }
        }

        return ['ip' => $clientIp, 'proto' => $scheme, 'host' => $hostHeader];
    }

    private function resolveXForwarded(ServerRequestInterface $request): ServerRequestInterface
    {
        $clientIp = $this->clientIpResolver->resolve($request);
        $scheme = $this->normalizeScheme($this->clientIpResolver->resolveRequestScheme($request));
        $resolvedHost = $this->clientIpResolver->resolveHost($request);
        $port = $this->parseValidPort($this->rightmostToken($request->getHeaderLine('X-Forwarded-Port')));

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

    /**
     * @return array{for: ?string, proto: ?string, host: ?string}|null
     */
    private function parseRfc7239Element(string $element): ?array
    {
        $pairs = $this->splitOutsideQuotes($element, ';');
        $result = ['for' => null, 'proto' => null, 'host' => null];
        $valid = $pairs !== [];

        foreach ($pairs as $pair) {
            $eqPos = strpos($pair, '=');
            $key = $eqPos !== false && $eqPos > 0 ? strtolower(trim(substr($pair, 0, $eqPos))) : '';
            $val = $key !== '' ? $this->unquoteToken(trim(substr($pair, (int) $eqPos + 1))) : '';
            if (!$this->applyDirective($key, $val, $result)) {
                $valid = false;
                break;
            }
        }

        return $valid ? $result : null;
    }

    /**
     * @param array{for: ?string, proto: ?string, host: ?string} $result
     */
    private function applyDirective(string $key, string $val, array &$result): bool
    {
        if ($key === '' || $val === '') {
            return false;
        }

        $parsed = match ($key) {
            'for'   => $this->extractIpFromNode($val),
            'proto' => $this->normalizeScheme($val),
            'host'  => $this->splitHostAndPort($val) !== null ? $val : null,
            default => $val,
        };
        if ($parsed === null) {
            return false;
        }
        if (array_key_exists($key, $result)) {
            $result[$key] = $parsed;
        }

        return true;
    }

    private function applyForwardedUri(
        UriInterface $uri,
        ?string $scheme,
        ?string $hostHeader,
        ?int $explicitPort
    ): UriInterface {
        $next = $scheme !== null ? $uri->withScheme($scheme) : $uri;
        $portToApply = $explicitPort;

        if ($hostHeader !== null) {
            $hostParts = $this->splitHostAndPort($hostHeader);
            if ($hostParts !== null) {
                $next = $next->withHost($hostParts['host']);
                $portToApply ??= $hostParts['port'];
            }
        }

        return $portToApply !== null ? $next->withPort($portToApply) : $next;
    }

    private function extractIpFromNode(string $node): ?string
    {
        if (str_starts_with($node, '[')) {
            return $this->extractBracketedIpv6Node($node);
        }

        $candidate = $node;
        $flag = 0;
        if (substr_count($node, ':') === 1) {
            [$ipv4Part, $portPart] = explode(':', $node, 2);
            $candidate = $this->parseValidPort($portPart) !== null ? $ipv4Part : '';
            $flag = FILTER_FLAG_IPV4;
        }

        $validated = $candidate !== '' ? filter_var($candidate, FILTER_VALIDATE_IP, $flag) : false;

        return is_string($validated) ? $validated : null;
    }

    private function extractBracketedIpv6Node(string $node): ?string
    {
        $endBracket = strpos($node, ']');
        if ($endBracket === false) {
            return null;
        }

        $ipv6 = substr($node, 1, $endBracket - 1);
        $rest = substr($node, $endBracket + 1);
        $portValid = $rest === ''
            || (str_starts_with($rest, ':') && $this->parseValidPort(substr($rest, 1)) !== null);
        $validated = $portValid ? filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) : false;

        return is_string($validated) ? $validated : null;
    }

    /**
     * @return array{host: string, port: ?int}|null
     */
    private function splitHostAndPort(string $authority): ?array
    {
        $trimmed = trim($authority);
        if ($trimmed === '' || preg_match('/[\r\n\0\/\\\\@]/', $trimmed) === 1) {
            return null;
        }

        return str_starts_with($trimmed, '[')
            ? $this->splitBracketedIpv6Authority($trimmed)
            : $this->splitStandardAuthority($trimmed);
    }

    /**
     * @return array{host: string, port: ?int}|null
     */
    private function splitBracketedIpv6Authority(string $trimmed): ?array
    {
        $ipv6 = $this->extractBracketedIpv6Node($trimmed);
        if ($ipv6 === null) {
            return null;
        }

        $endBracket = (int) strpos($trimmed, ']');
        $rest = substr($trimmed, $endBracket + 1);
        $port = $rest !== '' ? $this->parseValidPort(substr($rest, 1)) : null;

        return ['host' => '[' . $ipv6 . ']', 'port' => $port];
    }

    /**
     * @return array{host: string, port: ?int}|null
     */
    private function splitStandardAuthority(string $trimmed): ?array
    {
        $hostPart = $trimmed;
        $port = null;
        $portOk = true;

        if (substr_count($trimmed, ':') === 1) {
            [$hostPart, $portRaw] = explode(':', $trimmed, 2);
            $port = $this->parseValidPort($portRaw);
            $portOk = $port !== null;
        }

        $isValidHost = $portOk && (
            filter_var($hostPart, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            || filter_var($hostPart, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
        );

        return $isValidHost ? ['host' => strtolower($hostPart), 'port' => $port] : null;
    }

    private function normalizeScheme(string $raw): ?string
    {
        $lower = strtolower(trim($raw));

        return $lower === 'https' || $lower === 'http' ? $lower : null;
    }

    private function parseValidPort(string $rawPort): ?int
    {
        $trimmed = trim($rawPort);
        $port = $trimmed !== '' && ctype_digit($trimmed) ? (int) $trimmed : 0;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    private function rightmostToken(string $headerLine): string
    {
        $parts = array_values(array_filter(
            array_map('trim', explode(',', $headerLine)),
            static fn(string $part): bool => $part !== ''
        ));

        return $parts !== [] ? $parts[array_key_last($parts)] : '';
    }

    private function unquoteToken(string $raw): string
    {
        return strlen($raw) >= 2 && str_starts_with($raw, '"') && str_ends_with($raw, '"')
            ? stripcslashes(substr($raw, 1, -1))
            : $raw;
    }

    /**
     * @return list<string>
     */
    private function splitOutsideQuotes(string $input, string $delimiter): array
    {
        if (preg_match('/\A(?:[^"\\\\]|"(?:\\\\.|[^"\\\\])*")*\z/', $input) !== 1) {
            return [];
        }

        $quotedDelim = preg_quote($delimiter, '/');
        preg_match_all('/(?:[^"' . $quotedDelim . '\\\\]|"(?:\\\\.|[^"\\\\])*")+/', $input, $matches);

        return array_values(array_filter(
            array_map('trim', $matches[0]),
            static fn(string $token): bool => $token !== ''
        ));
    }
}
