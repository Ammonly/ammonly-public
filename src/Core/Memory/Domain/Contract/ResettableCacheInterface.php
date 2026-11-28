<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Memory\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Unified contract for classes holding in-memory static caches or transient buffers
 * that must be deterministically released between tiers, batch chunks, CLI jobs, or subrequests.
 */
interface ResettableCacheInterface
{
    /**
     * Releases all in-memory static state held by the implementing class.
     */
    public static function resetMemoryState(): void;
}
