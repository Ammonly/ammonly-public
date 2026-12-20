<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Shared\Http\ParsedUri;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;

/**
 * Service managing trusted domains and validating HTTP Host and Origin headers.
 *
 * Ensures only explicitly whitelisted domains receive valid CORS headers and CSP rules
 * to protect against Host Header Injection and unauthorized cross-origin requests.
 *
 * @package App\Shared\Infrastructure\Security
 */
final class TrustedDomainService
{
    /** @var list<string> Default fallback allowed domains. */
    private const array FALLBACK_DOMAINS = [
        'localhost',
        '127.0.0.1',
    ];

    /** Strict RFC 1123 lowercase hostname pattern (labels 1..63 chars, no leading/trailing hyphen). */
    private const string RFC1123_HOSTNAME_REGEX =
        '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/';

    /** @var list<string>|null Cached allowed domains list. */
    private ?array $allowedDomains = null;

    /**
     * TrustedDomainService constructor.
     *
     * @param list<string>|null $customAllowedDomains Explicit custom domain list.
     */
    public function __construct(?array $customAllowedDomains = null)
    {
        if ($customAllowedDomains !== null) {
            $this->allowedDomains = $this->normalizeDomains($customAllowedDomains);
        }
    }

    /**
     * Retrieves normalized list of allowed domain names.
     *
     * @return list<string> Array of lowercase hostnames.
     */
    public function getAllowedDomains(): array
    {
        if ($this->allowedDomains !== null) {
            return $this->allowedDomains;
        }

        $config = InstallerConfigLoader::load();
        $domains = $config['domains']['allowed'] ?? null;
        $envDomains = (string) ($_ENV['ALLOWED_DOMAINS'] ?? getenv('ALLOWED_DOMAINS') ?: '');

        $combined = [];
        if (is_array($domains)) {
            $combined = array_merge($combined, $domains);
        }
        $combined = array_merge(
            $combined,
            $this->loadTopologyDomains(),
            (new ClusterPeerKeyStore(InstanceConfigPaths::rootDir()))->loadTrustedHosts(),
        );
        if ($envDomains !== '') {
            $combined = array_merge($combined, explode(',', $envDomains));
        }
        $normalized = $this->normalizeDomains($combined);
        $this->allowedDomains = $normalized !== [] ? $normalized : self::FALLBACK_DOMAINS;

        return $this->allowedDomains;
    }

    /**
     * Reads configured tier domains and base domain from `storage/topology.php` when present.
     *
     * @return list<string>
     */
    private function loadTopologyDomains(): array
    {
        $topologyPath = InstanceConfigPaths::rootDir() . '/storage/topology.php';
        if (!is_file($topologyPath) || !is_readable($topologyPath)) {
            return [];
        }
        $manifest = (static fn(string $p): mixed => require $p)($topologyPath);
        if (!is_array($manifest)) {
            return [];
        }
        $hosts = [];
        if (is_string($manifest['base_domain'] ?? null) && trim($manifest['base_domain']) !== '') {
            $hosts[] = $manifest['base_domain'];
        }
        if (is_array($manifest['domains'] ?? null)) {
            foreach ($manifest['domains'] as $tierDomain) {
                if (is_string($tierDomain) && trim($tierDomain) !== '') {
                    $hosts[] = $tierDomain;
                }
            }
        }

        return $hosts;
    }

    /**
     * Checks if given host is in trusted domains list.
     *
     * @param string $host                    Hostname (with optional valid TCP port).
     * @param bool   $requireExplicitWildcard When true, subdomains only match explicit `*.domain` rules.
     * @return bool True if host is syntactically valid and trusted.
     */
    public function isHostTrusted(string $host, bool $requireExplicitWildcard = false): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $host) === 1) {
            return false;
        }
        $cleanHost = $this->extractValidatedHost(trim($host));
        if ($cleanHost === null) {
            return false;
        }

        return array_any(
            $this->getAllowedDomains(),
            fn(string $domain): bool => $this->matchesAllowedDomain($cleanHost, $domain, $requireExplicitWildcard)
        );
    }

    /**
     * Validates and returns allowed CORS Origin header value.
     *
     * Requires strict HTTP(S) origin with no userinfo, path, query, or fragment, and
     * enforces explicit `*.` wildcard rules for subdomain matching.
     *
     * @param string $origin Incoming Origin HTTP header (e.g. https://app.example.com).
     * @return string|null Validated origin or null if untrusted.
     */
    public function resolveAllowedCorsOrigin(string $origin): ?string
    {
        $trimmed = trim($origin);
        $parsed = (preg_match('/[\x00-\x1F\x7F]/', $origin) === 1 || $trimmed === '' || $trimmed === 'null')
            ? null
            : SafeUriParser::parse($trimmed);
        if ($parsed === null || !$this->isValidOriginComponents($parsed)) {
            return null;
        }

        $host = (string) $parsed->host;
        $hostForCheck = str_contains($host, ':') ? '[' . $host . ']' : $host;

        return $this->isHostTrusted($hostForCheck, true) ? $trimmed : null;
    }

    /**
     * Generates CSP connect-src policy string from trusted domains.
     *
     * @return string CSP connect-src directives.
     */
    public function getCspConnectSrcDirective(): string
    {
        $sources = ["'self'"];
        foreach ($this->getAllowedDomains() as $domain) {
            $sources[] = 'https://' . $domain;
            $sources[] = 'wss://' . $domain;
        }

        return implode(' ', array_unique($sources));
    }

    private function isValidOriginComponents(ParsedUri $parsed): bool
    {
        $scheme = $parsed->scheme !== null ? strtolower($parsed->scheme) : '';
        $hasDisallowedParts = $parsed->user !== null
            || $parsed->pass !== null
            || $parsed->path !== null
            || $parsed->query !== null
            || $parsed->fragment !== null;

        return in_array($scheme, ['http', 'https'], true)
            && $parsed->host !== null
            && $parsed->host !== ''
            && !$hasDisallowedParts;
    }

    private function extractValidatedHost(string $raw): ?string
    {
        if ($raw === '' || preg_match('/[\x00-\x20\x7F\/\\\\@?#]/', $raw) === 1) {
            return null;
        }
        if (str_starts_with($raw, '[')) {
            return $this->extractBracketedIpv6($raw);
        }

        return filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? strtolower($raw)
            : $this->extractHostnameOrIpv4($raw);
    }

    private function extractHostnameOrIpv4(string $raw): ?string
    {
        if (substr_count($raw, ':') > 1 || str_contains($raw, ']')) {
            return null;
        }

        [$hostPart, $portPart] = str_contains($raw, ':') ? explode(':', $raw, 2) : [$raw, null];
        if ($portPart !== null && !$this->isValidPort($portPart)) {
            return null;
        }

        $cleanHost = strtolower($hostPart);
        $isValidIp = filter_var($cleanHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $isValidDomain = strlen($cleanHost) <= 253 && preg_match(self::RFC1123_HOSTNAME_REGEX, $cleanHost) === 1;

        return ($isValidIp || $isValidDomain) ? $cleanHost : null;
    }

    private function extractBracketedIpv6(string $raw): ?string
    {
        if (preg_match('/^\[([^\]]+)\](?::(\d{1,5}))?$/', $raw, $matches) !== 1) {
            return null;
        }
        if (isset($matches[2]) && !$this->isValidPort($matches[2])) {
            return null;
        }

        return filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? strtolower($matches[1])
            : null;
    }

    private function isValidPort(string $port): bool
    {
        if (preg_match('/^\d{1,5}$/', $port) !== 1) {
            return false;
        }
        $num = (int) $port;

        return $num >= 1 && $num <= 65535;
    }

    private function matchesAllowedDomain(
        string $cleanHost,
        string $allowedEntry,
        bool $requireExplicitWildcard
    ): bool {
        $entry = trim($allowedEntry, '[]');
        if ($entry === '') {
            return false;
        }
        if (str_starts_with($entry, '*.')) {
            $suffix = substr($entry, 1);
            return strlen($suffix) > 1 && str_ends_with($cleanHost, $suffix);
        }

        $allowImplicitSubdomain = !$requireExplicitWildcard
            && str_contains($entry, '.')
            && filter_var($entry, FILTER_VALIDATE_IP) === false;

        return $cleanHost === $entry || ($allowImplicitSubdomain && str_ends_with($cleanHost, '.' . $entry));
    }

    /**
     * Normalizes array of domain strings into clean unique list.
     *
     * @param list<mixed> $domains Raw domain entries.
     * @return list<string> Clean domain strings.
     */
    private function normalizeDomains(array $domains): array
    {
        $normalized = [];
        foreach ($domains as $domain) {
            if (!is_string($domain)) {
                continue;
            }
            $clean = strtolower(trim($domain));
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        return array_values(array_unique($normalized));
    }
}
