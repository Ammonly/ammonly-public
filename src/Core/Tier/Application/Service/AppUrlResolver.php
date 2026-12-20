<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ServerRequestInterface;
use UnexpectedValueException;

/**
 * Centralized Application and Tier Base URL Resolver.
 *
 * Implements architectural purity standards eliminating hardcoded developer domains (*.ammonly.com).
 * Validates incoming HTTP Host headers against `TrustedDomainService` before constructing external URLs,
 * falling back to configured canonical URLs when untrusted.
 *
 * @package App\Core\Tier\Application\Service
 */
final class AppUrlResolver
{
    /**
     * Resolves the canonical base URL for the active platform instance.
     *
     * @param ServerRequestInterface|null $request Optional incoming HTTP request context.
     * @param bool $failClosed Whether to throw if no external URL can be determined.
     * @return string Fully qualified or normalized base URL.
     * @throws UnexpectedValueException If fail-closed is active and base URL cannot be determined.
     */
    public static function resolveBaseUrl(
        ?ServerRequestInterface $request = null,
        bool $failClosed = false,
        bool $requireExplicitWildcard = false,
        ?TrustedDomainService $trustedDomainService = null
    ): string {
        $config = InstallerConfigLoader::load();
        $explicit = self::resolveExplicitBaseUrl($config);
        if ($explicit !== '') {
            return $explicit;
        }

        $resolved = self::resolveDynamicBaseUrl($request, $config, $requireExplicitWildcard, $trustedDomainService);
        if ($resolved !== '') {
            return $resolved;
        }

        if ($failClosed) {
            throw new UnexpectedValueException('Application base URL is not configured and cannot be determined.');
        }

        return '';
    }

    /** @param array<string, mixed> $config */
    private static function resolveExplicitBaseUrl(array $config): string
    {
        $envBase = trim((string) ($_ENV['APP_BASE_URL'] ?? (getenv('APP_BASE_URL') ?: '')));
        if ($envBase !== '') {
            return rtrim($envBase, '/');
        }
        $configuredBase = trim((string) ($config['base_url'] ?? $config['domains']['base_url'] ?? ''));

        return $configuredBase !== '' ? rtrim($configuredBase, '/') : '';
    }

    /** @param array<string, mixed> $config */
    private static function resolveDynamicBaseUrl(
        ?ServerRequestInterface $request,
        array $config,
        bool $requireExplicitWildcard = false,
        ?TrustedDomainService $trustedDomainService = null
    ): string {
        $trustedDomains = $trustedDomainService ?? new TrustedDomainService();
        $rejectedUntrustedHost = false;

        $requestUrl = self::resolveTrustedRequestUrl(
            $request, $config, $trustedDomains, $rejectedUntrustedHost, $requireExplicitWildcard
        );
        if ($requestUrl !== '') {
            return $requestUrl;
        }

        $serverUrl = self::resolveTrustedServerUrl(
            $config, $trustedDomains, $rejectedUntrustedHost, $requireExplicitWildcard
        );
        if ($serverUrl !== '') {
            return $serverUrl;
        }

        return $rejectedUntrustedHost
            ? self::resolveConfiguredAllowedDomainFallback($config, $trustedDomainService)
            : '';
    }

    /** @param array<string, mixed> $config */
    private static function resolveTrustedRequestUrl(
        ?ServerRequestInterface $request,
        array $config,
        TrustedDomainService $trustedDomains,
        bool &$rejectedUntrustedHost,
        bool $requireExplicitWildcard = false
    ): string {
        $resolver = ClientIpResolver::fromEnvironment();
        $resolvedHost = $request !== null ? $resolver->resolveHost($request) : '';
        if ($request === null || $resolvedHost === '') {
            return '';
        }
        if (!self::isRequestHostTrusted($resolvedHost, $config, $trustedDomains, $requireExplicitWildcard)) {
            $rejectedUntrustedHost = true;
            return '';
        }

        $scheme = $resolver->resolveRequestScheme($request);
        $uriHost = trim($request->getUri()->getHost());
        if (str_contains($resolvedHost, ':')) {
            [$hostOnly, $rawPort] = explode(':', $resolvedHost, 2);
            $port = (int) $rawPort;
        } else {
            $hostOnly = $resolvedHost;
            $port = strtolower($resolvedHost) === strtolower($uriHost) ? $request->getUri()->getPort() : null;
        }
        $portPart = ($port !== null && $port !== 80 && $port !== 443) ? ':' . $port : '';

        return sprintf('%s://%s%s', $scheme, $hostOnly, $portPart);
    }

    /** @param array<string, mixed> $config */
    private static function resolveTrustedServerUrl(
        array $config,
        TrustedDomainService $trustedDomains,
        bool &$rejectedUntrustedHost,
        bool $requireExplicitWildcard = false
    ): string {
        $serverHost = ClientIpResolver::fromEnvironment()->resolveServerHost($_SERVER);
        if ($serverHost === '') {
            $serverHost = trim((string) ($_SERVER['SERVER_NAME'] ?? ''));
        }
        if ($serverHost === '') {
            return '';
        }
        if (!self::isRequestHostTrusted($serverHost, $config, $trustedDomains, $requireExplicitWildcard)) {
            $rejectedUntrustedHost = true;
            return '';
        }
        $isHttps = ClientIpResolver::isServerHttps($_SERVER);

        return sprintf('%s://%s', $isHttps ? 'https' : 'http', $serverHost);
    }

    /**
     * Resolves the target base URL for a given architectural tier.
     *
     * @param AppTier $tier Target architectural tier.
     * @param ServerRequestInterface|null $request Optional PSR-7 request.
     * @param bool $requireAbsolute Whether to reject relative URL paths.
     * @return string|null Absolute or relative tier URL, or null if unresolvable.
     */
    public static function resolveTierUrl(
        AppTier $tier,
        ?ServerRequestInterface $request = null,
        bool $requireAbsolute = false,
        bool $requireExplicitWildcard = false,
        ?TrustedDomainService $trustedDomainService = null
    ): ?string {
        $config = InstallerConfigLoader::load();
        $tierConfig = $config['domains']['tiers'][$tier->value]
            ?? $config['sync'][$tier->value . '_url']
            ?? null;
        $envKey = 'AMMONLY_' . strtoupper($tier->value) . '_URL';
        $envRaw = getenv($envKey);
        $envFallback = (string) ($_ENV[$envKey] ?? ($envRaw !== false ? $envRaw : ''));
        $explicit = is_string($tierConfig) && trim($tierConfig) !== ''
            ? trim($tierConfig)
            : trim($envFallback);
        if ($explicit !== '') {
            return rtrim($explicit, '/');
        }

        $base = self::resolveBaseUrl($request, false, $requireExplicitWildcard, $trustedDomainService);
        if ($base !== '') {
            return $base . '/' . $tier->folderName();
        }

        return $requireAbsolute ? null : '/' . $tier->folderName();
    }

    /**
     * Resolves standard RFC 9457 Problem Details type URI.
     *
     * @param string $slug Error slug identifier.
     * @return string Normalized Problem Details type URI.
     */
    public static function resolveProblemTypeUrl(string $slug): string
    {
        $cleanSlug = ltrim(trim($slug), '/');

        return '/api/errors/' . ($cleanSlug !== '' ? $cleanSlug : 'general-error');
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function isRequestHostTrusted(
        string $rawHost,
        array $config,
        TrustedDomainService $trustedDomains,
        bool $requireExplicitWildcard = false
    ): bool {
        $parts = explode(':', $rawHost);
        $hasInvalidCharsOrPort = preg_match('/[\s\/\\\\@#?\0]/', $rawHost) === 1
            || count($parts) > 2
            || (isset($parts[1]) && preg_match('/^\d{1,5}$/', $parts[1]) !== 1);
        if ($hasInvalidCharsOrPort) {
            return false;
        }

        return $trustedDomains->isHostTrusted($rawHost, $requireExplicitWildcard)
            || self::matchesConfiguredTierHost(strtolower(trim($parts[0])), $config);
    }

    /** @param array<string, mixed> $config */
    private static function matchesConfiguredTierHost(string $cleanHost, array $config): bool
    {
        $tiers = is_array($config['domains']['tiers'] ?? null) ? $config['domains']['tiers'] : [];
        foreach ($tiers as $tierUrl) {
            if (is_string($tierUrl) && SafeUriParser::extractHost($tierUrl) === $cleanHost) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function resolveConfiguredAllowedDomainFallback(
        array $config,
        ?TrustedDomainService $trustedDomainService = null
    ): string {
        $allowed = is_array($config['domains']['allowed'] ?? null) ? $config['domains']['allowed'] : [];
        if ($allowed === [] && $trustedDomainService !== null) {
            $allowed = $trustedDomainService->getAllowedDomains();
        }
        foreach ($allowed as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $clean = strtolower(trim($entry));
            if ($clean !== '' && !str_starts_with($clean, '*.')) {
                return 'https://' . $clean;
            }
        }

        return '';
    }
}
