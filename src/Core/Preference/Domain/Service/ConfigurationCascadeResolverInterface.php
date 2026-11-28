<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Domain\Model\PreferenceScope;

/**
 * Contract for Hierarchical Multi-Layer Configuration Resolution.
 *
 * Evaluates preferences through user, device, entity, module, and system fallback levels.
 *
 * @package App\Core\Preference\Domain\Service
 */
interface ConfigurationCascadeResolverInterface
{
    /**
     * Resolves a configuration value through the multi-layer hierarchy.
     *
     * @param PreferenceScope $scope           User and contextual scope.
     * @param string          $key             Configuration key name.
     * @param mixed           $fallbackDefault Default value if no level provides a configuration.
     * @return mixed Resolved configuration value.
     */
    public function resolve(PreferenceScope $scope, string $key, mixed $fallbackDefault = null): mixed;
}
