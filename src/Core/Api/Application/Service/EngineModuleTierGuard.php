<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Validates module ownership per architectural tier for dynamic engine routes
 * delegating uniformly to {@see TierAccessPolicy} across all tiers (including `Panel`).
 */
class EngineModuleTierGuard implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 256;

    /** @var array<string, list<int>> Explicit static overrides set via setModuleTierCache(). */
    private static array $seededModuleTierCache = [];

    /** @var array<string, bool> PDO-scoped cache of tier+module permission decisions. */
    private static array $tierModuleCache = [];

    private readonly ?PDO $pdo;

    /** Sets module tier in cache for testing or warmup. */
    public static function setModuleTierCache(string $moduleName, int $tierId): void
    {
        $clean = strtolower(trim($moduleName));
        if (!isset(self::$seededModuleTierCache[$clean])) {
            self::$seededModuleTierCache[$clean] = [];
        }
        if (!in_array($tierId, self::$seededModuleTierCache[$clean], true)) {
            self::$seededModuleTierCache[$clean][] = $tierId;
        }
        RuntimeMemoryRegistry::register(self::class);
    }

    /** @return list<string> */
    public static function getControlPlaneOnlyModules(?PDO $pdo = null): array
    {
        return SqlModuleCatalogReader::getControlPlaneOnlyModules($pdo);
    }

    /** @return list<string> */
    public static function getConfigurationModules(?PDO $pdo = null): array
    {
        return SqlModuleCatalogReader::getConfigurationModules($pdo);
    }

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = SqlModuleCatalogReader::resolveEffectivePdo($pdo);
    }

    /**
     * Checks if given module belongs to or is accessible by the specified tier.
     *
     * Supports both `(AppTier $tier, string $moduleName)` and `(string $moduleName, AppTier $tier)` signatures.
     */
    public function isModuleAllowedForTier(
        AppTier|string $tierOrModule,
        string|AppTier $moduleOrTier,
        ?AppTier $issuerTier = null,
    ): bool {
        [$tier, $moduleName] = $this->normalizeTierAndModule($tierOrModule, $moduleOrTier);
        $cleanName = strtolower(trim($moduleName));
        if ($tier === null || $cleanName === '') {
            return false;
        }
        if (isset(self::$seededModuleTierCache[$cleanName])) {
            return in_array($tier->tierId(), self::$seededModuleTierCache[$cleanName], true);
        }

        return $this->evaluateTierModuleAllowance($tier, $cleanName, $issuerTier);
    }

    /**
     * Extracts module name from normalized API route path if matching engine or module-scoped pattern.
     */
    public function extractModuleNameFromPath(string $path): ?string
    {
        $clean = '/' . ltrim($path, '/');
        $tierAlt = implode('|', array_map(static fn(string $n): string => preg_quote($n, '#'), TierRegistry::names()));
        $withoutPlane = (string) preg_replace(
            '#^/api/v1/(?:(?:' . $tierAlt . ')/)?(?:(?:system|user|guest)/)?#i',
            '/api/v1/',
            $clean
        );
        if (preg_match('#^/api/v1/engine/(?:system_tags|tags)/(?:module|record)/\d+#i', $withoutPlane) === 1) {
            return null;
        }
        $patterns = [
            '#^/api/v1/(workflows)(?:/|$)#',
            '#^/api/v1/(?:records|modules|engine)/([a-zA-Z0-9_-]+)#',
            '#^/api/v1/comments/(?!mentions(?:/|$))([a-zA-Z][a-zA-Z0-9_-]*)/\d+#',
            '#^/api/v1/line-items/fields/([a-zA-Z0-9_-]+)#',
            '#^/api/v1/line-items/(?!calculate(?:/|$)|fields(?:/|$)|items(?:/|$))([a-zA-Z0-9_-]+)/\d+#',
            '#^/api/v1/([a-zA-Z0-9_-]+)/kanban(?:/|$)#',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $withoutPlane, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    /** Clears in-memory static cache. */
    public static function clearCache(): void
    {
        self::$seededModuleTierCache = [];
        self::$tierModuleCache = [];
        SqlModuleCatalogReader::resetMemoryState();
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /**
     * @return array{0: ?AppTier, 1: string}
     */
    private function normalizeTierAndModule(AppTier|string $tierOrModule, string|AppTier $moduleOrTier): array
    {
        if ($tierOrModule instanceof AppTier) {
            $moduleName = is_string($moduleOrTier) ? $moduleOrTier : $moduleOrTier->value;

            return [$tierOrModule, $moduleName];
        }

        $tier = $moduleOrTier instanceof AppTier
            ? $moduleOrTier
            : AppTier::tryFromProfile($moduleOrTier);

        return [$tier, $tierOrModule];
    }

    private function evaluateTierModuleAllowance(
        AppTier $tier,
        string $cleanName,
        ?AppTier $issuerTier = null,
    ): bool {
        $isControlPlaneIssuer = $issuerTier !== null && TierAccessPolicy::canManageSystemMetadata($issuerTier);
        $prefix = (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix();
        $pdoSeed = $this->pdo !== null ? spl_object_id($this->pdo) . ':' . $prefix : 'bootstrap';
        $issuerScope = $isControlPlaneIssuer ? 'cp' : 'std';
        $decisionKey = "{$pdoSeed}:{$tier->tierId()}:{$issuerScope}:{$cleanName}";
        if (BoundedLruMap::has(self::$tierModuleCache, $decisionKey)) {
            return (bool) BoundedLruMap::get(self::$tierModuleCache, $decisionKey);
        }

        $isAllowed = TierAccessPolicy::isModuleOperationalOnTier($tier, $cleanName, $this->pdo, $issuerTier);
        if ($isAllowed || $this->pdo !== null) {
            BoundedLruMap::put(self::$tierModuleCache, $decisionKey, $isAllowed, self::MAX_CACHE_ENTRIES, self::class);
        }

        return $isAllowed;
    }
}
