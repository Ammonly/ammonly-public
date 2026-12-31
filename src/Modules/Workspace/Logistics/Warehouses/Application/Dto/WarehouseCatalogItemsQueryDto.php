<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenEmpty;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated query DTO for `GET /api/v1/logistics/warehouses/{id}/stock-items` and Warehouse 360° HTMX table.
 */
final readonly class WarehouseCatalogItemsQueryDto
{
    public const int DEFAULT_PER_PAGE = 25;

    public function __construct(
        #[Data('include_subwarehouses')]
        #[In([0, 1, '0', '1'], skipOnEmpty: new WhenEmpty())]
        public int|string|null $includeSubwarehouses = 0,
        #[Data('item_type')]
        #[In(['all', 'product', 'service', 'digital'], skipOnEmpty: new WhenEmpty())]
        public ?string $itemType = 'all',
        #[Data('search')]
        #[Length(max: 120, skipOnEmpty: new WhenEmpty())]
        public ?string $search = null,
        #[Data('sort_by')]
        #[In(['stock_quantity', 'accepted_net', 'reserved_net', 'item_name'], skipOnEmpty: new WhenEmpty())]
        public ?string $sortBy = 'stock_quantity',
        #[Data('sort_dir')]
        #[In(['ASC', 'DESC', 'asc', 'desc'], skipOnEmpty: new WhenEmpty())]
        public ?string $sortDir = 'DESC',
        #[Data('page')]
        #[Integer(min: 1, max: 10_000, skipOnEmpty: new WhenEmpty())]
        public int|string|null $page = 1,
        #[Data('per_page')]
        #[Integer(min: 1, max: 100, skipOnEmpty: new WhenEmpty())]
        public int|string|null $perPage = self::DEFAULT_PER_PAGE,
    ) {
    }

    public function resolvedIncludeSubwarehouses(): bool
    {
        return (int) ($this->includeSubwarehouses ?? 0) === 1;
    }

    public function resolvedItemType(): string
    {
        $norm = strtolower(trim((string) ($this->itemType ?? 'all')));

        return in_array($norm, ['product', 'service', 'digital'], true) ? $norm : 'all';
    }

    public function resolvedSearch(): string
    {
        return mb_substr(trim((string) ($this->search ?? '')), 0, 120);
    }

    public function resolvedSortBy(): string
    {
        $norm = strtolower(trim((string) ($this->sortBy ?? 'stock_quantity')));

        return in_array($norm, ['stock_quantity', 'accepted_net', 'reserved_net', 'item_name'], true)
            ? $norm
            : 'stock_quantity';
    }

    public function resolvedSortDir(): string
    {
        return strtoupper(trim((string) ($this->sortDir ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';
    }

    public function resolvedPage(): int
    {
        $val = is_numeric($this->page) ? (int) $this->page : 1;

        return max(1, min(10_000, $val));
    }

    public function resolvedPerPage(): int
    {
        $val = is_numeric($this->perPage) ? (int) $this->perPage : self::DEFAULT_PER_PAGE;

        return max(1, min(100, $val));
    }
}
