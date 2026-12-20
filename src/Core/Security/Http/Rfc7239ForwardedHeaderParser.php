<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Shared RFC 7239 `Forwarded` header parser used identically by `TrustedProxyMiddleware` and `ClientIpResolver`.
 */
final readonly class Rfc7239ForwardedHeaderParser
{
    /**
     * Parses a comma-separated RFC 7239 `Forwarded` header chain right-to-left skipping trusted proxies.
     *
     * @param list<string> $trustedProxies
     * @return array{ip: string, proto: ?string, host: ?string}|null
     */
    public static function parse(string $forwardedHeader, string $fallbackPeer, array $trustedProxies): ?array
    {
        $elements = self::splitOutsideQuotes($forwardedHeader, ',');
        if ($elements === []) {
            return null;
        }
        $clientIp = $fallbackPeer;
        $scheme = null;
        $hostHeader = null;

        for ($i = count($elements) - 1; $i >= 0; $i--) {
            $parsed = self::parseElement($elements[$i]);
            if ($parsed === null) {
                return null;
            }
            if ($parsed['for'] === null) {
                break;
            }
            $scheme = $parsed['proto'] ?? $scheme;
            $hostHeader = $parsed['host'] ?? $hostHeader;
            $clientIp = $parsed['for'];
            if (!IpRangeMatcher::matchesAny($clientIp, $trustedProxies)) {
                break;
            }
        }

        return ['ip' => $clientIp, 'proto' => $scheme, 'host' => $hostHeader];
    }

    /** @return array{for: ?string, proto: ?string, host: ?string}|null */
    private static function parseElement(string $element): ?array
    {
        $pairs = self::splitOutsideQuotes($element, ';');
        $result = ['for' => null, 'proto' => null, 'host' => null];
        $valid = $pairs !== [];
        foreach ($pairs as $pair) {
            $eqPos = strpos($pair, '=');
            $key = $eqPos !== false && $eqPos > 0 ? strtolower(trim(substr($pair, 0, $eqPos))) : '';
            $val = $key !== '' ? self::unquoteToken(trim(substr($pair, (int) $eqPos + 1))) : '';
            if (!self::applyDirective($key, $val, $result)) {
                $valid = false;
                break;
            }
        }

        return $valid ? $result : null;
    }

    /** @param array{for: ?string, proto: ?string, host: ?string} $result */
    private static function applyDirective(string $key, string $val, array &$result): bool
    {
        if ($key === '' || $val === '') {
            return false;
        }
        $parsed = match ($key) {
            'for'   => self::extractIpFromNode($val),
            'proto' => self::normalizeScheme($val),
            'host'  => self::splitHostAndPort($val) !== null ? $val : null,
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

    public static function extractIpFromNode(string $node): ?string
    {
        if (str_starts_with($node, '[')) {
            return self::extractBracketedIpv6Node($node);
        }
        $candidate = $node;
        $flag = 0;
        if (substr_count($node, ':') === 1) {
            [$ipv4Part, $portPart] = explode(':', $node, 2);
            $candidate = self::parseValidPort($portPart) !== null ? $ipv4Part : '';
            $flag = FILTER_FLAG_IPV4;
        }
        $validated = $candidate !== '' ? filter_var($candidate, FILTER_VALIDATE_IP, $flag) : false;

        return is_string($validated) ? $validated : null;
    }

    public static function extractBracketedIpv6Node(string $node): ?string
    {
        $endBracket = strpos($node, ']');
        if ($endBracket === false) {
            return null;
        }
        $ipv6 = substr($node, 1, $endBracket - 1);
        $rest = substr($node, $endBracket + 1);
        $portValid = $rest === ''
            || (str_starts_with($rest, ':') && self::parseValidPort(substr($rest, 1)) !== null);
        $validated = $portValid ? filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) : false;

        return is_string($validated) ? $validated : null;
    }

    /** @return array{host: string, port: ?int}|null */
    public static function splitHostAndPort(string $authority): ?array
    {
        $trimmed = trim($authority);
        if ($trimmed === '' || preg_match('/[\r\n\0\/\\\\@]/', $trimmed) === 1) {
            return null;
        }
        if (str_starts_with($trimmed, '[')) {
            return self::splitBracketedIpv6Authority($trimmed);
        }
        $hostPart = $trimmed;
        $port = null;
        $portOk = true;
        if (substr_count($trimmed, ':') === 1) {
            [$hostPart, $portRaw] = explode(':', $trimmed, 2);
            $port = self::parseValidPort($portRaw);
            $portOk = $port !== null;
        }
        $isValidHost = $portOk && (
            filter_var($hostPart, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            || filter_var($hostPart, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
        );

        return $isValidHost ? ['host' => strtolower($hostPart), 'port' => $port] : null;
    }

    /** @return array{host: string, port: ?int}|null */
    private static function splitBracketedIpv6Authority(string $trimmed): ?array
    {
        $ipv6 = self::extractBracketedIpv6Node($trimmed);
        if ($ipv6 === null) {
            return null;
        }
        $rest = substr($trimmed, (int) strpos($trimmed, ']') + 1);
        $port = $rest !== '' ? self::parseValidPort(substr($rest, 1)) : null;

        return ['host' => '[' . $ipv6 . ']', 'port' => $port];
    }

    public static function normalizeScheme(string $raw): ?string
    {
        $lower = strtolower(trim($raw));

        return $lower === 'https' || $lower === 'http' ? $lower : null;
    }

    public static function parseValidPort(string $rawPort): ?int
    {
        $trimmed = trim($rawPort);
        $port = $trimmed !== '' && ctype_digit($trimmed) ? (int) $trimmed : 0;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    /**
     * Extracts the rightmost non-empty comma-separated token from a header line.
     */
    public static function rightmostToken(string $headerLine): string
    {
        $parts = array_values(array_filter(
            array_map('trim', explode(',', $headerLine)),
            static fn(string $part): bool => $part !== ''
        ));

        return $parts !== [] ? $parts[array_key_last($parts)] : '';
    }

    private static function unquoteToken(string $raw): string
    {
        return strlen($raw) >= 2 && str_starts_with($raw, '"') && str_ends_with($raw, '"')
            ? stripcslashes(substr($raw, 1, -1))
            : $raw;
    }

    /** @return list<string> */
    private static function splitOutsideQuotes(string $input, string $delimiter): array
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
