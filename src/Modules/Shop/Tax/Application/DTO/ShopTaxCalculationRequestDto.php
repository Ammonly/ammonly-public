<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Tax\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for shop tax determination and recalculation requests.
 *
 * @package App\Modules\Shop\Tax\Application\DTO
 */
final class ShopTaxCalculationRequestDto
{
    #[Required(message: 'Country code is required.')]
    #[Length(exactly: 2)]
    #[Regex('/^[A-Z]{2}$/', message: 'Country code must be a valid uppercase ISO-3166-1 alpha-2 code.')]
    public string $countryCode = 'PL';

    #[Required(message: 'Customer type is required.')]
    #[In(values: ['b2c', 'b2b'], message: 'Customer type must be b2c or b2b.')]
    public string $customerType = 'b2c';

    #[Length(max: 64)]
    public string $vatId = '';

    /** @var list<array<string, mixed>> */
    #[Count(max: 200)]
    public array $items = [];

    #[Number(min: 0.0)]
    public float $shippingCostGross = 0.0;

    /**
     * @param string                     $countryCode       ISO 3166-1 alpha-2 country code.
     * @param string                     $customerType      'b2c' or 'b2b'.
     * @param string                     $vatId             Optional tax identification number.
     * @param list<array<string, mixed>> $items             Cart line items.
     * @param float                      $shippingCostGross Gross shipping cost.
     */
    public function __construct(
        string $countryCode = 'PL',
        string $customerType = 'b2c',
        string $vatId = '',
        array $items = [],
        float $shippingCostGross = 0.0
    ) {
        $this->countryCode = strtoupper(trim($countryCode !== '' ? $countryCode : 'PL'));
        $this->customerType = in_array(strtolower(trim($customerType)), ['b2b', 'b2c'], true)
            ? strtolower(trim($customerType))
            : 'b2c';
        $this->vatId = trim($vatId);
        $this->items = $items;
        $this->shippingCostGross = max(0.0, $shippingCostGross);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'country_code', 'countryCode'              => $this->countryCode,
            'customer_type', 'customerType'            => $this->customerType,
            'vat_id', 'vatId'                          => $this->vatId,
            'shipping_cost_gross', 'shippingCostGross' => $this->shippingCostGross,
            default                                    => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'country_code', 'countryCode'   => $this->countryCode = strtoupper(trim((string) $value)),
            'customer_type', 'customerType' => $this->customerType = in_array(
                strtolower(trim((string) $value)),
                ['b2b', 'b2c'],
                true
            ) ? strtolower(trim((string) $value)) : 'b2c',
            'vat_id', 'vatId'               => $this->vatId = trim((string) $value),
            'shipping_cost_gross', 'shippingCostGross' => $this->shippingCostGross = max(
                0.0,
                is_numeric($value) ? (float) $value : 0.0
            ),
            default                         => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, [
            'country_code', 'countryCode',
            'customer_type', 'customerType',
            'vat_id', 'vatId',
            'shipping_cost_gross', 'shippingCostGross',
        ], true);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawCountry = $data['countryCode'] ?? ($data['country_code'] ?? 'PL');
        $rawType = $data['customerType'] ?? ($data['customer_type'] ?? 'b2c');
        $rawVat = $data['vatId'] ?? ($data['vat_id'] ?? '');
        $rawItems = $data['items'] ?? [];
        $rawShipping = $data['shippingCostGross'] ?? ($data['shipping_cost_gross'] ?? 0.0);

        return new self(
            countryCode: (string) $rawCountry,
            customerType: (string) $rawType,
            vatId: (string) $rawVat,
            items: is_array($rawItems) ? $rawItems : [],
            shippingCostGross: is_numeric($rawShipping) ? (float) $rawShipping : 0.0
        );
    }
}
