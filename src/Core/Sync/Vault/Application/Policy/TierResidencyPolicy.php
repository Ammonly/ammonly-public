<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlTierResidencyLookupRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierResidencyMode;
use PDO;

/**
 * Resolves the active Data Residency Mode (`control_plane`, `persistent`, `on_demand`) for any tier
 * and classifies modules whose records are ephemeral vs. permanently resident on `On-Demand` tiers.
 *
 * Domain-agnostic: never hardcodes tier prefixes or ties behavior to `CRM` or `Shop` names.
 *
 * @package App\Core\Sync\Vault\Application\Policy
 */
final class TierResidencyPolicy implements ResettableCacheInterface
{
    public const string SETTING_TIER_RESIDENCY_MODE = 'sync.tier_residency_mode';

    /** @var array<string, TierResidencyMode> Request-scoped `(pdoId:tier)` residency cache for HTTP workers. */
    private static array $resolvedModeCache = [];

    /** @var array<string, TierResidencyMode> Instance-scoped `(pdoId:tier)` residency cache. */
    private array $instanceModeCache = [];

    /**
     * Canonical business/communication module slugs that must NOT rest permanently on an `On-Demand` tier.
     *
     * Ordered safely so child/dependent tables evict before parent contact/company tables.
     *
     * @var array<string, string> Map of canonical module alias => physical `mod_<suffix>_records` base name.
     */
    private const array EPHEMERAL_MODULE_TABLE_BASES = [
        'ephemeral_form_submissions' => 'ephemeral_form_submissions',
        'ephemeral_shared_resources' => 'ephemeral_shared_resources',
        'cms_forms'                 => 'form_submissions',
        'forms'                      => 'form_submissions',
        'form_submissions'           => 'form_submissions',
        'cms_newsletter'            => 'form_submissions',
        'newsletter'                 => 'form_submissions',
        'cms_inquiries'             => 'product_chats',
        'cms_inquiry'               => 'product_chats',
        'inquiries'                  => 'product_chats',
        'inquiry'                    => 'product_chats',
        'product_chats'              => 'product_chats',
        'cms_digital_deliveries'    => 'digital_deliveries',
        'digital_deliveries'         => 'digital_deliveries',
        'digitals'                   => 'digital_deliveries',
        'cms_sold_items'            => 'sold_items',
        'sold_items'                 => 'sold_items',
        'cms_complaints'            => 'complaints',
        'complaints'                 => 'complaints',
        'cms_returns'               => 'returns',
        'returns'                    => 'returns',
        'cms_tickets'               => 'tickets',
        'cms_ticket'                => 'tickets',
        'tickets'                    => 'tickets',
        'cms_invoices'              => 'invoices',
        'invoices'                   => 'invoices',
        'cms_orders'                => 'orders',
        'orders'                     => 'orders',
        'cms_order'                 => 'orders',
        'cms_quotes'                => 'quotes',
        'quotes'                     => 'quotes',
        'cms_quote'                 => 'quotes',
        'cms_projects'              => 'projects',
        'projects'                   => 'projects',
        'cms_contracts'             => 'contracts',
        'contracts'                  => 'contracts',
        'cms_contacts'              => 'contacts',
        'contacts'                   => 'contacts',
        'cms_companies'             => 'companies',
        'companies'                  => 'companies',
    ];

    public function __construct(
        private readonly ?PDO $pdo = null,
    ) {
    }

    public static function resetMemoryState(): void
    {
        self::$resolvedModeCache = [];
    }

    public function resolveMode(AppTier $tier, ?PDO $overridePdo = null): TierResidencyMode
    {
        $pdo = $overridePdo ?? $this->pdo;
        if ($tier->isControlPlane() || !$pdo instanceof PDO) {
            return $tier->isControlPlane() ? TierResidencyMode::ControlPlane : $tier->defaultResidencyMode();
        }
        $cacheKey = spl_object_id($pdo) . ':' . $tier->value;
        $useStaticHttpMemo = PHP_SAPI !== 'cli';
        $cached = $this->instanceModeCache[$cacheKey]
            ?? ($useStaticHttpMemo ? (self::$resolvedModeCache[$cacheKey] ?? null) : null);
        if ($cached !== null) {
            return $cached;
        }
        $configured = $this->resolveDatabaseConfiguredMode($tier, $pdo);
        $hasLeases = $configured === null
            && SqlTableSchemaHelper::tableExists($pdo, $tier->coreTable('ephemeral_leases'));
        $resolved = $configured ?? ($hasLeases ? $tier->defaultResidencyMode() : TierResidencyMode::Persistent);
        $this->instanceModeCache[$cacheKey] = $resolved;
        if ($useStaticHttpMemo) {
            RuntimeMemoryRegistry::register(self::class);
            self::$resolvedModeCache[$cacheKey] = $resolved;
        }

        return $resolved;
    }

    public function isOnDemandTier(AppTier $tier, ?PDO $overridePdo = null): bool
    {
        return $this->resolveMode($tier, $overridePdo)->isOnDemand();
    }

    public function updateTierResidencyMode(AppTier $tier, TierResidencyMode $mode, ?PDO $overridePdo = null): void
    {
        $pdo = $overridePdo ?? $this->pdo;
        if (!$pdo instanceof PDO) {
            return;
        }
        $effective = $tier->isControlPlane() ? TierResidencyMode::ControlPlane : $mode;
        (new SqlTierResidencyLookupRepository($pdo))->updateTierResidencyMode($tier, $effective);
        $this->instanceModeCache = [];
        self::resetMemoryState();
    }

    public static function isEphemeralBusinessModule(string $moduleName): bool
    {
        $clean = self::normalizeModuleSlug($moduleName);

        return isset(self::EPHEMERAL_MODULE_TABLE_BASES[$clean]);
    }

    public static function resolveModuleTableName(AppTier $tier, string $moduleName): ?string
    {
        $clean = self::normalizeModuleSlug($moduleName);
        $base = self::EPHEMERAL_MODULE_TABLE_BASES[$clean] ?? null;

        return $base !== null ? $tier->moduleTable($base) : null;
    }

    /**
     * Returns ordered `[canonicalModule => physicalTableName]` pairs for safe dependency-ordered eviction.
     *
     * @return array<string, string>
     */
    public static function orderedEvictableTablesForTier(AppTier $tier): array
    {
        $seenBases = [];
        $ordered = [];
        foreach (self::EPHEMERAL_MODULE_TABLE_BASES as $mod => $base) {
            if (!isset($seenBases[$base])) {
                $seenBases[$base] = true;
                $ordered[$mod] = $tier->moduleTable($base);
            }
        }

        return $ordered;
    }

    public static function normalizeModuleSlug(string $moduleName): string
    {
        $clean = strtolower(trim($moduleName));
        if (str_contains($clean, '.')) {
            $clean = explode('.', $clean, 2)[1];
        }

        return $clean;
    }

    /**
     * Returns all canonical and tier-alias module slugs mapping to the same physical table base.
     *
     * @return list<string>
     */
    public static function moduleLeaseAliases(string $moduleName): array
    {
        $norm = self::normalizeModuleSlug($moduleName);
        if ($norm === '') {
            return [];
        }
        $base = self::EPHEMERAL_MODULE_TABLE_BASES[$norm] ?? null;
        if ($base === null) {
            $stripped = str_starts_with($norm, 'cms_') ? substr($norm, 4) : $norm;

            return array_values(array_unique([$norm, $stripped, 'cms_' . $stripped]));
        }
        $aliases = [$base];
        foreach (self::EPHEMERAL_MODULE_TABLE_BASES as $alias => $mappedBase) {
            if ($mappedBase === $base) {
                $aliases[] = $alias;
            }
        }

        return array_values(array_unique($aliases));
    }

    private function resolveDatabaseConfiguredMode(AppTier $tier, PDO $pdo): ?TierResidencyMode
    {
        $lookup = new SqlTierResidencyLookupRepository($pdo);

        return $this->resolveSettingOverride($tier, $pdo)
            ?? $this->resolveFromTiersTable($tier, $lookup)
            ?? $this->resolveFromSyncProfiles($tier, $lookup);
    }

    private function resolveSettingOverride(AppTier $tier, PDO $pdo): ?TierResidencyMode
    {
        $resolved = null;
        foreach ([$tier->prefix(), AppTier::controlPlane()->prefix()] as $pfx) {
            $raw = trim(RuntimeSettingResolver::getString(
                self::SETTING_TIER_RESIDENCY_MODE . '.' . $tier->value,
                $pdo,
                $pfx,
                ''
            ));
            if ($raw === '') {
                $raw = trim(RuntimeSettingResolver::getString(self::SETTING_TIER_RESIDENCY_MODE, $pdo, $pfx, ''));
            }
            if ($raw !== '') {
                $resolved = TierResidencyMode::fromRaw($raw, $tier->defaultResidencyMode());
                break;
            }
        }

        return $resolved;
    }

    private function resolveFromTiersTable(AppTier $tier, SqlTierResidencyLookupRepository $lookup): ?TierResidencyMode
    {
        $resolved = null;
        $tables = array_values(array_unique([$tier->coreTable('tiers'), AppTier::controlPlaneTiersTable()]));
        foreach ($tables as $table) {
            $row = $lookup->fetchTierResidencyRow($table, $tier->tierId());
            if ($row === null) {
                continue;
            }
            $evaluated = $this->evaluateTierResidencyRow($tier, $row);
            if ($evaluated !== null) {
                $resolved = $evaluated;
                break;
            }
        }

        return $resolved;
    }

    /** @param array<string, mixed> $row */
    private function evaluateTierResidencyRow(AppTier $tier, array $row): ?TierResidencyMode
    {
        $rawMode = strtolower(trim((string) ($row['residency_mode'] ?? '')));
        $topology = strtolower(trim((string) ($row['topology_mode'] ?? 'local')));
        $remoteOnDemand = $topology === 'remote' && $tier->descriptor()->defaultRemoteResidencyMode()->isOnDemand();

        return match (true) {
            in_array($rawMode, ['on_demand', 'ephemeral', 'ephemeral_on_demand'], true) => TierResidencyMode::OnDemand,
            $rawMode === 'persistent_override' => TierResidencyMode::Persistent,
            $remoteOnDemand => TierResidencyMode::OnDemand,
            $rawMode === 'persistent' => TierResidencyMode::Persistent,
            default => null,
        };
    }

    private function resolveFromSyncProfiles(
        AppTier $tier,
        SqlTierResidencyLookupRepository $lookup,
    ): ?TierResidencyMode {
        $resolved = null;
        $tables = array_values(array_unique([
            AppTier::controlPlane()->moduleTable('sync_profiles'),
            $tier->moduleTable('sync_profiles'),
        ]));
        foreach ($tables as $table) {
            $val = $lookup->querySyncProfileResidency($table, $tier->value);
            if ($val !== null) {
                $parsed = TierResidencyMode::fromRaw($val, TierResidencyMode::Persistent);
                if ($parsed->isOnDemand()) {
                    $resolved = $parsed;
                    break;
                }
            }
        }

        return $resolved;
    }
}
