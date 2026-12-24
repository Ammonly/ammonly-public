<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Vault\Domain\Model\WriteOnlyIntakeReceipt;

/**
 * Strict Write-Only Intake Persistence Contract for `On-Demand` Tiers.
 *
 * Physically exposes ONLY blind-drop insertion (`INSERT` + local outbox enqueue).
 * Zero `find*`, `list*`, `count*`, or `exists*` read methods are permitted on this interface.
 *
 * @package App\Core\Sync\Vault\Domain\Contract
 */
interface WriteOnlyIntakeRepositoryInterface
{
    /**
     * Atomically inserts an ephemeral intake row and enqueues its outbox sync event.
     *
     * @param string               $moduleName Canonical module slug (e.g. `shop_newsletter`, `shop_leads`).
     * @param array<string, mixed> $payload    Validated column => scalar value map.
     * @param string               $operation  Outbox operation (`create`, `upsert`, `quote_sign`, `submit_form`).
     */
    public function insertIntakeRecord(
        string $moduleName,
        array $payload,
        string $operation = 'create',
    ): WriteOnlyIntakeReceipt;
}
