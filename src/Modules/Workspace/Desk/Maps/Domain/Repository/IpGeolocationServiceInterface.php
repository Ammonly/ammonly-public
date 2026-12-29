<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\IpLocationDto;

/**
 * Contract for resolving geographical location from an IP address.
 *
 * @package App\Modules\Workspace\Desk\Maps\Domain\Repository
 */
interface IpGeolocationServiceInterface
{
    /**
     * Resolves IPv4 or IPv6 address to latitude, longitude and country/city metadata.
     *
     * @param string $ipAddress IPv4 or IPv6 address string.
     * @return IpLocationDto|null Resolved location DTO or null if unable to resolve.
     */
    public function resolveIp(string $ipAddress): ?IpLocationDto;

    /**
     * Resolves multiple IP addresses in bulk with local persistent caching.
     *
     * @param array<int, string> $ipAddresses List of IP addresses.
     * @return array<string, IpLocationDto> Map of resolved IP => IpLocationDto.
     */
    public function resolveBulk(array $ipAddresses): array;
}
