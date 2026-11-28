<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Value object encapsulating SQL aliases and parameter prefixes for owner scope clause generation.
 *
 * @package App\Core\Engine\Application\Query\Clause\Filter
 */
final readonly class OwnerScopeAliases
{
    /**
     * @param string $paramPrefix Parameter prefix for actor identifiers.
     * @param string $sidPrefix   Parameter prefix for organizational structure identifiers.
     * @param string $subAlias    Co-owners subquery table alias.
     * @param string $accAlias    Access user owners table alias.
     * @param string $accessCol   Column name determining special access permissions.
     */
    public function __construct(
        public string $paramPrefix = 'actor',
        public string $sidPrefix = 'act',
        public string $subAlias = '_co_rel',
        public string $accAlias = '_acc',
        public string $accessCol = 'special_access',
    ) {
    }
}
