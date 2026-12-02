<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ServerRequestInterface;

/**
 * Normalizes duplicate identical PSR-7 `Host` header values emitted by `Nyholm\Psr7Server\ServerRequestCreator`.
 *
 * `ServerRequestCreator::fromGlobals()` initializes `Host` from the constructed `Uri` and then appends
 * `HTTP_HOST` again via `withAddedHeader()`, producing `['www.company.local', 'www.company.local']`.
 * Genuinely distinct `Host` header values remain untouched so downstream validators reject ambiguous requests.
 */
final readonly class Psr7HostHeaderNormalizer
{
    /**
     * Collapses duplicate identical `Host` header tokens into a single canonical header value.
     */
    public static function normalize(ServerRequestInterface $request): ServerRequestInterface
    {
        if (!$request->hasHeader('Host')) {
            return $request;
        }

        $rawHeaders = $request->getHeader('Host');
        $tokens = self::splitHostTokens($rawHeaders);
        $canonical = (count($tokens) > 1 || count($rawHeaders) > 1)
            ? self::collapseConsistentTokens($tokens)
            : null;

        return $canonical !== null ? $request->withHeader('Host', $canonical) : $request;
    }

    /**
     * Extracts a single consistent `Host` authority string from `$request`, or falls back to `$uri->getHost()`.
     */
    public static function extractSingleConsistentHost(ServerRequestInterface $request): string
    {
        $rawHeaders = $request->getHeader('Host');
        if ($rawHeaders !== []) {
            $tokens = self::splitHostTokens($rawHeaders);
            if (count($tokens) === 1) {
                return $tokens[0];
            }
            if (count($tokens) > 1) {
                return self::collapseConsistentTokens($tokens) ?? implode(', ', $tokens);
            }
        }

        $uri = $request->getUri();
        $uriHost = $uri->getHost();
        $port = $uri->getPort();

        return ($uriHost !== '' && $port !== null && $port !== 80 && $port !== 443)
            ? "{$uriHost}:{$port}"
            : $uriHost;
    }

    /**
     * @param array<int|string, string> $rawHeaders
     * @return list<string>
     */
    private static function splitHostTokens(array $rawHeaders): array
    {
        $tokens = [];
        foreach ($rawHeaders as $headerValue) {
            foreach (explode(',', (string) $headerValue) as $piece) {
                $trimmed = trim($piece);
                if ($trimmed !== '') {
                    $tokens[] = $trimmed;
                }
            }
        }

        return $tokens;
    }

    /**
     * @param list<string> $tokens
     */
    private static function collapseConsistentTokens(array $tokens): ?string
    {
        if ($tokens === []) {
            return null;
        }

        $firstNormalized = strtolower($tokens[0]);
        foreach ($tokens as $token) {
            if (strtolower($token) !== $firstNormalized) {
                return null;
            }
        }

        return $tokens[0];
    }
}
