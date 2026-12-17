<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\User\Invoices\Domain\Service\Fa3TaxCodeNormalizer;

/**
 * Immutable input specification for a single FA(3) invoice line item calculation.
 */
final readonly class InvoiceLineCalculationInput
{
    public function __construct(
        public string $itemName,
        public string $quantity,
        public string $unitPrice,
        public string $taxCode,
        public string $taxPercent,
        public CalculationBasis $basis = CalculationBasis::Net,
        public string $discountPercent = '0.00',
        public string $purchaseCost = '0.00',
        public string $unit = 'pcs',
        public bool $isBeforeCorrection = false,
        public bool $isMppAnnex15 = false,
        public ?string $pkwiu = null,
        public ?string $gtuCode = null,
        public ?string $sku = null,
    ) {
    }

    /**
     * Hydrates a calculation input from a raw inventory row array.
     *
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row, CalculationBasis $defaultBasis = CalculationBasis::Net): self
    {
        $rawBasis = (string) ($row['calculation_basis'] ?? $defaultBasis->value);
        $basis = CalculationBasis::tryFrom($rawBasis) ?? $defaultBasis;
        $rawTaxPercent = (string) ($row['tax_percent'] ?? '0.00');
        $explicitEinvoiceCode = trim((string) ($row['einvoice_rate_code'] ?? $row['ksef_rate_code'] ?? ''));
        $rawTaxCode = $explicitEinvoiceCode !== ''
            ? $explicitEinvoiceCode
            : trim((string) ($row['tax_code'] ?? ''));
        if ($rawTaxCode === '') {
            $rawTaxCode = rtrim(rtrim($rawTaxPercent, '0'), '.');
        }
        $normalizedCode = $rawTaxCode !== ''
            ? Fa3TaxCodeNormalizer::normalizeIfKnown($rawTaxCode)
            : '0 KR';
        $hasExplicitGross = array_key_exists('unit_price_gross', $row)
            && $row['unit_price_gross'] !== null
            && $row['unit_price_gross'] !== '';
        $priceKey = $basis === CalculationBasis::Gross && $hasExplicitGross
            ? 'unit_price_gross'
            : 'unit_price';

        return new self(
            itemName: (string) ($row['item_name'] ?? ''),
            quantity: (string) ($row['quantity'] ?? '1'),
            unitPrice: (string) ($row[$priceKey] ?? '0.00'),
            taxCode: $normalizedCode,
            taxPercent: $rawTaxPercent,
            basis: $basis,
            discountPercent: (string) ($row['discount_percent'] ?? '0.00'),
            purchaseCost: (string) ($row['purchase_cost'] ?? '0.00'),
            unit: (string) ($row['unit'] ?? 'pcs'),
            isBeforeCorrection: ((int) ($row['is_before_correction'] ?? 0)) === 1,
            isMppAnnex15: ((int) ($row['is_mpp_annex15'] ?? 0)) === 1,
            pkwiu: isset($row['pkwiu']) ? (string) $row['pkwiu'] : null,
            gtuCode: isset($row['gtu_code']) ? (string) $row['gtu_code'] : null,
            sku: isset($row['sku']) ? (string) $row['sku'] : null,
        );
    }
}
