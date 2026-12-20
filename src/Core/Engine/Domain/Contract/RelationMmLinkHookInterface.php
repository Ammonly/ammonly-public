<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract allowing modules to validate and react to M:M pivot link creation without coupling Core Engine.
 */
interface RelationMmLinkHookInterface
{
    /**
     * Validates an M:M link before pivot insertion; returns opaque state passed to `afterLink()` or null.
     *
     * @return array<string, mixed>|null
     */
    public function beforeLink(
        ModuleMetadata $sourceModule,
        int $sourceRecordId,
        ModuleMetadata $targetModule,
        int $targetRecordId,
        ?PermissionContext $context = null,
    ): ?array;

    /**
     * Runs after the M:M pivot row has been inserted when `beforeLink()` returned non-null state.
     *
     * @param array<string, mixed> $state
     */
    public function afterLink(array $state, ?PermissionContext $context = null): void;
}
