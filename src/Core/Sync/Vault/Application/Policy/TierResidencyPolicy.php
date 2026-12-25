<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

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
final readonly class TierResidencyPolicy
{
    public const string SETTING_TIER_RESIDENCY_MODE = 'sync.tier_residency_mode';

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
        'shop_forms'                 => 'form_submissions',
        'forms'                      => 'form_submissions',
        'form_submissions'           => 'form_submissions',
        'shop_newsletter'            => 'form_submissions',
        'newsletter'                 => 'form_submissions',
        'shop_inquiries'             => 'product_chats',
        'inquiries'                  => 'product_chats',
        'product_chats'              => 'product_chats',
        'shop_digital_deliveries'    => 'digital_deliveries',
        'digital_deliveries'         => 'digital_deliveries',
        'shop_sold_items'            => 'sold_items',
        'sold_items'                 => 'sold_items',
        'shop_complaints'            => 'complaints',
        'complaints'                 => 'complaints',
        'shop_returns'               => 'returns',
        'returns'                    => 'returns',
        'shop_tickets'               => 'tickets',
        'tickets'                    => 'tickets',
        'shop_invoices'              => 'invoices',
        'invoices'                   => 'invoices',
        'shop_orders'                => 'orders',
        'orders'                     => 'orders',
        'shop_order'                 => 'orders',
        'shop_quotes'                => 'quotes',
        'quotes'                     => 'quotes',
        'shop_quote'                 => 'quotes',
        'shop_projects'              => 'projects',
        'projects'                   => 'projects',
        'shop_contracts'             => 'contracts',
        'contracts'                  => 'contracts',
        'shop_contacts'              => 'contacts',
        'contacts'                   => 'contacts',
        'shop_companies'             => 'companies',
        'companies'                  => 'companies',
    ];

    public function __construct(
        private ?PDO $pdo = null,
    ) {
    }

    public function resolveMode(AppTier $tier, ?PDO $overridePdo = null): TierResidencyMode
    {
        if ($tier->isControlPlane()) {
            return TierResidencyMode::ControlPlane;
        }

        $pdo = $overridePdo ?? $this->pdo;
        $configured = $pdo instanceof PDO ? $this->resolveDatabaseConfiguredMode($tier, $pdo) : null;

        return $configured ?? $tier->defaultResidencyMode();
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
            $stripped = str_starts_with($norm, 'shop_') ? substr($norm, 5) : $norm;

            return array_values(array_unique([$norm, $stripped, 'shop_' . $stripped]));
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
        if (in_array($rawMode, ['on_demand', 'ephemeral', 'ephemeral_on_demand'], true)) {
            return TierResidencyMode::OnDemand;
        }
        if ($rawMode === 'persistent_override') {
            return TierResidencyMode::Persistent;
        }
        $topology = strtolower(trim((string) ($row['topology_mode'] ?? 'local')));

        return ($topology === 'remote' && $tier->descriptor()->defaultRemoteResidencyMode()->isOnDemand())
            ? TierResidencyMode::OnDemand
            : null;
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
