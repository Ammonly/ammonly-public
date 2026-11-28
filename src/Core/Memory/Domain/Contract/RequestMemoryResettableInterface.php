<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Memory\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for stateful services holding per-request in-memory buffers that can be released
 * between requests or worker cycles without evicting persistent L1/L2 (APCu/FileCache) stores.
 */
interface RequestMemoryResettableInterface
{
    /**
     * Releases transient in-memory request buffers while preserving persistent cross-request caches.
     */
    public function resetRequestMemory(): void;
}
