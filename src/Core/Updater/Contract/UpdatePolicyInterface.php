<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Dto\UpdateManifestDto;

/**
 * Contract for enforcing high-level update security policies (quorum, anti-replay, revocation, TTL).
 *
 * @package App\Core\Updater\Contract
 */
interface UpdatePolicyInterface
{
    /**
     * Evaluates manifest against security policy rules.
     *
     * @param UpdateManifestDto $manifest Parsed manifest DTO.
     * @param int $currentSystemEpoch Current installed platform version epoch counter.
     * @param KeyRingInterface $keyRing Trusted keyring.
     * @return list<string> Validation error messages. Empty list indicates full compliance.
     */
    public function evaluate(
        UpdateManifestDto $manifest,
        int $currentSystemEpoch,
        KeyRingInterface $keyRing
    ): array;
}
