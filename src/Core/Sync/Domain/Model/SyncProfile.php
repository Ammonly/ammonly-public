<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\TierResidencyMode;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Synchronization Profile Entity.
 *
 * Represents a synchronization profile orchestrating data flow across isolated tiers.
 *
 * @package App\Core\Sync\Domain\Model
 */
final readonly class SyncProfile
{
    /**
     * @param int                       $id                  Primary profile ID.
     * @param string                    $name                Human-readable profile title.
     * @param SyncDirection             $direction           Synchronization direction strategy.
     * @param ConflictResolution        $conflictResolution  Conflict resolution rule.
     * @param bool                      $isActive            Active operational state.
     * @param int                       $syncIntervalMinutes Periodic interval in minutes.
     * @param string|null               $description         Operational notes or scope details.
     * @param list<array<string,mixed>> $modules             Configured synchronized modules.
     */
    public function __construct(
        public int $id,
        public string $name,
        public SyncDirection $direction,
        public ConflictResolution $conflictResolution,
        public bool $isActive,
        public int $syncIntervalMinutes = 15,
        public ?string $description = null,
        public array $modules = [],
        public string $sourceTier = 'workspace',
        public string $targetTier = 'cms',
        public int $owner = 1,
        public int $specialAccess = 1,
        public TierResidencyMode $residencyMode = TierResidencyMode::Persistent,
        public int $hydrationCircuitBreakerPerMin = 30,
    ) {
    }

    /**
     * Checks if a given module is configured as either source or target module in this profile.
     *
     * @param string $module Module machine name.
     * @return bool
     */
    public function hasModule(string $module): bool
    {
        return array_any(
            $this->modules,
            static fn(array $mod): bool => (
                ($mod['source_module'] ?? '') === $module
                || ($mod['target_module'] ?? '') === $module
            ) && self::isModuleRowActive($mod)
        );
    }

    /**
     * Returns module configuration array matching either source_module or target_module.
     *
     * @param string $module
     * @return array<string, mixed>|null
     */
    public function getModuleConfig(string $module): ?array
    {
        $direct = array_find(
            $this->modules,
            static fn(array $mod): bool => ($mod['source_module'] ?? '') === $module
        );
        if ($direct !== null) {
            return $direct;
        }

        return array_find(
            $this->modules,
            static fn(array $mod): bool => ($mod['target_module'] ?? '') === $module
        );
    }

    /**
     * Resolves opposite destination tier for bidirectional or one-way profiles.
     */
    public function resolveTargetTier(string $sourceTier): string
    {
        $normSource = strtolower(trim($sourceTier));
        $profSource = strtolower(trim($this->sourceTier));
        $profTarget = strtolower(trim($this->targetTier));
        $paired = match (true) {
            $normSource === $profSource && $profTarget !== '' && $profTarget !== $normSource => $profTarget,
            $normSource === $profTarget && $profSource !== '' && $profSource !== $normSource => $profSource,
            default => null,
        };
        if ($paired !== null) {
            return $paired;
        }
        $otherWorkload = array_find(
            TierRegistry::workloadNames(),
            static fn(string $candidate): bool => $candidate !== $normSource
        );

        return $otherWorkload ?? ($profTarget !== '' ? $profTarget : $normSource);
    }

    /**
     * Resolves mapped target module name using direct or reverse profile configuration.
     */
    public function resolveTargetModule(string $sourceModule): ?string
    {
        foreach ($this->modules as $mod) {
            if (($mod['source_module'] ?? '') === $sourceModule && self::isModuleRowActive($mod)) {
                return !empty($mod['target_module']) ? (string) $mod['target_module'] : $sourceModule;
            }
        }

        foreach ($this->modules as $mod) {
            if (($mod['target_module'] ?? '') === $sourceModule
                && self::isModuleRowActive($mod)
                && !empty($mod['source_module'])
            ) {
                return (string) $mod['source_module'];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $mod */
    private static function isModuleRowActive(array $mod): bool
    {
        if (array_key_exists('special_access', $mod)) {
            return (int) $mod['special_access'] === 1;
        }
        if (array_key_exists('is_active', $mod)) {
            return !empty($mod['is_active']);
        }

        return true;
    }
}
