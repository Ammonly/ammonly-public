<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Special Access Status Specification.
 *
 * Defines manual access levels and lifecycle states across all CRUD modules:
 * - 0: Hidden (Restricted strictly to superusers).
 * - 1: Available / Visible (Default grid view tab).
 * - 2: Archived (Archived record tab; restricted to owner/co-owners/superusers).
 * - 3: Deleted (Soft-deleted trash tab; restricted to owner/co-owners/superusers).
 *
 * Modification of special access on a record is strictly restricted to superusers.
 *
 * @package App\Core\Engine\Domain\Model
 */
final class SpecialAccess
{
    /** @var int Hidden record state (restricted strictly to superusers). */
    public const int HIDDEN = 0;

    /** @var int Available / Visible record state (default view tab). */
    public const int AVAILABLE = 1;

    /** @var int Visible alias for AVAILABLE. */
    public const int VISIBLE = 1;

    /** @var int Archived record state (archive tab - owner/co-owners/superusers only). */
    public const int ARCHIVED = 2;

    /** @var int Deleted record state (soft-deleted trash tab - owner/co-owners/superusers only). */
    public const int DELETED = 3;

    /** @var int Constant alias for default/none access (0). */
    public const int NONE = 0;

    /**
     * Checks if the given code is a valid special access status.
     *
     * @param int $status Status code to validate.
     * @return bool True if valid special access code.
     *
     * @phpstan-pure
     */
    public static function isValid(int $status): bool
    {
        return in_array($status, [
            self::HIDDEN,
            self::AVAILABLE,
            self::ARCHIVED,
            self::DELETED,
        ], true);
    }

    /**
     * Returns human-readable label descriptor.
     *
     * @param int $status Status integer code.
     * @return string Label descriptor.
     *
     * @phpstan-pure
     */
    public static function getLabel(int $status): string
    {
        return match ($status) {
            self::HIDDEN    => 'Hidden',
            self::AVAILABLE => 'Visible',
            self::ARCHIVED  => 'Archived',
            self::DELETED   => 'Deleted',
            default         => 'Unknown',
        };
    }

    /**
     * Returns Bootstrap icon class.
     *
     * @param int $status Status integer code.
     * @return string Bootstrap icon CSS class.
     *
     * @phpstan-pure
     */
    public static function getIcon(int $status): string
    {
        return match ($status) {
            self::HIDDEN    => 'bi bi-eye-slash',
            self::AVAILABLE => 'bi bi-check-circle',
            self::ARCHIVED  => 'bi bi-archive',
            self::DELETED   => 'bi bi-trash',
            default         => 'bi bi-question-circle',
        };
    }

    /**
     * Returns Bootstrap badge theme color name.
     *
     * @param int $status Status integer code.
     * @return string Bootstrap color class prefix.
     *
     * @phpstan-pure
     */
    public static function getBadgeColor(int $status): string
    {
        return match ($status) {
            self::HIDDEN    => 'dark',
            self::AVAILABLE => 'success',
            self::ARCHIVED  => 'warning',
            self::DELETED   => 'danger',
            default         => 'secondary',
        };
    }

    /**
     * Returns all valid special access status codes.
     *
     * @return list<int> List of status codes.
     *
     * @phpstan-pure
     */
    public static function all(): array
    {
        return [
            self::HIDDEN,
            self::AVAILABLE,
            self::ARCHIVED,
            self::DELETED,
        ];
    }
}
