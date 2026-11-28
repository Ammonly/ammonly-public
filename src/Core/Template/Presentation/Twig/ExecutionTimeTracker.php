<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Stringable;

/**
 * Execution Time Tracker for dynamic Twig template generation speed measurement.
 *
 * Implements Stringable so when evaluated inside Twig templates (e.g. {{ execution_time_ms|default(0) }}),
 * it calculates the exact elapsed server response time in milliseconds.
 *
 * @package App\Core\Template\Presentation\Twig
 */
final readonly class ExecutionTimeTracker implements Stringable
{
    private float $startTime;

    /**
     * Initializes tracker with optional start timestamp in seconds with microsecond precision.
     *
     * @param float|null $startTime Optional start timestamp. Defaults to REQUEST_TIME_FLOAT or microtime.
     */
    public function __construct(?float $startTime = null)
    {
        $this->startTime = $startTime
            ?? (isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime(true));
    }

    /**
     * Calculates elapsed time in milliseconds.
     *
     * @return int Elapsed time in milliseconds (minimum 1 ms).
     */
    public function getElapsedMs(): int
    {
        $elapsed = (microtime(true) - $this->startTime) * 1000.0;
        return max(1, (int) round($elapsed));
    }

    /**
     * Returns string representation for Twig string interpolation.
     *
     * @return string
     */
    public function __toString(): string
    {
        return (string) $this->getElapsedMs();
    }
}
