<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Process\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Process\Domain\Model\ModuleProcessConfig;
use App\Core\Process\Domain\Model\StageOptionMetadata;

/**
 * Pure domain/application calculator computing stage-driven probability, weighted amount,
 * estimated margin, and MRR/ARR equivalents without hardcoded field names or DB dependencies.
 *
 * @package App\Core\Process\Application\Service
 */
final readonly class ProcessMetricsCalculator
{
    /**
     * Computes updated metric fields (`probability`, `weighted_amount`, `margin`) for a record payload.
     *
     * @param array<string, mixed> $payload Merged record state (`snapshot + incoming data`).
     * @return array<string, int|float> Map of column names to calculated values.
     */
    public function computeRecordMetrics(
        ModuleProcessConfig $config,
        array $payload,
        ?StageOptionMetadata $stageOption = null,
        ?int $checklistPct = null,
        bool $preserveManualProbability = false,
    ): array {
        $computed = [];
        $amount = $config->amountField !== null ? (float) ($payload[$config->amountField] ?? 0.0) : 0.0;
        $cost = $config->costField !== null ? (float) ($payload[$config->costField] ?? 0.0) : 0.0;
        $currentProb = $config->probabilityField !== null
            ? $this->clampProbability((int) ($payload[$config->probabilityField] ?? 0))
            : 0;

        $probability = $this->resolveProbability(
            $config,
            $stageOption,
            $checklistPct,
            $currentProb,
            $preserveManualProbability
        );

        if ($config->probabilityField !== null) {
            $computed[$config->probabilityField] = $probability;
        }
        if ($config->weightedAmountField !== null && $config->amountField !== null) {
            $computed[$config->weightedAmountField] = round($amount * ($probability / 100.0), 4);
        }
        if ($config->marginField !== null && $config->amountField !== null && $config->costField !== null) {
            $computed[$config->marginField] = round($amount - $cost, 4);
        }

        return $computed;
    }

    /**
     * Computes normalized Monthly Recurring Revenue (MRR) and Annual Recurring Revenue (ARR) equivalents.
     *
     * @return array{mrr: float, arr: float, is_recurring: bool}
     */
    public function computeRecurringMetrics(float $amount, string $billingInterval): array
    {
        $interval = strtolower(trim($billingInterval));

        return match ($interval) {
            'monthly', 'mrr' => [
                'mrr'          => round($amount, 4),
                'arr'          => round($amount * 12.0, 4),
                'is_recurring' => true,
            ],
            'quarterly' => [
                'mrr'          => round($amount / 3.0, 4),
                'arr'          => round($amount * 4.0, 4),
                'is_recurring' => true,
            ],
            'yearly', 'annual', 'arr' => [
                'mrr'          => round($amount / 12.0, 4),
                'arr'          => round($amount, 4),
                'is_recurring' => true,
            ],
            default => [
                'mrr'          => 0.0,
                'arr'          => 0.0,
                'is_recurring' => false,
            ],
        };
    }

    private function resolveProbability(
        ModuleProcessConfig $config,
        ?StageOptionMetadata $stageOption,
        ?int $checklistPct,
        int $currentProb,
        bool $preserveManual,
    ): int {
        if ($stageOption !== null && $stageOption->isTerminal()) {
            return $stageOption->isWon() ? 100 : 0;
        }
        if ($preserveManual || $config->probabilityMode === ModuleProcessConfig::MODE_MANUAL) {
            return $currentProb;
        }

        $stageProb = $stageOption?->defaultProbability;
        $chkProb = $checklistPct !== null ? $this->clampProbability($checklistPct) : null;

        $resolved = match ($config->probabilityMode) {
            ModuleProcessConfig::MODE_CHECKLIST_WEIGHTED => $chkProb ?? $stageProb ?? $currentProb,
            ModuleProcessConfig::MODE_CHECKLIST_OR_STAGE => $chkProb !== null
                ? max($chkProb, (int) ($stageProb ?? 0))
                : ($stageProb ?? $currentProb),
            default => $stageProb ?? $currentProb,
        };

        return $this->clampProbability($resolved);
    }

    private function clampProbability(int $val): int
    {
        return max(0, min(100, $val));
    }
}
