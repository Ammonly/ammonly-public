<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Domain repository contract for reading or idempotently initializing a tier's immutable installation serial number.
 *
 * @package App\Modules\Panel\Server\Updates\Domain\Repository
 */
interface TierSerialNumberRepositoryInterface
{
    /**
     * Returns the persisted `system_serial_number` for `$tier`, or generates and stores one if absent.
     */
    public function resolveOrCreate(AppTier $tier): string;
}
