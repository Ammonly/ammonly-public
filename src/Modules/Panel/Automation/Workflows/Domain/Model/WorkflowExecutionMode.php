<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical execution mode of a Workflow record.
 *
 * - `Disabled`: Workflow is inactive and ignores both automatic triggers and standard manual runs.
 * - `Manual`: Workflow is enabled exclusively for on-demand manual execution while preserving `trigger_type`.
 * - `Automatic`: Workflow executes automatically on configured triggers/schedules and allows manual runs.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Model
 */
enum WorkflowExecutionMode: string
{
    case Disabled = 'disabled';
    case Manual = 'manual';
    case Automatic = 'automatic';

    /**
     * Resolves an execution mode safely from raw database row columns.
     */
    public static function fromRowValues(
        mixed $rawMode,
        mixed $status = 'active',
        mixed $isActive = null,
        mixed $specialAccess = 1
    ): self {
        if (((int) $specialAccess) !== 1) {
            return self::Disabled;
        }

        $active = $isActive !== null
            ? (bool) $isActive && ((string) $status) === 'active'
            : ((string) $status) === 'active';

        if (!$active) {
            return self::Disabled;
        }

        $normalized = strtolower(trim((string) ($rawMode ?? '')));
        return match ($normalized) {
            self::Manual->value   => self::Manual,
            self::Disabled->value => self::Disabled,
            default               => self::Automatic,
        };
    }

    public function isRunnable(): bool
    {
        return $this !== self::Disabled;
    }

    public function isAutomatic(): bool
    {
        return $this === self::Automatic;
    }

    public function toRecordStatus(): string
    {
        return $this === self::Disabled ? 'inactive' : 'active';
    }
}
