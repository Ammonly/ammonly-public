<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Single source of truth for the Nginx ingress request rate limits.
 *
 * Both the installer-generated gateway configuration and the static `config/docker/nginx-gateway.conf` must carry
 * these zones and directives; `NginxRateLimitContractTest` keeps them in step.
 *
 * Nginx evaluates `limit_req` in the location that first matches the request, before `try_files` hands it over to
 * the front controller. A regular-expression location is never evaluated when the longest matching prefix location
 * is declared with `^~`, so credential endpoints below a `^~` prefix are always limited by a longer `^~` prefix.
 *
 * @package App\Core\Installer\Orchestrator
 */
final readonly class NginxRateLimitPolicy
{
    public const string ZONE_GATE = 'gate_limit';
    public const string ZONE_LOGIN = 'login_limit';
    public const string ZONE_TELEMETRY = 'telemetry_limit';
    public const string ZONE_API = 'api_limit';

    /** @var array<string, string> Zone name => sustained rate per client address. */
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

    /** Browser sign-in pages: `/login`, `/<tier>/login`, `/auth/login`, `/<tier>/auth/login` and their sub-paths. */
    public const string LOGIN_PAGE_REGEX = '^/(?:[a-z0-9_-]+/)?(?:auth/)?login(?:/|$)';

    /**
     * `limit_req_zone` declarations for the `http` context.
     */
    public function renderZones(string $indent = '    '): string
    {
        $lines = '';
        foreach (self::ZONE_RATES as $zone => $rate) {
            $lines .= "{$indent}limit_req_zone \$binary_remote_addr zone={$zone}:10m rate={$rate};\n";
        }

        return $lines . $indent . self::REJECTION_STATUS . "\n";
    }

    public function directive(string $zone): string
    {
        return "limit_req zone={$zone} burst=" . self::ZONE_BURSTS[$zone] . ' nodelay;';
    }

    /**
     * API sign-in endpoints as `^~` prefixes, longer than the `^~ /api/v1/` prefix that would otherwise win.
     *
     * @param list<string> $tierSegments Route segments and tier names exposed under `/api/v1/<segment>/`.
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
     * Rate-limited `server` locations for a front-controller ingress (every request ends in `$fallback`).
     *
     * @param list<string> $tierSegments
     */
    public function renderFrontControllerLocations(array $tierSegments, string $fallback): string
    {
        $block = static fn(string $match, string $limit): string
            => "        location {$match} { {$limit} try_files \$uri {$fallback}; }\n";
        $out = $block('^~ /api/v1/logs/', $this->directive(self::ZONE_TELEMETRY));
        foreach ($this->apiLoginPrefixes($tierSegments) as $prefix) {
            $out .= $block('^~ ' . $prefix, $this->directive(self::ZONE_LOGIN));
        }

        return $out
            . $block('^~ /api/v1/', $this->directive(self::ZONE_API))
            . $block('~ ' . self::LOGIN_PAGE_REGEX, $this->directive(self::ZONE_LOGIN));
    }
}
