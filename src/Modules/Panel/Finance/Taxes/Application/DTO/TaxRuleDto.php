<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for creating or updating a TaxRule with Yii3 validation rules.
 */
final readonly class TaxRuleDto
{
    public function __construct(
        public ?int $id = null,
        #[Required(message: 'Rule name is required.')]
        #[Length(min: 1, max: 128)]
        public string $ruleName = '',
        #[Integer(min: 0, max: 10000)]
        public int $priority = 10,
        #[Length(min: 1, max: 64)]
        public string $customerType = 'all',
        #[Length(min: 1, max: 64)]
        public string $geoZone = 'domestic',
        #[Length(min: 1, max: 64)]
        public string $itemType = 'all',
        #[Integer(min: 1, lessThanMinMessage: 'Target tax rate is required.')]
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
        $rawId = $id ?? ($data['id'] ?? null);
        $resolvedId = ($rawId !== null && $rawId !== '' && (int) $rawId > 0) ? (int) $rawId : null;

        return new self(
            id: $resolvedId,
            ruleName: trim((string) ($data['rule_name'] ?? ($data['ruleName'] ?? ''))),
            priority: (int) ($data['priority'] ?? 10),
            customerType: trim((string) ($data['customer_type'] ?? ($data['customerType'] ?? 'all'))) ?: 'all',
            geoZone: trim((string) ($data['geo_zone'] ?? ($data['geoZone'] ?? 'domestic'))) ?: 'domestic',
            itemType: trim((string) ($data['item_type'] ?? ($data['itemType'] ?? 'all'))) ?: 'all',
            targetTaxRateId: (int) ($data['target_tax_rate_id'] ?? ($data['targetTaxRateId'] ?? 0)),
            isActive: isset($data['is_active']) ? (bool) $data['is_active'] : true,
        );
    }
}
