<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Architectural debugging verbosity levels per application tier.
 *
 * Defines the progression from production silence (OFF) to full SQL profiling and stack traces (DEBUG).
 *
 * @package App\Modules\Panel\Server\Debugging\Domain\Model
 */
enum TierDebugLevel: string
{
    case OFF = 'off';
    case ERROR = 'error';
    case WARNING = 'warning';
    case INFO = 'info';
    case DEBUG = 'debug';

    /**
     * Resolves numeric rank of verbosity.
     *
     * @return int Integer weight from 0 (OFF) to 4 (DEBUG).
     */
    public function weight(): int
    {
        return match ($this) {
            self::OFF => 0,
            self::ERROR => 1,
            self::WARNING => 2,
            self::INFO => 3,
            self::DEBUG => 4,
        };
    }

    /**
     * Human-readable label in English.
     *
     * @return string Descriptive label.
     */
    public function label(): string
    {
        return match ($this) {
            self::OFF => 'Off (Production Silence)',
            self::ERROR => 'Error Only (Exceptions & Fatal)',
            self::WARNING => 'Warning (Notices & Warnings)',
            self::INFO => 'Info (Operational Events)',
            self::DEBUG => 'Debug (Full Traces & SQL Profiling)',
        };
    }

    /**
     * UI Badge style class.
     *
     * @return string CSS class for badge rendering.
     */
    public function badgeClass(): string
    {
        return match ($this) {
            self::OFF => 'bg-secondary text-white',
            self::ERROR => 'bg-danger text-white',
            self::WARNING => 'bg-warning text-dark',
            self::INFO => 'bg-info text-white',
            self::DEBUG => 'bg-purple text-white',
        };
    }

    /**
     * Indicates whether stack traces and technical details may be rendered to clients.
     *
     * @return bool True only in full debug mode.
     */
    public function allowsClientDebugInfo(): bool
    {
        return $this === self::DEBUG;
    }

    /**
     * Safely parses string into enum with fallback to OFF.
     *
     * @param string|null $value Raw value.
     * @return self Parsed enum.
     */
    public static function fromString(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::OFF;
        }

        return self::tryFrom(strtolower(trim($value))) ?? self::OFF;
    }
}
