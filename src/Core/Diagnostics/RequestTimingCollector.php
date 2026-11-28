<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Diagnostics;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;

/**
 * Collects per-request execution phase timings and SQL query counters for W3C Server-Timing headers.
 *
 * Emits strictly numeric durations and query counts without exposing SQL text, parameters, or file paths.
 */
final class RequestTimingCollector implements ResettableCacheInterface, RequestMemoryResettableInterface
{
    private static ?self $activeCollector = null;

    private float $bootstrapMs = 0.0;
    private int $sqlCount = 0;
    private float $sqlTotalMs = 0.0;
    private float $sqlMaxMs = 0.0;
    private int $subRequestCount = 0;
    private float $subRequestTotalMs = 0.0;
    private float $twigMs = 0.0;
    private float $totalMs = 0.0;

    /**
     * Activates the given collector for the current request lifecycle.
     */
    public static function activate(self $collector): void
    {
        self::$activeCollector = $collector;
    }

    /**
     * Deactivates the active collector at the end of a request.
     */
    public static function deactivate(): void
    {
        self::$activeCollector = null;
    }

    /**
     * Returns the currently active request collector, if diagnostics are enabled.
     */
    public static function current(): ?self
    {
        return self::$activeCollector;
    }

    /**
     * {@inheritdoc}
     */
    public static function resetMemoryState(): void
    {
        self::$activeCollector = null;
    }

    /**
     * {@inheritdoc}
     */
    public function resetRequestMemory(): void
    {
        $this->bootstrapMs = 0.0;
        $this->sqlCount = 0;
        $this->sqlTotalMs = 0.0;
        $this->sqlMaxMs = 0.0;
        $this->subRequestCount = 0;
        $this->subRequestTotalMs = 0.0;
        $this->twigMs = 0.0;
        $this->totalMs = 0.0;
    }

    /**
     * Records container/bootstrap initialization duration in milliseconds.
     */
    public function recordBootstrapMs(float $durationMs): void
    {
        $this->bootstrapMs = max(0.0, $durationMs);
    }

    /**
     * Records a single prepared SQL statement execution duration in milliseconds.
     */
    public function recordSqlQuery(float $durationMs): void
    {
        $clamped = max(0.0, $durationMs);
        $this->sqlCount++;
        $this->sqlTotalMs += $clamped;
        if ($clamped > $this->sqlMaxMs) {
            $this->sqlMaxMs = $clamped;
        }
    }

    /**
     * Records an in-process API sub-request duration in milliseconds.
     */
    public function recordSubRequest(float $durationMs): void
    {
        $this->subRequestCount++;
        $this->subRequestTotalMs += max(0.0, $durationMs);
    }

    /**
     * Accumulates Twig template rendering duration in milliseconds.
     */
    public function recordTwigMs(float $durationMs): void
    {
        $this->twigMs += max(0.0, $durationMs);
    }

    /**
     * Records total HTTP middleware + handler execution duration in milliseconds.
     */
    public function recordTotalMs(float $durationMs): void
    {
        $this->totalMs = max(0.0, $durationMs);
    }

    /**
     * Returns a structured numeric snapshot of collected request timings.
     *
     * @return array{
     *     bootstrap_ms: float,
     *     sql_count: int,
     *     sql_total_ms: float,
     *     sql_max_ms: float,
     *     subreq_count: int,
     *     subreq_total_ms: float,
     *     twig_ms: float,
     *     app_ms: float,
     *     total_ms: float
     * }
     */
    public function snapshot(): array
    {
        $appMs = max(0.0, $this->totalMs - $this->sqlTotalMs - $this->twigMs);

        return [
            'bootstrap_ms'    => round($this->bootstrapMs, 2),
            'sql_count'       => $this->sqlCount,
            'sql_total_ms'    => round($this->sqlTotalMs, 2),
            'sql_max_ms'      => round($this->sqlMaxMs, 2),
            'subreq_count'    => $this->subRequestCount,
            'subreq_total_ms' => round($this->subRequestTotalMs, 2),
            'twig_ms'         => round($this->twigMs, 2),
            'app_ms'          => round($appMs, 2),
            'total_ms'        => round($this->totalMs, 2),
        ];
    }

    /**
     * Formats collected metrics as an RFC-compliant W3C Server-Timing header value.
     */
    public function formatServerTimingHeader(): string
    {
        $snap = $this->snapshot();
        $dbDesc = sprintf('q=%d;max=%s', $snap['sql_count'], $this->fmt($snap['sql_max_ms']));
        $subDesc = sprintf('c=%d', $snap['subreq_count']);

        $parts = [
            sprintf('bootstrap;dur=%s', $this->fmt($snap['bootstrap_ms'])),
            sprintf('db;dur=%s;desc="%s"', $this->fmt($snap['sql_total_ms']), $dbDesc),
            sprintf('subreq;dur=%s;desc="%s"', $this->fmt($snap['subreq_total_ms']), $subDesc),
            sprintf('twig;dur=%s', $this->fmt($snap['twig_ms'])),
            sprintf('app;dur=%s', $this->fmt($snap['app_ms'])),
            sprintf('total;dur=%s', $this->fmt($snap['total_ms'])),
        ];

        return implode(', ', $parts);
    }

    private function fmt(float $value): string
    {
        return number_format(max(0.0, $value), 2, '.', '');
    }
}
