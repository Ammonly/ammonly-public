<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Domain\Model\PreferenceScope;

/**
 * Query for retrieving a resolved preference through the multi-layer hierarchy.
 *
 * @package App\Core\Preference\Application\Query
 */
final readonly class GetResolvedPreferenceQuery
{
    /**
     * GetResolvedPreferenceQuery constructor.
     *
     * @param PreferenceScope $scope           User and contextual scope.
     * @param string          $key             Preference key name.
     * @param mixed           $fallbackDefault Fallback default value.
     */
    public function __construct(
        public PreferenceScope $scope,
        public string $key,
        public mixed $fallbackDefault = null,
    ) {
    }
}
