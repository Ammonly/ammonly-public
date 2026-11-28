<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Model\SyncProfile;

/**
 * Execution context container for a single record synchronization invocation.
 *
 * @package App\Core\Sync\Domain\DTO
 */
final readonly class SyncInvocationContext
{
    public function __construct(
        public SyncProfile $profile,
        public string $sourceTier,
        public string $targetTier,
        public string $sourceModule,
        public string $targetModule,
        public int $recordId,
        public string $traceId
    ) {
    }
}
