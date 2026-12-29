<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\Fa3TaxCodeNormalizer;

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
        public bool $isMarginLine = false,
        public ?string $pkwiu = null,
        public ?string $gtuCode = null,
        public ?string $sku = null,
        public ?string $cnCode = null,
        public ?string $pkob = null,
        public ?string $gtinEan = null,
        public ?string $procedureCode = null,
        public ?string $ossVatRate = null,
        public ?string $supplyDateP6a = null,
        public ?string $exciseAmount = null,
        public ?string $lineUuid = null,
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
        $explicitCode = trim((string) ($row['einvoice_rate_code'] ?? $row['ksef_rate_code'] ?? ''));
        $rawTaxCode = $explicitCode !== '' ? $explicitCode : trim((string) ($row['tax_code'] ?? ''));
        if ($rawTaxCode === '') {
            $rawTaxCode = rtrim(rtrim($rawTaxPercent, '0'), '.');
        }
        $normalizedCode = $rawTaxCode !== '' ? Fa3TaxCodeNormalizer::normalizeIfKnown($rawTaxCode) : '0 KR';
        $hasExplicitGross = array_key_exists('unit_price_gross', $row)
            && $row['unit_price_gross'] !== null
            && $row['unit_price_gross'] !== '';
        $priceKey = $basis === CalculationBasis::Gross && $hasExplicitGross ? 'unit_price_gross' : 'unit_price';
        $ossRate = self::nonEmptyString($row['oss_vat_rate'] ?? null);

        return new self(
            itemName: (string) ($row['item_name'] ?? ''),
            quantity: (string) ($row['quantity'] ?? '1'),
            unitPrice: (string) ($row[$priceKey] ?? '0.00'),
            taxCode: $normalizedCode,
            taxPercent: $ossRate ?? $rawTaxPercent,
            basis: $basis,
            discountPercent: (string) ($row['discount_percent'] ?? '0.00'),
            purchaseCost: (string) ($row['purchase_cost'] ?? $row['unit_purchase_cost'] ?? '0.00'),
            unit: (string) ($row['unit'] ?? 'pcs'),
            isBeforeCorrection: ((int) ($row['is_before_correction'] ?? 0)) === 1,
            isMppAnnex15: ((int) ($row['is_mpp_annex15'] ?? 0)) === 1,
            isMarginLine: ((int) ($row['is_margin_line'] ?? 0)) === 1,
            pkwiu: self::nonEmptyString($row['pkwiu'] ?? null),
            gtuCode: self::nonEmptyString($row['gtu_code'] ?? null),
            sku: self::nonEmptyString($row['sku'] ?? null),
            cnCode: self::nonEmptyString($row['cn_code'] ?? null),
            pkob: self::nonEmptyString($row['pkob'] ?? null),
            gtinEan: self::nonEmptyString($row['gtin_ean'] ?? null),
            procedureCode: self::nonEmptyString($row['procedure_code'] ?? null),
            ossVatRate: $ossRate,
            supplyDateP6a: self::nonEmptyString($row['supply_date_p6a'] ?? null),
            exciseAmount: self::nonEmptyString($row['excise_amount'] ?? null),
            lineUuid: self::nonEmptyString($row['line_uuid'] ?? $row['unique_line_uuid'] ?? null),
        );
    }

    public static function generateLineUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function nonEmptyString(mixed $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $trimmed = trim((string) $val);

        return $trimmed !== '' ? $trimmed : null;
    }
}
