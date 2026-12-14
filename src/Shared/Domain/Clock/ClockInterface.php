<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Domain\Clock;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Pure Domain Clock Contract (PSR-20 signature-compatible).
 *
 * Centralizes current-time access so domain and application services remain deterministic
 * under test without importing external framework namespaces into the Domain layer.
 *
 * @package App\Shared\Domain\Clock
 */
interface ClockInterface
{
    /**
     * Returns the current instant as an immutable DateTime instance.
     */
    public function now(): DateTimeImmutable;
}
