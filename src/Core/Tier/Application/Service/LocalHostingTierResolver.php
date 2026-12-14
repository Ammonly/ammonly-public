<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Resolves which architectural tiers are physically hosted on the current node versus remote paired nodes.
 *
 * Prevents cross-prefix SQL queries on standalone workload containers (`AMMONLY_APP_PROFILE = helpdesk|crm|shop`)
 * and on multi-server Panel nodes (`p_core_tiers.topology_mode = remote` or `is_active = 0`).
 *
 * @package App\Core\Tier\Application\Service
 */
final class LocalHostingTierResolver
{
    /**
     * Returns only the `AppTier` instances physically hosted on the current node's database.
     *
     * @return list<AppTier>
     */
    public static function resolveLocallyHostedTiers(
        ?PDO $pdo = null,
        ?AppTier $explicitTier = null,
        string $probeTableSuffix = 'core_settings_records',
    ): array {
        $forced = $explicitTier ?? self::resolveExplicitWorkloadProfile();
        if ($forced !== null) {
            return [$forced];
        }

        $fromTopology = self::resolveLocalTiersFromTopology($pdo);
        if ($fromTopology !== null || $pdo === null) {
            return $fromTopology ?? AppTier::cases();
        }

        $present = [];
        foreach (AppTier::cases() as $tier) {
            if (SqlTableSchemaHelper::getTableColumns($pdo, $tier->prefix() . $probeTableSuffix) !== []) {
                $present[] = $tier;
            }
        }

        return $present !== [] ? $present : [(new TierPrefixResolver(pdo: $pdo))->resolveTier()];
    }

    /**
     * Determines whether `$targetTier` is physically hosted on the current node's database.
     */
    public static function isLocallyHosted(
        AppTier $targetTier,
        ?PDO $pdo = null,
        string $probeTableSuffix = 'core_settings_records',
    ): bool {
        return in_array(
            $targetTier,
            self::resolveLocallyHostedTiers($pdo, null, $probeTableSuffix),
            true
        );
    }

    /**
     * Determines whether `$targetTier` is an active paired remote cluster node (`topology_mode = remote`).
     */
    public static function isRemotePaired(AppTier $targetTier, ?PDO $pdo = null): bool
    {
        if ($pdo === null || SqlTableSchemaHelper::getTableColumns($pdo, AppTier::controlPlaneTiersTable()) === []) {
            return false;
        }
        $dtos = (new TierTopologyService($pdo))->listTiers('all', $targetTier->value, true);
        $dto = $dtos[0] ?? null;

        return $dto !== null && $dto->isActive && $dto->topologyMode === 'remote';
    }

    private static function resolveExplicitWorkloadProfile(): ?AppTier
    {
        $raw = null;
        if (defined('AMMONLY_APP_PROFILE')) {
            $raw = (string) AMMONLY_APP_PROFILE;
        } else {
            $envVal = $_SERVER['AMMONLY_APP_PROFILE']
                ?? ($_ENV['AMMONLY_APP_PROFILE'] ?? (getenv('AMMONLY_APP_PROFILE') ?: null));
            $raw = is_string($envVal) ? $envVal : null;
        }
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $tier = AppTier::tryFromProfile(trim($raw));

        return ($tier !== null && !$tier->isControlPlane()) ? $tier : null;
    }

    /**
     * @return list<AppTier>|null
     */
    private static function resolveLocalTiersFromTopology(?PDO $pdo): ?array
    {
        if ($pdo === null || SqlTableSchemaHelper::getTableColumns($pdo, AppTier::controlPlaneTiersTable()) === []) {
            return null;
        }
        $dtos = (new TierTopologyService($pdo))->listTiers('all', null, true);
        if ($dtos === []) {
            return null;
        }

        $local = [];
        foreach ($dtos as $dto) {
            if (!$dto->isActive || $dto->topologyMode !== 'local') {
                continue;
            }
            $tier = AppTier::tryFromProfile($dto->code) ?? AppTier::tryFromTierId($dto->tierId);
            if ($tier !== null) {
                $local[$tier->value] = $tier;
            }
        }

        return $local !== [] ? array_values($local) : [AppTier::panel()];
    }
}
