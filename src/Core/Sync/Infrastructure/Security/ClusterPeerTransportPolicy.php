<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Http\SafeUriParser;
use InvalidArgumentException;
use PDO;

/**
 * Shared transport security policy for cluster sync peer HTTP/HTTPS endpoints.
 *
 * Enforces configurable HTTPS peer transport (`security.cluster_require_https_peers`) outside development/test
 * environments unless the target host is an explicitly permitted in-cluster loopback/container bridge hostname
 * (`security.cluster_allowed_http_hosts`).
 *
 * @package App\Core\Sync\Infrastructure\Security
 */
final readonly class ClusterPeerTransportPolicy
{
    public const string DEFAULT_ALLOWED_HTTP_HOSTS =
        'localhost,127.0.0.1,::1,app_panel,app_workspace,app_cms,ingress';

    public static function defaultAllowedHttpHostsCsv(): string
    {
        $tierHosts = [];
        foreach (TierRegistry::names() as $name) {
            $slug = strtolower(trim($name));
            if ($slug !== '') {
                $tierHosts[] = 'app_' . $slug;
            }
        }

        return implode(',', array_values(array_unique([
            'localhost',
            '127.0.0.1',
            '::1',
            ...$tierHosts,
            'ingress',
        ])));
    }

    public static function assertValidPeerBaseUrl(string $baseUrl, ?PDO $pdo = null): void
    {
        $parsed = SafeUriParser::parse($baseUrl);
        $scheme = strtolower(trim($parsed->scheme ?? ''));
        $host = strtolower(trim($parsed->host ?? '', '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('TierRestApiClient: Invalid URL scheme.');
        }
        if (SsrfGuard::isCloudMetadataTarget($host)) {
            throw new InvalidArgumentException('TierRestApiClient: SSRF blocked cloud metadata.');
        }
        if ($scheme === 'http' && !self::isPlainHttpPeerAllowed($host, $pdo)) {
            error_log(
                sprintf('[ClusterPeerTransportPolicy] Blocked insecure http:// cluster peer host "%s".', $host)
            );
            throw new InvalidArgumentException(
                'TierRestApiClient: Plain HTTP cluster peer URL is forbidden outside development or allowed internal'
                . ' hosts.'
            );
        }
    }

    public static function isPlainHttpPeerAllowed(string $host, ?PDO $pdo = null): bool
    {
        if (self::isDevOrTestEnvironment() || !self::isHttpsRequired($pdo)) {
            return true;
        }

        return self::isAllowedInternalHttpHost($host, $pdo);
    }

    public static function isHttpsRequired(?PDO $pdo = null): bool
    {
        $raw = RuntimeSettingResolver::getString(
            'security.cluster_require_https_peers',
            $pdo,
            AppTier::controlPlane()->prefix(),
            '1'
        );

        return !in_array(strtolower(trim($raw)), ['0', 'false', 'no', 'off'], true);
    }

    public static function isAllowedInternalHttpHost(string $host, ?PDO $pdo = null): bool
    {
        $normalized = strtolower(trim($host, '[]'));
        if ($normalized === '') {
            return false;
        }
        $rawList = RuntimeSettingResolver::getString(
            'security.cluster_allowed_http_hosts',
            $pdo,
            AppTier::controlPlane()->prefix(),
            self::defaultAllowedHttpHostsCsv()
        );
        $allowed = [];
        foreach (explode(',', $rawList) as $entry) {
            $item = strtolower(trim($entry, " \t\n\r\0\x0B[]"));
            if ($item !== '') {
                $allowed[] = $item;
            }
        }

        return in_array($normalized, $allowed, true);
    }

    public static function isDevOrTestEnvironment(): bool
    {
        $rawEnv = $_ENV['APP_ENV']
            ?? ($_SERVER['APP_ENV'] ?? (getenv('APP_ENV') ?: ($_ENV['AMMONLY_ENV'] ?? 'prod')));
        $env = strtolower(trim((string) $rawEnv));

        return in_array($env, ['dev', 'development', 'test', 'testing', 'local'], true);
    }
}
