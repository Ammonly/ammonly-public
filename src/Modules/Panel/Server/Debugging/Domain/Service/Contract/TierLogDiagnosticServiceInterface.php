<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Domain\Service\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Domain\Model\TierDiagnosticDto;

/**
 * Contract for inspecting filesystem permissions, log file sizes, and storage health per tier.
 *
 * @package App\Modules\Panel\Server\Debugging\Domain\Service\Contract
 */
interface TierLogDiagnosticServiceInterface
{
    /**
     * Inspects target tier log directory, checking writability and accumulating file metrics.
     *
     * @param AppTier $tier Architectural tier.
     * @return TierDiagnosticDto Diagnostic result.
     */
    public function getTierDiagnostic(AppTier $tier): TierDiagnosticDto;

    /**
     * Inspects all application tiers and returns diagnostic map.
     *
     * @return array<string, TierDiagnosticDto> Map of tier value to diagnostics.
     */
    public function getAllTierDiagnostics(): array;
}
