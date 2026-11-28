<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Tax\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object for creating or updating a TaxRule.
 */
final readonly class TaxRuleDto
{
    /**
     * TaxRuleDto constructor.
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
    ) {
    }

    /**
     * Create DTO from raw array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?int $id = null): self
    {
        return new self(
            id: $id ?? (isset($data['id']) ? (int) $data['id'] : null),
            ruleName: trim((string) ($data['rule_name'] ?? '')),
            priority: (int) ($data['priority'] ?? 10),
            customerType: (string) ($data['customer_type'] ?? 'all'),
            geoZone: (string) ($data['geo_zone'] ?? 'domestic'),
            itemType: (string) ($data['item_type'] ?? 'all'),
            targetTaxRateId: (int) ($data['target_tax_rate_id'] ?? 0),
            isActive: isset($data['is_active']) ? (bool) $data['is_active'] : true,
        );
    }
}
