<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Tax\Application\DTO\CmsTaxCalculationRequestDto;
use App\Modules\Cms\Ecommerce\Tax\Application\DTO\CmsTaxCalculationResultDto;
use App\Modules\Cms\Ecommerce\Tax\Infrastructure\Repository\SqlCmsTaxRateRepository;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Modules\Panel\Finance\Taxes\Domain\Service\TaxEngine;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingMethod;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxCalculationMode;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxStatus;
use PDO;

/**
 * Domain service determining applicable tax rates, reverse-charge eligibility, EU OSS destination VAT, and totals
 * via `#88 taxes` (`TaxDeterminationMatrix` + `TaxEngine`) and `s_core_settings_records`.
 *
 * @package App\Modules\Cms\Ecommerce\Tax\Application\Service
 */
final readonly class CmsTaxDeterminationService
{
    private const string NOTE_REVERSE_CHARGE = 'Reverse charge';
    private const string NOTE_EXPORT = 'Export of goods (0% VAT)';

    private SqlCmsTaxRateRepository $taxRateRepository;
    private TaxEngine $taxEngine;

    public function __construct(
        private ViesVatValidator $viesValidator = new ViesVatValidator(),
        ?PDO $pdo = null,
        private bool $euOssEnabled = false,
        ?SqlCmsTaxRateRepository $taxRateRepository = null,
        ?TaxEngine $taxEngine = null
    ) {
        $this->taxRateRepository = $taxRateRepository ?? new SqlCmsTaxRateRepository($pdo);
        $this->taxEngine = $taxEngine ?? new TaxEngine();
    }

    public function lastViesConsultationNumber(): ?string
    {
        return $this->viesValidator->lastConsultationNumber();
    }

    public static function resolveStandardEuVatRate(string $countryCode, ?PDO $pdo = null): float
    {
        return (new SqlCmsTaxRateRepository($pdo))->resolveStandardEuVatRate($countryCode);
    }

    public function resolveSellerOriginCountry(): string
    {
        return $this->taxRateRepository->resolveSellerOriginCountry();
    }

    /**
     * Determines tax rates and calculates summary for given cart items and buyer location.
     *
     * @param bool $verifiedExportEligibility Server-only customs export eligibility flag (never client-supplied).
     */
    public function calculate(
        CmsTaxCalculationRequestDto $request,
        bool $verifiedExportEligibility = false
    ): CmsTaxCalculationResultDto {
        $country = strtoupper(trim($request->countryCode));
        $originCountry = $this->taxRateRepository->resolveSellerOriginCountry();
        $defaultDomesticRate = $this->taxRateRepository->resolveDefaultDomesticRate();
        $defaultCalcMode = $this->taxRateRepository->resolveDefaultCalculationMode();
        $status = $this->determineTaxStatus(
            $request->customerType,
            $country,
            $originCountry,
            trim($request->vatId),
            $verifiedExportEligibility
        );
        $isZeroRate = $status['isReverseCharge'] || $status['isExport'];
        $ossRate = (!$isZeroRate && $request->customerType !== 'b2b')
            ? $this->resolveEuOssRate($country, $originCountry)
            : null;
        $ossCountry = $ossRate !== null ? $country : null;
        $geoZone = $this->resolveGeoZone($status, $ossRate);
        $legalNote = $status['legalNote'] ?? ($ossRate !== null ? sprintf('EU OSS VAT (%s)', $country) : null);

        $itemsNet = 0.0;
        $itemsTax = 0.0;
        $itemsGross = 0.0;
        $baskets = [];

        foreach ($request->items as $rawItem) {
            $item = $this->calculateItem($rawItem, [
                'isZeroRate'   => $isZeroRate,
                'defaultRate'  => $defaultDomesticRate,
                'defaultMode'  => $defaultCalcMode,
                'ossRate'      => $ossRate,
                'ossCountry'   => $ossCountry,
                'customerType' => $request->customerType,
                'geoZone'      => $geoZone,
            ]);
            $itemsNet += $item['net'];
            $itemsTax += $item['tax'];
            $itemsGross += $item['gross'];
            $this->accumulateBasket($baskets, $item, $legalNote);
        }

        $shipRate = $isZeroRate ? 0.0 : ($ossRate ?? $defaultDomesticRate);
        $shipping = $this->calculateShipping(
            max(0.0, $request->shippingCostGross),
            $shipRate,
            $isZeroRate,
            $defaultDomesticRate
        );
        if ($shipping['gross'] > 0.0) {
            $this->accumulateBasket($baskets, [
                'net'   => $shipping['net'],
                'tax'   => $shipping['tax'],
                'gross' => $shipping['gross'],
                'rate'  => $shipRate > 0.0 ? $shipRate : 0.0,
            ], $legalNote);
        }

        return new CmsTaxCalculationResultDto(
            subtotalNet: round($itemsNet, 2),
            totalTax: round($itemsTax + $shipping['tax'], 2),
            totalGross: round($itemsGross + $shipping['gross'], 2),
            shippingNet: $shipping['net'],
            shippingTax: $shipping['tax'],
            shippingGross: $shipping['gross'],
            isReverseCharge: $status['isReverseCharge'],
            isExport: $status['isExport'],
            legalExemptionNote: $legalNote,
            taxBreakdown: array_values($baskets),
            shippingRatePercent: max(0.0, $shipRate)
        );
    }

    /**
     * @return array{isReverseCharge: bool, isExport: bool, legalNote: ?string}
     */
    private function determineTaxStatus(
        string $customerType,
        string $country,
        string $originCountry,
        string $vatId,
        bool $verifiedExportEligibility
    ): array {
        if ($customerType === 'b2b'
            && $this->viesValidator->isEligibleForReverseCharge($vatId, $country, $originCountry)
        ) {
            return ['isReverseCharge' => true, 'isExport' => false, 'legalNote' => self::NOTE_REVERSE_CHARGE];
        }
        if (
            $verifiedExportEligibility
            && preg_match('/^[A-Z]{2}$/', $country) === 1
            && !$this->viesValidator->isEuCountry($country)
            && $country !== $originCountry
        ) {
            return ['isReverseCharge' => false, 'isExport' => true, 'legalNote' => self::NOTE_EXPORT];
        }
        return ['isReverseCharge' => false, 'isExport' => false, 'legalNote' => null];
    }

    /** @param array{isReverseCharge: bool, isExport: bool, legalNote: ?string} $status */
    private function resolveGeoZone(array $status, ?float $ossRate): string
    {
        if ($status['isExport']) {
            return 'export_world';
        }
        if ($status['isReverseCharge']) {
            return 'eu_vat';
        }

        return $ossRate !== null ? 'eu_consumer' : 'domestic';
    }

    /**
     * @param array<string, mixed> $rawItem
     * @param array{
     *     isZeroRate: bool,
     *     defaultRate: float,
     *     defaultMode: TaxCalculationMode,
     *     ossRate: ?float,
     *     ossCountry: ?string,
     *     customerType: string,
     *     geoZone: string
     * } $ctx
     * @return array{net: float, tax: float, gross: float, rate: float}
     */
    private function calculateItem(array $rawItem, array $ctx): array
    {
        $qty = max(1.0, (float) ($rawItem['quantity'] ?? 1));
        $itemType = in_array($rawItem['item_type'] ?? '', ['product', 'service', 'margin_goods'], true)
            ? (string) $rawItem['item_type']
            : 'all';
        $matrixRate = $this->taxRateRepository->determineTaxRateForContext(
            $ctx['customerType'],
            $ctx['geoZone'],
            $itemType
        );
        $baseRate = array_key_exists('tax_rate', $rawItem) && $rawItem['tax_rate'] !== null
            ? max(0.0, (float) $rawItem['tax_rate'])
            : ($matrixRate->ratePercent ?? $ctx['defaultRate']);
        $calcMode = $this->resolveItemCalculationMode($rawItem, $matrixRate, $ctx['defaultMode']);
        $hasNet = isset($rawItem['unit_price_net'])
            && is_numeric($rawItem['unit_price_net'])
            && (float) $rawItem['unit_price_net'] > 0.0;
        $useExclusive = $hasNet && $calcMode === TaxCalculationMode::EXCLUSIVE;
        $unitPrice = $useExclusive
            ? max(0.0, (float) $rawItem['unit_price_net'])
            : max(0.0, (float) ($rawItem['unit_price_gross'] ?? $rawItem['price'] ?? 0.0));
        $discount = $this->resolveLineDiscount($rawItem, $unitPrice, $qty);

        $crossBorderTargetRate = $this->resolveCrossBorderItemRate($rawItem, $baseRate, $ctx);
        if ($crossBorderTargetRate !== null) {
            return $this->calculateCrossBorderLine(
                $unitPrice,
                $qty,
                $discount,
                $baseRate,
                $useExclusive,
                $crossBorderTargetRate
            );
        }

        $lineMode = $useExclusive ? TaxCalculationMode::EXCLUSIVE : TaxCalculationMode::INCLUSIVE;
        $lineRes = $this->taxEngine->calculateLineItem(
            unitPrice: $unitPrice,
            quantity: $qty,
            discountAmount: $discount,
            taxRate: $this->buildStandardTaxRate($baseRate, $lineMode),
            roundingMethod: RoundingMethod::HALF_UP
        );

        return [
            'net'   => $lineRes->netAmount,
            'tax'   => $lineRes->taxAmount,
            'gross' => $lineRes->grossAmount,
            'rate'  => $baseRate > 0.0 ? $baseRate : 0.0,
        ];
    }

    /**
     * @return array{net: float, tax: float, gross: float, rate: float}
     */
    private function calculateCrossBorderLine(
        float $unitPrice,
        float $qty,
        float $discount,
        float $baseRate,
        bool $useExclusive,
        float $targetRate
    ): array {
        $baseMode = $useExclusive ? TaxCalculationMode::EXCLUSIVE : TaxCalculationMode::INCLUSIVE;
        $baseLine = $this->taxEngine->calculateLineItem(
            unitPrice: $unitPrice,
            quantity: $qty,
            discountAmount: $discount,
            taxRate: $this->buildStandardTaxRate($baseRate, $baseMode),
            roundingMethod: RoundingMethod::HALF_UP
        );
        if ($targetRate <= 0.0) {
            return ['net' => $baseLine->netAmount, 'tax' => 0.0, 'gross' => $baseLine->netAmount, 'rate' => 0.0];
        }
        $targetLine = $this->taxEngine->calculateLineItem(
            unitPrice: $baseLine->netAmount,
            quantity: 1.0,
            discountAmount: 0.0,
            taxRate: $this->buildStandardTaxRate($targetRate, TaxCalculationMode::EXCLUSIVE),
            roundingMethod: RoundingMethod::HALF_UP
        );

        return [
            'net'   => $targetLine->netAmount,
            'tax'   => $targetLine->taxAmount,
            'gross' => $targetLine->grossAmount,
            'rate'  => $targetRate,
        ];
    }

    /** @param array<string, mixed> $rawItem */
    private function resolveItemCalculationMode(
        array $rawItem,
        ?TaxRate $matrixRate,
        TaxCalculationMode $defaultMode
    ): TaxCalculationMode {
        $explicit = isset($rawItem['calculation_mode']) && is_string($rawItem['calculation_mode'])
            ? TaxCalculationMode::tryFrom(strtolower(trim($rawItem['calculation_mode'])))
            : null;

        return $explicit ?? $matrixRate->calculationMode ?? $defaultMode;
    }

    /** @param array<string, mixed> $rawItem */
    private function resolveLineDiscount(array $rawItem, float $unitPrice, float $qty): float
    {
        $rawBase = round($unitPrice * $qty, 2);
        $discAmt = max(0.0, (float) ($rawItem['discount_amount'] ?? 0.0));
        $discPct = min(100.0, max(0.0, (float) ($rawItem['discount_percent'] ?? 0.0)));
        if ($discAmt <= 0.0 && $discPct > 0.0) {
            $discAmt = round($rawBase * ($discPct / 100.0), 2);
        }

        return min($rawBase, $discAmt);
    }

    private function buildStandardTaxRate(float $ratePercent, TaxCalculationMode $mode): TaxRate
    {
        $cleanRate = max(0.0, round($ratePercent, 2));

        return new TaxRate(
            id: null,
            taxCode: sprintf('VAT_%.2f', $cleanRate),
            taxName: sprintf('VAT %.2f%%', $cleanRate),
            ratePercent: $cleanRate,
            calculationMode: $mode,
            taxStatus: $cleanRate > 0.0 ? TaxStatus::STANDARD : TaxStatus::ZERO_RATED
        );
    }

    /**
     * @param array<int|string, array{
     *     rate_percent: float,
     *     net_amount: float,
     *     tax_amount: float,
     *     gross_amount: float,
     *     legal_note: ?string
     * }> $baskets
     * @param array{net: float, tax: float, gross: float, rate: float} $item
     */
    private function accumulateBasket(array &$baskets, array $item, ?string $legalNote): void
    {
        $rateKey = sprintf('%.2f', $item['rate']);
        if (!isset($baskets[$rateKey])) {
            $baskets[$rateKey] = [
                'rate_percent' => $item['rate'],
                'net_amount'   => 0.0,
                'tax_amount'   => 0.0,
                'gross_amount' => 0.0,
                'legal_note'   => $legalNote,
            ];
        }
        $baskets[$rateKey]['net_amount'] = round($baskets[$rateKey]['net_amount'] + $item['net'], 2);
        $baskets[$rateKey]['tax_amount'] = round($baskets[$rateKey]['tax_amount'] + $item['tax'], 2);
        $baskets[$rateKey]['gross_amount'] = round($baskets[$rateKey]['gross_amount'] + $item['gross'], 2);
    }

    /** @return array{net: float, tax: float, gross: float} */
    private function calculateShipping(
        float $shippingGross,
        float $rate,
        bool $isZeroRate = false,
        float $defaultDomesticRate = 0.0
    ): array {
        if ($isZeroRate && $shippingGross > 0.0) {
            $divisor = $defaultDomesticRate > 0.0 ? (1.0 + ($defaultDomesticRate / 100.0)) : 1.0;
            $net = round($shippingGross / $divisor, 2);
            return ['net' => $net, 'tax' => 0.0, 'gross' => $net];
        }
        if ($rate > 0.0 && $shippingGross > 0.0) {
            $net = round($shippingGross / (1.0 + ($rate / 100.0)), 2);
            return ['net' => $net, 'tax' => round($shippingGross - $net, 2), 'gross' => $shippingGross];
        }
        return ['net' => $shippingGross, 'tax' => 0.0, 'gross' => $shippingGross];
    }

    /**
     * @param array<string, mixed> $rawItem
     * @param array{isZeroRate: bool, defaultRate: float, ossRate: ?float, ossCountry: ?string} $ctx
     */
    private function resolveCrossBorderItemRate(array $rawItem, float $baseRate, array $ctx): ?float
    {
        if ($ctx['isZeroRate']) {
            return 0.0;
        }
        if ($ctx['ossCountry'] === null || $ctx['ossRate'] === null) {
            return null;
        }
        $itemClass = $this->taxRateRepository->resolveItemTaxClass($rawItem, $baseRate, $ctx['defaultRate']);

        return $this->taxRateRepository->resolveEuOssRateForClass($ctx['ossCountry'], $itemClass) ?? $ctx['ossRate'];
    }

    private function resolveEuOssRate(string $country, string $originCountry): ?float
    {
        if (!$this->euOssEnabled || $country === $originCountry || !$this->viesValidator->isEuCountry($country)) {
            return null;
        }

        return $this->taxRateRepository->resolveEuOssRate($country);
    }
}
