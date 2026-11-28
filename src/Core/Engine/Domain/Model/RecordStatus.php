<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Record Lifecycle & Special Access Status Specification.
 *
 * Maps legacy RecordStatus aliases onto canonical `SpecialAccess` lifecycle values:
 * - 0: Hidden / Blocked (accessible only to superusers or authorized hidden-record viewers).
 * - 1: Available (standard active record governed by module ACL, ownership, and sharing rules).
 * - 2: Archived (soft-archived record; never bypasses private record ownership/sharing ACLs).
 * - 3: Deleted (soft-deleted record; never bypasses private record ownership/sharing ACLs).
 *
 * @package App\Core\Engine\Domain\Model
 */
final class RecordStatus
{
    /** @var int Standard legacy default alias mapped to Hidden/None (0). */
    public const int NONE = SpecialAccess::NONE;

    /** @var int Active/available record status (1). */
    public const int ALL_READ = SpecialAccess::AVAILABLE;

    /** @var int Archived lifecycle status alias (2); never grants public write bypass. */
    public const int ALL_WRITE = SpecialAccess::ARCHIVED;

    /** @var int Deleted lifecycle status alias (3); never grants public delete bypass. */
    public const int ALL_DELETE = SpecialAccess::DELETED;

    /** @var int Hidden / blocked lifecycle status (0). */
    public const int HIDDEN = SpecialAccess::HIDDEN;

    /**
     * Checks if the given status code is a valid special access status.
     *
     * @param int $status Status code to validate.
     * @return bool True if valid status.
     */
    public static function isValid(int $status): bool
    {
        return SpecialAccess::isValid($status);
    }

    /**
     * Returns the human-readable English label for the special access status.
     *
     * @param int $status Status integer code.
     * @return string Label descriptor.
     */
    public static function getLabel(int $status): string
    {
        return SpecialAccess::getLabel($status);
    }

    /**
     * Returns the Bootstrap icon class representing the special access status.
     *
     * @param int $status Status integer code.
     * @return string Bootstrap icon CSS class.
     */
    public static function getIcon(int $status): string
    {
        return SpecialAccess::getIcon($status);
    }

    /**
     * Returns the Bootstrap badge theme color name.
     *
     * @param int $status Status integer code.
     * @return string Bootstrap color class prefix.
     */
    public static function getBadgeColor(int $status): string
    {
        return SpecialAccess::getBadgeColor($status);
    }

    /**
     * Returns the complete list of valid special access status codes.
     *
     * @return list<int> List of status codes.
     */
    public static function all(): array
    {
        return SpecialAccess::all();
    }
}
