<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Repository contract resolving configured internal email domains from organizational structure units.
 *
 * @package App\Modules\Panel\Identity\Structure\Domain\Repository
 */
interface OrganizationDomainRepositoryInterface
{
    /**
     * Loads raw domain configuration values from the active tier structure records.
     *
     * @return list<string>
     */
    public function fetchRawDomainEntries(): array;

    /**
     * Returns an instance scoped to the specified database tier prefix.
     */
    public function forPrefix(string $tablePrefix): self;
}
