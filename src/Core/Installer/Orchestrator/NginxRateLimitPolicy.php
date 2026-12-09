<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use PDO;

/**
 * Single configurable source of truth for Nginx ingress request rate limits and body size budgets (`#179`, `#235`).
 *
 * Reads thresholds from `/settings/parameters` (`RuntimeSettingResolver`) with safe bootstrap fallbacks,
 * keeping `config/docker/nginx-gateway.conf` and `DockerNginxConfigRenderer` in 1:1 behavioral parity.
 */
final readonly class NginxRateLimitPolicy
{
    public const string ZONE_GATE = 'gate_limit';
    public const string ZONE_LOGIN = 'login_limit';
    public const string ZONE_TELEMETRY = 'telemetry_limit';
    public const string ZONE_API = 'api_limit';

    /** @var array<string, string> Default sustained rate per client IP. */
    public const array ZONE_RATES = [
        self::ZONE_GATE      => '10r/s',
        self::ZONE_LOGIN     => '10r/m',
        self::ZONE_TELEMETRY => '20r/m',
        self::ZONE_API       => '30r/s',
    ];

    /** @var array<string, int> Zone name => burst allowance. */
    public const array ZONE_BURSTS = [
        self::ZONE_GATE      => 20,
        self::ZONE_LOGIN     => 10,
        self::ZONE_TELEMETRY => 10,
        self::ZONE_API       => 60,
    ];

    public const string REJECTION_STATUS = 'limit_req_status 429;';

    /**
     * Matches every canonical, web-prefixed, and guest/user-plane spelling of sign-in, MFA, unlock, and reset routes.
     */
    public const string LOGIN_PAGE_REGEX =
        '^(?:/[a-z0-9_-]+)?(?:/api/v1(?:/[a-z0-9_-]+)?(?:/(?:guest|user))?)?/'
        . '(?:(?:auth/)?(?:login|mfa|mfa-verify|forgot-password|reset-password|request-unlock)'
        . '|unlock-account|mfa/verify)(?:/|$)';

    /** Non-API web/HTMX upload & import locations receiving the elevated request body budget. */
    public const string WEB_UPLOAD_REGEX =
        '^(?:/[a-z0-9_-]+)?(?:/htmx(?:/[a-z0-9_-]+)*)?/'
        . '(?:import|data-exchange|mail/messages/import|system/updates)(?:/|$)';

    /** REST API upload, import, and package-update locations receiving `api_limit` + elevated body budget. */
    public const string API_UPLOAD_REGEX =
        '^(?:/[a-z0-9_-]+)?/api/v1(?:/[a-z0-9_-]+)*/'
        . '(?:media|upload|uploads|import|data-exchange|documents|attachments|updates)(?:/|$)';

    public function __construct(
        private ?PDO $pdo = null,
        private ?string $prefix = null,
    ) {
    }

    /** @return array<string, string> */
    public function zoneRates(): array
    {
        $gate = max(1, RuntimeSettingResolver::getInt('http.rate_limit.gate_per_sec', $this->pdo, $this->prefix, 500));
        $login = max(
            1,
            RuntimeSettingResolver::getInt('http.rate_limit.login_per_min', $this->pdo, $this->prefix, 300)
        );
        $tel = max(
            1,
            RuntimeSettingResolver::getInt('http.rate_limit.telemetry_per_min', $this->pdo, $this->prefix, 600)
        );
        $api = max(1, RuntimeSettingResolver::getInt('http.rate_limit.api_per_sec', $this->pdo, $this->prefix, 2000));

        return [
            self::ZONE_GATE      => "{$gate}r/s",
            self::ZONE_LOGIN     => "{$login}r/m",
            self::ZONE_TELEMETRY => "{$tel}r/m",
            self::ZONE_API       => "{$api}r/s",
        ];
    }

    public function defaultMaxBodySizeMb(): int
    {
        return max(1, RuntimeSettingResolver::getInt('http.default_max_body_size_mb', $this->pdo, $this->prefix, 256));
    }

    public function uploadMaxBodySizeMb(): int
    {
        $defaultMb = $this->defaultMaxBodySizeMb();
        $uploadMb = RuntimeSettingResolver::getInt('http.upload_max_body_size_mb', $this->pdo, $this->prefix, 1024);

        return max($defaultMb, $uploadMb);
    }

    public function renderZones(string $indent = '    '): string
    {
        $lines = '';
        foreach ($this->zoneRates() as $zone => $rate) {
            $lines .= "{$indent}limit_req_zone \$binary_remote_addr zone={$zone}:10m rate={$rate};\n";
        }

        return $lines . $indent . self::REJECTION_STATUS . "\n";
    }

    public function directive(string $zone): string
    {
        return "limit_req zone={$zone} burst=" . self::ZONE_BURSTS[$zone] . ' nodelay;';
    }

    /**
     * @param list<string> $tierSegments
     * @return list<string>
     */
    public function apiLoginPrefixes(array $tierSegments): array
    {
        $prefixes = ['/api/v1/auth/login'];
        foreach (array_values(array_unique($tierSegments)) as $segment) {
            $prefixes[] = "/api/v1/{$segment}/auth/login";
        }

        return $prefixes;
    }

    /**
     * Renders rate-limited and body-budgeted `server` locations for a front-controller ingress.
     *
     * Uses normal prefix `/api/v1/` (without `^~`) so regex credential and upload locations always take
     * precedence over generic API prefixes across every canonical, guest-plane, and web-prefixed spelling.
     *
     * @param list<string> $tierSegments
     */
    public function renderFrontControllerLocations(array $tierSegments, string $fallback): string
    {
        unset($tierSegments);
        $uploadSize = 'client_max_body_size ' . $this->uploadMaxBodySizeMb() . 'M;';
        $block = static fn(string $match, string $directives): string
            => "        location {$match} { {$directives} try_files \$uri {$fallback}; }\n";

        return $block('^~ /api/v1/logs/', $this->directive(self::ZONE_TELEMETRY))
            . $block('~ ' . self::LOGIN_PAGE_REGEX, $this->directive(self::ZONE_LOGIN))
            . $block('~ ' . self::API_UPLOAD_REGEX, $this->directive(self::ZONE_API) . ' ' . $uploadSize)
            . $block('~ ' . self::WEB_UPLOAD_REGEX, $uploadSize)
            . $block('/api/v1/', $this->directive(self::ZONE_API));
    }
}
