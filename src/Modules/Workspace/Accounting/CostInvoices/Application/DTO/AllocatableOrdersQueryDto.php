<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenEmpty;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated query DTO for `GET /api/v1/cost-invoices/{id}/allocatable-orders`.
 */
final readonly class AllocatableOrdersQueryDto
{
    public function __construct(
        #[Data('q')]
        #[Length(max: 120, skipOnEmpty: new WhenEmpty())]
        public ?string $query = null,
        #[Data('module')]
        #[In(['all', 'orders', 'purchase_orders'], skipOnEmpty: new WhenEmpty())]
        public ?string $targetModule = 'all',
        #[Data('limit')]
        #[Integer(min: 1, max: 50, skipOnEmpty: new WhenEmpty())]
        public int|string|null $limit = 20,
    ) {
    }

    public function resolvedSearch(): string
    {
        return trim((string) ($this->query ?? ''));
    }

    /**
     * @return list<string>
     */
    public function resolvedModules(): array
    {
        $mod = strtolower(trim((string) ($this->targetModule ?? 'all')));

        return match ($mod) {
            'orders'          => ['orders'],
            'purchase_orders' => ['purchase_orders'],
            default           => ['orders', 'purchase_orders'],
        };
    }

    public function resolvedLimit(): int
    {
        $val = is_numeric($this->limit) ? (int) $this->limit : 20;

        return min(50, max(1, $val));
    }
}
