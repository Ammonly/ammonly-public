<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for creating or updating a TaxRate with Yii3 validation rules.
 */
final readonly class TaxRateDto
{
    /**
     * TaxRateDto constructor.
     */
    public function __construct(
        public ?int $id = null,
        #[Required(message: 'Tax code is required.')]
        #[Length(min: 1, max: 32)]
        public string $taxCode = '',
        #[Required(message: 'Tax name is required.')]
        #[Length(min: 1, max: 128)]
        public string $taxName = '',
        #[Required(message: 'Rate percent is required.')]
        #[Number(min: 0, max: 100, lessThanMinMessage: 'Rate percent must be at least 0.')]
        public float $ratePercent = 0.0,
        #[In(['exclusive', 'inclusive', 'margin', 'wht'])]
        public string $calculationMode = 'exclusive',
        #[In(['standard', 'zero_rated', 'exempt', 'reverse_charge', 'out_of_scope'])]
        public string $taxStatus = 'standard',
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $legalExemptionNote = null,
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $fiscalCode = null,
        public bool $isDefault = false,
        public bool $isActive = true,
        #[In(['standard', 'reduced', 'super_reduced', 'parking', 'zero', 'exempt'])]
        public string $taxClass = 'standard',
        #[Length(max: 2, skipOnEmpty: true)]
        public ?string $countryCode = null,
    ) {
    }

    /**
     * Create DTO from raw array (e.g. from JSON body or POST form data).
     *
     * @param array<string, mixed> $data Key-value input payload.
     * @param int|null $id Optional record ID.
     * @return self Hydrated DTO instance.
     */
    public static function fromArray(array $data, ?int $id = null): self
    {
        $rawId = $id ?? ($data['id'] ?? null);
        $resolvedId = ($rawId !== null && $rawId !== '' && (int) $rawId > 0) ? (int) $rawId : null;

        $rawCountry = strtoupper(trim((string) ($data['country_code'] ?? ($data['countryCode'] ?? ''))));
        $rawClass = strtolower(trim((string) ($data['tax_class'] ?? ($data['taxClass'] ?? 'standard'))));

        return new self(
            id: $resolvedId,
            taxCode: trim((string) ($data['tax_code'] ?? ($data['taxCode'] ?? ''))),
            taxName: trim((string) ($data['tax_name'] ?? ($data['taxName'] ?? ''))),
            ratePercent: (float) ($data['rate_percent'] ?? ($data['ratePercent'] ?? 0.0)),
            calculationMode: (string) ($data['calculation_mode'] ?? ($data['calculationMode'] ?? 'exclusive')),
            taxStatus: (string) ($data['tax_status'] ?? ($data['taxStatus'] ?? 'standard')),
            legalExemptionNote: !empty($data['legal_exemption_note'])
                ? trim((string) $data['legal_exemption_note']) : null,
            fiscalCode: !empty($data['fiscal_code']) ? trim((string) $data['fiscal_code']) : null,
            isDefault: !empty($data['is_default']),
            isActive: isset($data['is_active']) ? (bool) $data['is_active'] : true,
            taxClass: $rawClass !== '' ? $rawClass : 'standard',
            countryCode: $rawCountry !== '' ? $rawCountry : null,
        );
    }
}
