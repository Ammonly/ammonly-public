<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Domain\Model\PreferenceScope;

/**
 * Command for resetting/deleting user preferences by scope.
 *
 * @package App\Core\Preference\Application\Command
 */
final readonly class ResetUserPreferencesCommand
{
    /**
     * ResetUserPreferencesCommand constructor.
     *
     * @param PreferenceScope $scope Scope defining the user, device, and module to reset.
     * @param string|null     $key   Optional specific key to reset.
     */
    public function __construct(
        public PreferenceScope $scope,
        public ?string $key = null,
    ) {
    }
}
