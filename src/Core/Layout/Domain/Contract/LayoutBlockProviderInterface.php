<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for resolving assigned block class names for a layout position.
 *
 * @package App\Core\Layout\Domain\Contract
 */
interface LayoutBlockProviderInterface
{
    /**
     * Fetches assigned block class names for position.
     *
     * @param string $positionCode Position code.
     * @param string $themeName    Theme name.
     * @return array<int, string> List of block class names.
     */
    public function fetchPositionBlocksFromDb(string $positionCode, string $themeName): array;
}
