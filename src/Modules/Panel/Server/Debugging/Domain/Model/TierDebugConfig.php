<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Value Object encapsulating active debugging state and expiration timer for a specific tier.
 *
 * @package App\Modules\Panel\Server\Debugging\Domain\Model
 */
final readonly class TierDebugConfig
{
    /**
     * TierDebugConfig constructor.
     *
     * @param AppTier $tier Target architectural tier.
     * @param TierDebugLevel $level Configured verbosity level.
     * @param bool $enabled Explicit enable flag.
     * @param int|null $expiresAt Optional Unix timestamp when debug mode automatically expires.
     */
    public function __construct(
        public AppTier $tier,
        public TierDebugLevel $level,
        public bool $enabled,
        public ?int $expiresAt = null
    ) {
    }

    /**
     * Checks if debug mode has expired based on current timestamp.
     *
     * @param int|null $now Optional mock timestamp for deterministic testing.
     * @return bool True if expired.
     */
    public function isExpired(?int $now = null): bool
    {
        if ($this->expiresAt === null || $this->expiresAt <= 0) {
            return false;
        }

        $currentTime = $now ?? time();
        return $currentTime >= $this->expiresAt;
    }

    /**
     * Calculates remaining seconds until expiration.
     *
     * @param int|null $now Optional current timestamp.
     * @return int Remaining seconds, or 0 if expired or not set.
     */
    public function remainingSeconds(?int $now = null): int
    {
        if ($this->expiresAt === null || $this->expiresAt <= 0) {
            return 0;
        }

        $currentTime = $now ?? time();
        return max(0, $this->expiresAt - $currentTime);
    }

    /**
     * Resolves the effective debug level, dropping to OFF if expired or disabled.
     *
     * @param int|null $now Optional timestamp.
     * @return TierDebugLevel Effective level.
     */
    public function effectiveLevel(?int $now = null): TierDebugLevel
    {
        if (!$this->enabled || $this->isExpired($now)) {
            return TierDebugLevel::OFF;
        }

        return $this->level;
    }

    /**
     * Returns true if client debug info (stack traces) is allowed for this tier.
     *
     * @param int|null $now Optional timestamp.
     * @return bool True if full debug traces allowed.
     */
    public function isClientDebugAllowed(?int $now = null): bool
    {
        return $this->effectiveLevel($now)->allowsClientDebugInfo();
    }

    /**
     * Serializes config into associative array for API responses and Twig views.
     *
     * @param int|null $now Optional timestamp.
     * @return array<string, mixed> Serialized data.
     */
    public function toArray(?int $now = null): array
    {
        $effective = $this->effectiveLevel($now);
        $rem = $this->remainingSeconds($now);

        return [
            'tier' => $this->tier->value,
            'tier_name' => $this->tier->name,
            'level' => $this->level->value,
            'effective_level' => $effective->value,
            'enabled' => $this->enabled,
            'expires_at' => $this->expiresAt,
            'is_expired' => $this->isExpired($now),
            'remaining_seconds' => $rem,
            'badge_class' => $effective->badgeClass(),
            'label' => $effective->label(),
            'allows_client_debug' => $this->isClientDebugAllowed($now),
        ];
    }
}
