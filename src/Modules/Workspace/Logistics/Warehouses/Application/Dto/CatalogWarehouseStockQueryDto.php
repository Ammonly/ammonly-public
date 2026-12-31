<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenEmpty;
use Yiisoft\Validator\Rule\Integer;

/**
 * Validated query DTO for `GET /api/v1/logistics/catalog/{itemType}/{id}/warehouse-stock`.
 */
final readonly class CatalogWarehouseStockQueryDto
{
    public const int DEFAULT_LEDGER_LIMIT = 25;

    public function __construct(
        #[Data('ledger_limit')]
        #[Integer(min: 1, max: 100, skipOnEmpty: new WhenEmpty())]
        public int|string|null $ledgerLimit = self::DEFAULT_LEDGER_LIMIT,
    ) {
    }

    public function resolvedLedgerLimit(): int
    {
        $val = is_numeric($this->ledgerLimit) ? (int) $this->ledgerLimit : self::DEFAULT_LEDGER_LIMIT;

        return max(1, min(100, $val));
    }
}
