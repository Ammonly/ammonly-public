<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxCalculationMode;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxRateClass;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxStatus;

/**
 * Domain Aggregate Root representing a tax rate configuration.
 */
final class TaxRate
{
    /**
     * TaxRate constructor.
     *
     * @param int|null $id Database primary key ID
     * @param string $taxCode Unique identifying code (e.g. VAT_23)
     * @param string $taxName Descriptive name of the tax rate
     * @param float $ratePercent Numerical tax rate percentage
     * @param TaxCalculationMode $calculationMode Calculation algorithm mode
     * @param TaxStatus $taxStatus Legal accounting tax status
     * @param string|null $legalExemptionNote Statutory legal exemption note
     * @param string|null $fiscalCode Fiscal code for e-invoices (JPK/KSeF/OSS)
     * @param bool $isDefault Flag indicating if this is default rate for new products
     * @param bool $isActive Flag indicating if rate is currently available for selection
     * @param int $owner User ID of the owner
     * @param string|null $createdAt Timestamp of creation
     * @param string|null $updatedAt Timestamp of last update
     */
    public function __construct(
        public ?int $id,
        public string $taxCode,
        public string $taxName,
        public float $ratePercent,
        public TaxCalculationMode $calculationMode,
        public TaxStatus $taxStatus,
        public ?string $legalExemptionNote = null,
        public ?string $fiscalCode = null,
        public bool $isDefault = false,
        public bool $isActive = true,
        public int $owner = 1,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        public TaxRateClass $taxClass = TaxRateClass::STANDARD,
        public ?string $countryCode = null,
    ) {
    }

    /**
     * Convert TaxRate aggregate to associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tax_code' => $this->taxCode,
            'tax_name' => $this->taxName,
            'rate_percent' => $this->ratePercent,
            'calculation_mode' => $this->calculationMode->value,
            'tax_status' => $this->taxStatus->value,
            'legal_exemption_note' => $this->legalExemptionNote,
            'fiscal_code' => $this->fiscalCode,
            'is_default' => $this->isDefault,
            'is_active' => $this->isActive,
            'owner' => $this->owner,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'tax_class' => $this->taxClass->value,
            'country_code' => $this->countryCode,
        ];
    }
}
