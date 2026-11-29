<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pluggable business-state immutability policy evaluated before Web and API record mutations.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface RecordStateLockPolicyInterface
{
    /**
     * Returns a machine-readable lock reason when mutation is forbidden, or `null` when mutable.
     *
     * @param array<string, mixed> $recordSnapshot
     */
    public function detectMutationBlockReason(
        string $moduleName,
        array $recordSnapshot,
        string $operation = 'edit',
    ): ?string;
}
