<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Service for rendering visual percentage progress bars (0-100%) during installation.
 */
final class InstallationProgressReporter
{
    private const int BAR_WIDTH = 20;

    /**
     * Renders a standardized percentage progress string.
     *
     * @param int $currentStep Current 0-based step index.
     * @param int $totalSteps Total number of steps.
     * @param string $message Step description message.
     * @return string Formatted progress bar string with percentage.
     */
    public static function format(int $currentStep, int $totalSteps, string $message): string
    {
        $percentage = $totalSteps > 0
            ? (int) min(100, max(0, round(($currentStep / $totalSteps) * 100)))
            : 100;

        $filled = (int) round(($percentage / 100) * self::BAR_WIDTH);
        $empty = self::BAR_WIDTH - $filled;

        $bar = str_repeat('=', $filled) . str_repeat('-', $empty);

        return sprintf("[%s] %3d%% | [%d/%d] %s", $bar, $percentage, $currentStep, $totalSteps, $message);
    }
}
