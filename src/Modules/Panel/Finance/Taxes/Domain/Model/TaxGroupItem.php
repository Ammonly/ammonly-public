<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain entity representing an individual tax rate component within a Tax Group.
 */
final readonly class TaxGroupItem
{
    /**
     * TaxGroupItem constructor.
     *
     * @param int|null $id Database primary key
     * @param int $taxGroupId Associated tax group ID
     * @param int $taxRateId Target tax rate ID
     * @param int $sequenceOrder Order of calculation
     * @param bool $isCompound True if calculated on base + preceding taxes
     * @param TaxRate|null $taxRate Optional resolved TaxRate model
     */
    public function __construct(
        public ?int $id,
        public int $taxGroupId,
        public int $taxRateId,
        public int $sequenceOrder = 1,
        public bool $isCompound = false,
        public ?TaxRate $taxRate = null,
    ) {
    }

    /**
     * Convert to array representation.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tax_group_id' => $this->taxGroupId,
            'tax_rate_id' => $this->taxRateId,
            'sequence_order' => $this->sequenceOrder,
            'is_compound' => $this->isCompound,
            'tax_rate' => $this->taxRate?->toArray(),
        ];
    }
}
