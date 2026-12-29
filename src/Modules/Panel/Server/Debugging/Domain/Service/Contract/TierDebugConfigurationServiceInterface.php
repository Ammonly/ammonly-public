<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Domain\Service\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Domain\Model\TierDebugConfig;
use App\Modules\Panel\Server\Debugging\Domain\Model\TierDebugLevel;

/**
 * Contract governing per-tier debugging configuration and dynamic safety expiration.
 *
 * @package App\Modules\Panel\Server\Debugging\Domain\Service\Contract
 */
interface TierDebugConfigurationServiceInterface
{
    /**
     * Retrieves active debugging configuration for a specific tier.
     *
     * @param AppTier $tier Target tier.
     * @param int|null $now Optional mock timestamp.
     * @return TierDebugConfig Active configuration state.
     */
    public function getConfig(AppTier $tier, ?int $now = null): TierDebugConfig;

    /**
     * Retrieves all tier debugging configurations mapped by tier identifier.
     *
     * @param int|null $now Optional mock timestamp.
     * @return array<string, TierDebugConfig> Map of tier value to configuration.
     */
    public function getAllConfigs(?int $now = null): array;

    /**
     * Updates debugging level for a tier with optional auto-expiration duration.
     *
     * @param AppTier $tier Target tier.
     * @param TierDebugLevel $level Requested verbosity level.
     * @param bool $enabled Explicit enable flag.
     * @param int|null $durationSeconds Seconds until auto-expiration (null or 0 for indefinite).
     * @return TierDebugConfig Updated configuration.
     */
    public function setDebugLevel(
        AppTier $tier,
        TierDebugLevel $level,
        bool $enabled = true,
        ?int $durationSeconds = null
    ): TierDebugConfig;

    /**
     * Disables debugging mode immediately for target tier.
     *
     * @param AppTier $tier Target tier.
     * @return TierDebugConfig Updated configuration.
     */
    public function disableDebug(AppTier $tier): TierDebugConfig;

    /**
     * Checks if client debug information (stack traces) is currently active for tier.
     *
     * @param AppTier $tier Target tier.
     * @param int|null $now Optional mock timestamp.
     * @return bool True if active.
     */
    public function isTierDebugActive(AppTier $tier, ?int $now = null): bool;

    /**
     * Resolves effective debug verbosity level for tier.
     *
     * @param AppTier $tier Target tier.
     * @param int|null $now Optional mock timestamp.
     * @return TierDebugLevel Effective level.
     */
    public function getEffectiveLevel(AppTier $tier, ?int $now = null): TierDebugLevel;
}
