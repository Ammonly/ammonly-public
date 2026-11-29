<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Docker, Nginx, and container-scoping metadata resolved for a platform or extension tier.
 */
final readonly class DockerTierDescriptor
{
    public function __construct(
        public int $id,
        public string $name,
        public string $prefix,
        public string $routeSegment,
        public bool $isPanel,
        public bool $usesWorkloadDockerTarget,
        public bool $mountsExtensions,
    ) {
    }

    public function envSuffix(): string
    {
        return strtoupper(str_replace('-', '_', $this->name));
    }

    public function sqlPassEnvKey(): string
    {
        return 'SQL_PASS_' . $this->envSuffix();
    }

    public function tierKeyEnvKey(): string
    {
        return 'AMMONLY_TIER_KEY_' . $this->envSuffix();
    }

    public function tierUrlEnvKey(): string
    {
        return 'AMMONLY_' . $this->envSuffix() . '_URL';
    }
}
