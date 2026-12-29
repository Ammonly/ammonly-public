<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for public PDF document hash verification and audit counters.
 *
 * @package App\Modules\Panel\System\Pdf\Domain\Repository
 */
interface DocumentVerificationRepositoryInterface
{
    /**
     * Finds verification record by hash and increments verification audit counter.
     *
     * @param string $hash Sanitized document verification hash.
     * @return array<string, mixed>|null Verification record dictionary or null.
     */
    public function findByHashAndTouch(string $hash): ?array;
}
