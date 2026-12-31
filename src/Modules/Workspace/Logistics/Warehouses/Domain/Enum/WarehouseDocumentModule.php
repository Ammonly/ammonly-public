<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical registry of the seven quantitative warehouse document modules and their stock sign.
 */
enum WarehouseDocumentModule: string
{
    case GoodsReceipts = 'goods_receipts';
    case GoodsIssues = 'goods_issues';
    case InternalReceipts = 'internal_receipts';
    case InternalIssues = 'internal_issues';
    case WarehouseReturns = 'warehouse_returns';
    case WarehouseTransfersOut = 'warehouse_transfers_out';
    case WarehouseTransfersIn = 'warehouse_transfers_in';

    public function direction(): int
    {
        return match ($this) {
            self::GoodsReceipts,
            self::InternalReceipts,
            self::WarehouseReturns,
            self::WarehouseTransfersIn => 1,
            self::GoodsIssues,
            self::InternalIssues,
            self::WarehouseTransfersOut => -1,
        };
    }

    public function shortCode(): string
    {
        return match ($this) {
            self::GoodsReceipts => 'PZ',
            self::GoodsIssues => 'WZ',
            self::InternalReceipts => 'PW',
            self::InternalIssues => 'RW',
            self::WarehouseReturns => 'ZW',
            self::WarehouseTransfersOut => 'MW',
            self::WarehouseTransfersIn => 'MP',
        };
    }

    public function moduleId(): int
    {
        return match ($this) {
            self::GoodsReceipts => 151,
            self::GoodsIssues => 152,
            self::InternalReceipts => 153,
            self::InternalIssues => 154,
            self::WarehouseReturns => 155,
            self::WarehouseTransfersOut => 156,
            self::WarehouseTransfersIn => 157,
        };
    }

    public static function isQuantitativeDocument(string $moduleName): bool
    {
        return self::tryFrom(strtolower(trim($moduleName))) !== null;
    }

    /** @return list<string> */
    public static function allModuleNames(): array
    {
        return array_map(static fn(self $case): string => $case->value, self::cases());
    }
}
