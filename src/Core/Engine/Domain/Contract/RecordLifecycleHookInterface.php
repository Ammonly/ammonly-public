<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;

/**
 * Typed Domain Lifecycle Hook for Universal CRUD Operations (`before_*` / `after_*`).
 *
 * Enables modules (taxes, currencies, discounts, invoices, sync outbox, API compiler)
 * to attach domain invariants to `UniversalCrudService` without duplicating CRUD controllers.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface RecordLifecycleHookInterface
{
    public function supportsModule(string $moduleName, string $phase): bool;

    /**
     * Processes the lifecycle hook and returns the (optionally enriched) payload array.
     *
     * @return array<string, mixed>
     */
    public function handle(RecordLifecycleHookContext $hookContext): array;
}
