<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\IpLocationDto;

/**
 * Contract for reading binary MaxMind MMDB format database records.
 *
 * @package App\Modules\Workspace\Desk\Maps\Domain\Repository
 */
interface MaxMindMmdbReaderInterface
{
    /**
     * Attempts to resolve IP to coordinates and metadata.
     *
     * @param string $ip IPv4 or IPv6 string.
     * @return IpLocationDto|null Resolved DTO or null if not found.
     */
    public function lookup(string $ip): ?IpLocationDto;

    /**
     * Checks if MMDB reader instance is opened and valid.
     */
    public function isAvailable(): bool;
}
