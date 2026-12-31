<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract allowing modules to react to M:M pivot row unlinking (e.g. recording consent withdrawal)
 * without coupling Core Engine to domain modules.
 */
interface RelationMmUnlinkHookInterface
{
    /**
     * Prepares domain state before an M:M pivot row is deleted; returns opaque state for `afterUnlink()` or null.
     *
     * @return array<string, mixed>|null
     */
    public function beforeUnlink(
        ModuleMetadata $sourceModule,
        int $sourceRecordId,
        ModuleMetadata $targetModule,
        int $targetRecordId,
        ?PermissionContext $context = null,
    ): ?array;

    /**
     * Runs after the M:M pivot row has been deleted when `beforeUnlink()` returned non-null state.
     *
     * @param array<string, mixed> $state
     */
    public function afterUnlink(array $state, ?PermissionContext $context = null): void;
}
