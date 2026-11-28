<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Strongly-typed PHP 8.4 `readonly` Value Object passed to `RecordLifecycleHookInterface` listeners.
 *
 * @package App\Core\Engine\Domain\Event
 */
final readonly class RecordLifecycleHookContext
{
    /**
     * @param array<string, mixed>      $payload
     * @param array<string, mixed>|null $snapshot
     */
    public function __construct(
        public ModuleMetadata $module,
        public string $phase,
        public ?int $recordId,
        public array $payload,
        public ?array $snapshot,
        public PermissionContext $actorContext,
    ) {
    }
}
