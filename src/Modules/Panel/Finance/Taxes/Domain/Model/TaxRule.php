<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain model representing a conditional tax determination rule.
 */
final class TaxRule
{
    /**
     * TaxRule constructor.
     *
     * @param int|null $id Database primary key ID
     * @param string $ruleName Descriptive rule name
     * @param int $priority Evaluation priority (lower = evaluated first)
     * @param string $customerType Condition: 'all', 'b2b', 'b2c'
     * @param string $geoZone Condition: 'domestic', 'eu_vat', 'eu_consumer', 'export_world'
     * @param string $itemType Condition: 'all', 'product', 'service', 'margin_goods'
     * @param int $targetTaxRateId Assigned tax rate ID when conditions match
     * @param bool $isActive Rule active status
     * @param TaxRate|null $targetTaxRate Optional resolved tax rate
     * @param int $owner Owner user ID
     * @param string|null $createdAt Creation timestamp
     * @param string|null $updatedAt Last update timestamp
     */
    public function __construct(
        public ?int $id,
        public string $ruleName,
        public int $priority = 10,
        public string $customerType = 'all',
        public string $geoZone = 'domestic',
        public string $itemType = 'all',
        public int $targetTaxRateId = 0,
        public bool $isActive = true,
        public ?TaxRate $targetTaxRate = null,
        public int $owner = 1,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
    }

    /**
     * Check whether this rule matches the provided context criteria.
     */
    public function matches(string $customerType, string $geoZone, string $itemType): bool
    {
        if (!$this->isActive) {
            return false;
        }

        $matchCustomer = ($this->customerType === 'all' || $this->customerType === $customerType);
        $matchGeo = ($this->geoZone === 'all' || $this->geoZone === $geoZone);
        $matchItem = ($this->itemType === 'all' || $this->itemType === $itemType);

        return $matchCustomer && $matchGeo && $matchItem;
    }

    /**
     * Convert TaxRule to associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'rule_name' => $this->ruleName,
            'priority' => $this->priority,
            'customer_type' => $this->customerType,
            'geo_zone' => $this->geoZone,
            'item_type' => $this->itemType,
            'target_tax_rate_id' => $this->targetTaxRateId,
            'target_tax_rate' => $this->targetTaxRate?->toArray(),
            'is_active' => $this->isActive,
            'owner' => $this->owner,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
