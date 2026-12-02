<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Declarative tier access requirement evaluated centrally before domain route dispatch.
 */
final readonly class TierRouteRequirement
{
    public function __construct(
        public ?string $requiredCapability = null,
        public ?string $forbiddenCapability = null,
        public ?string $requiredModule = null,
    ) {
    }

    public static function controlPlane(): self
    {
        return new self(requiredCapability: 'control_plane');
    }

    public static function capability(string $capability): self
    {
        return new self(requiredCapability: $capability);
    }

    public static function nonStorefront(?string $requiredModule = null): self
    {
        return new self(forbiddenCapability: 'storefront', requiredModule: $requiredModule);
    }

    public static function module(string $moduleName): self
    {
        return new self(requiredModule: $moduleName);
    }

    public function isSatisfiedBy(AppTier $tier, ?PDO $pdo = null): bool
    {
        if (
            $this->requiredCapability !== null
            && !TierAccessPolicy::hasCapability($tier, $this->requiredCapability)
        ) {
            return false;
        }
        if (
            $this->forbiddenCapability !== null
            && TierAccessPolicy::hasCapability($tier, $this->forbiddenCapability)
        ) {
            return false;
        }

        return $this->requiredModule === null
            || TierAccessPolicy::isModuleOperationalOnTier($tier, $this->requiredModule, $pdo);
    }
}
