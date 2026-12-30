<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Evaluates 4-tier browser Web Origin & `__Host-` session cookie isolation policy (`#128`)
 * from `storage/topology.php` and configurable `/settings/parameters` keys.
 */
final readonly class TierOriginIsolationPolicyEvaluator
{
    public const string MODE_WARN = 'warn';
    public const string MODE_ENFORCE_SUBDOMAINS_WITH_SHOP = 'enforce_subdomains_with_shop';

    public function __construct(
        private ?string $basePath = null,
        private ?PDO $pdo = null,
        private ?string $prefix = null,
    ) {
    }

    public static function shouldUseHostCookiePrefix(?PDO $pdo = null, ?string $prefix = null): bool
    {
        $raw = strtolower(RuntimeSettingResolver::getString(
            'security.use_host_cookie_prefix',
            $pdo,
            $prefix,
            '1'
        ));

        return !in_array($raw, ['0', 'false', 'off', 'no'], true);
    }

    public function resolvePolicyMode(): string
    {
        $raw = strtolower(RuntimeSettingResolver::getString(
            'security.routing_origin_isolation_mode',
            $this->pdo,
            $this->prefix,
            self::MODE_WARN
        ));

        return $raw === self::MODE_ENFORCE_SUBDOMAINS_WITH_SHOP
            ? self::MODE_ENFORCE_SUBDOMAINS_WITH_SHOP
            : self::MODE_WARN;
    }

    /**
     * @param array<string, mixed>|null $topologyOverride
     * @return array{status: string, actual: string, details: string, blocked: bool}
     */
    public function evaluate(?array $topologyOverride = null, bool $isHttps = true): array
    {
        $topology = $topologyOverride ?? $this->loadTopology();
        $routing = strtolower(trim((string) ($topology['routing'] ?? 'subdomains')));
        $rawTiers = is_array($topology['enabled_tiers'] ?? null)
            ? $topology['enabled_tiers']
            : TierRegistry::names();
        $tiers = array_values(array_unique(array_map(
            static fn(mixed $t): string => strtolower(trim((string) $t)),
            $rawTiers
        )));

        $hasShop = in_array('cms', $tiers, true) || in_array('shop', $tiers, true);
        $hasInternalTier = array_intersect($tiers, ['panel', 'workspace']) !== [];
        $useHostPrefix = self::shouldUseHostCookiePrefix($this->pdo, $this->prefix);
        $cookieBadge = ($isHttps && $useHostPrefix) ? '__Host- Cookies' : 'Standard Cookies';

        if ($routing === 'subdomains') {
            return [
                'status'  => ($isHttps && $useHostPrefix) ? 'pass' : 'warning',
                'actual'  => "Subdomains ({$cookieBadge})",
                'details' => 'Dedicated Web Origin per tier isolates cookies and DOM contexts.',
                'blocked' => false,
            ];
        }

        if (!$hasShop || !$hasInternalTier) {
            return [
                'status'  => 'pass',
                'actual'  => "Paths without shared Shop ({$cookieBadge})",
                'details' => 'Path routing active without public Storefront sharing internal tier origin.',
                'blocked' => false,
            ];
        }

        $enforced = $this->resolvePolicyMode() === self::MODE_ENFORCE_SUBDOMAINS_WITH_SHOP;

        return [
            'status'  => $enforced ? 'fail' : 'warning',
            'actual'  => 'Shared Origin (paths mode with Shop active)',
            'details' => $enforced
                ? 'Blocked by security.routing_origin_isolation_mode=enforce_subdomains_with_shop.'
                : 'Path-based routing shares Web Origin between Shop and internal tiers (dev/lab mode).',
            'blocked' => $enforced,
        ];
    }

    /** @return array<string, mixed> */
    private function loadTopology(): array
    {
        $root = $this->basePath ?? dirname(__DIR__, 5);
        $topologyFile = rtrim($root, '/\\') . '/storage/topology.php';
        if (!is_file($topologyFile)) {
            return ['routing' => 'subdomains', 'enabled_tiers' => ['panel', 'crm']];
        }
        $loaded = include $topologyFile;

        return is_array($loaded) ? $loaded : ['routing' => 'subdomains'];
    }
}
