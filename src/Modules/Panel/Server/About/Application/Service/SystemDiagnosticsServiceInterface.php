<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Server\About\Domain\Model\RequirementCheckResult;
use App\Modules\Panel\Server\About\Domain\Model\SystemRequirement;

/**
 * System Diagnostics Service Interface.
 *
 * Contract for executing runtime benchmarks and diagnostics against system requirements.
 *
 * @package App\Modules\Panel\Server\About\Application\Service
 */
interface SystemDiagnosticsServiceInterface
{
    /**
     * Executes live benchmark inspection and returns formatted diagnostic report.
     *
     * @param string|null $filterCategory Optional category filter.
     * @param bool        $forceRefresh    Whether to bypass cached metrics and run live benchmark.
     * @return array<string, mixed> Structured diagnostics payload.
     */
    public function runDiagnostics(?string $filterCategory = null, bool $forceRefresh = false): array;

    /**
     * Evaluates a single system requirement based on its category and key.
     *
     * @param SystemRequirement $req System requirement definition.
     * @return RequirementCheckResult Evaluated result.
     */
    public function evaluateRequirement(SystemRequirement $req): RequirementCheckResult;
}
