<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain contract for reading active security provider integration configuration records.
 *
 * @package App\Modules\Panel\Automation\Integrations\Domain\Repository
 */
interface SecurityIntegrationLookupRepositoryInterface
{
    /**
     * Loads the available integration record configured for the given security provider driver slug.
     *
     * @param string $driver Registered provider driver identifier.
     * @return array{status: string, api_url: ?string, config: array<string, mixed>}|null
     */
    public function findActiveDriverConfig(string $driver): ?array;
}
