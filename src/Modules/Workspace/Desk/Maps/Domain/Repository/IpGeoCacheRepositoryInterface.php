<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\IpLocationDto;

/**
 * Pure Domain contract for persistent IP geolocation cache reads, hit increments, and upserts.
 */
interface IpGeoCacheRepositoryInterface
{
    /**
     * @param list<string> $ips
     * @return array<string, IpLocationDto>
     */
    public function findManyAndIncrementHits(array $ips): array;

    public function upsertLocation(IpLocationDto $dto): void;
}
