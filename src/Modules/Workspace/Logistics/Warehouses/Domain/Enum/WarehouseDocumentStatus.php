<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Unified warehouse document workflow states and stock-posting weights.
 *
 * Custom intermediate statuses added by administrators carry weight 0 (no stock mutation).
 * Both `reserved` (reversible) and `accepted` (irreversible) carry effective stock weight 1.
 */
enum WarehouseDocumentStatus: string
{
    case Draft = 'draft';
    case Verification = 'verification';
    case PendingApproval = 'pending_approval';
    case Reserved = 'reserved';
    case Accepted = 'accepted';
    case Cancelled = 'cancelled';

    public static function stockWeight(string $status): int
    {
        $norm = strtolower(trim($status));

        return ($norm === self::Reserved->value || $norm === self::Accepted->value) ? 1 : 0;
    }

    public static function acceptedWeight(string $status): int
    {
        return strtolower(trim($status)) === self::Accepted->value ? 1 : 0;
    }

    public static function reservedWeight(string $status): int
    {
        return strtolower(trim($status)) === self::Reserved->value ? 1 : 0;
    }

    public static function blocksDeletionOrArchive(string $status): bool
    {
        return self::stockWeight($status) === 1;
    }

    public static function isTransitionAllowed(string $fromStatus, string $toStatus): bool
    {
        $from = strtolower(trim($fromStatus));
        $to = strtolower(trim($toStatus));
        if ($from === '' || $from === $to) {
            return true;
        }
        if ($from === self::Cancelled->value || $to === '') {
            return false;
        }

        return $from !== self::Accepted->value || $to === self::Cancelled->value;
    }
}
