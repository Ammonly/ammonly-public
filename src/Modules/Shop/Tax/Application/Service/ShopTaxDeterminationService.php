<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Tax\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Tax\Application\DTO\ShopTaxCalculationRequestDto;
use App\Modules\Shop\Tax\Application\DTO\ShopTaxCalculationResultDto;
use App\Modules\Shop\Tax\Infrastructure\Repository\SqlShopTaxRateRepository;
use PDO;

/**
 * Domain service determining applicable tax rates, reverse-charge eligibility, EU OSS destination VAT, and totals
 * from `#88 taxes` (`s_mod_tax_rates_records` / `s_mod_tax_rules_records`) and `s_core_settings_records`.
 *
 * @package App\Modules\Shop\Tax\Application\Service
 */
final readonly class ShopTaxDeterminationService
{
    private const string NOTE_REVERSE_CHARGE = 'Reverse charge';
    private const string NOTE_EXPORT = 'Export of goods (0% VAT)';

    private SqlShopTaxRateRepository $taxRateRepository;

    public function __construct(
        private ViesVatValidator $viesValidator = new ViesVatValidator(),
        ?PDO $pdo = null,
        private bool $euOssEnabled = false,
        ?SqlShopTaxRateRepository $taxRateRepository = null
    ) {
        $this->taxRateRepository = $taxRateRepository ?? new SqlShopTaxRateRepository($pdo);
    }

    public function lastViesConsultationNumber(): ?string
    {
        return $this->viesValidator->lastConsultationNumber();
    }

    public static function resolveStandardEuVatRate(string $countryCode, ?PDO $pdo = null): float
    {
        return (new SqlShopTaxRateRepository($pdo))->resolveStandardEuVatRate($countryCode);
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
        ShopTaxCalculationRequestDto $request,
        bool $verifiedExportEligibility = false
    ): ShopTaxCalculationResultDto {
        $country = strtoupper(trim($request->countryCode));
        $originCountry = $this->taxRateRepository->resolveSellerOriginCountry();
        $defaultDomesticRate = $this->taxRateRepository->resolveDefaultDomesticRate();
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
        $legalNote = $status['legalNote'] ?? ($ossRate !== null ? sprintf('EU OSS VAT (%s)', $country) : null);

        $itemsNet = 0.0;
        $itemsTax = 0.0;
        $itemsGross = 0.0;
        $baskets = [];

        foreach ($request->items as $rawItem) {
            $item = $this->calculateItem($rawItem, $isZeroRate, $defaultDomesticRate, $ossRate);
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

        return new ShopTaxCalculationResultDto(
            subtotalNet: round($itemsNet, 2),
            totalTax: round($itemsTax + $shipping['tax'], 2),
            totalGross: round($itemsGross + $shipping['gross'], 2),
            shippingNet: $shipping['net'],
            shippingTax: $shipping['tax'],
            shippingGross: $shipping['gross'],
            isReverseCharge: $status['isReverseCharge'],
            isExport: $status['isExport'],
            legalExemptionNote: $legalNote,
            taxBreakdown: array_values($baskets)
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

    /**
     * @param array<string, mixed> $rawItem
     * @return array{net: float, tax: float, gross: float, rate: float}
     */
    private function calculateItem(
        array $rawItem,
        bool $isZeroRate,
        float $defaultDomesticRate,
        ?float $ossRate = null
    ): array {
        $qty = max(1, (int) ($rawItem['quantity'] ?? 1));
        $unitGross = max(0.0, (float) ($rawItem['unit_price_gross'] ?? $rawItem['price'] ?? 0.0));
        $baseRate = array_key_exists('tax_rate', $rawItem) && $rawItem['tax_rate'] !== null
            ? max(0.0, (float) $rawItem['tax_rate'])
            : $defaultDomesticRate;

        if ($isZeroRate) {
            $divisor = $baseRate > 0.0 ? (1.0 + ($baseRate / 100.0)) : 1.0;
            $net = round(($unitGross * $qty) / $divisor, 2);
            return ['net' => $net, 'tax' => 0.0, 'gross' => $net, 'rate' => 0.0];
        }

        if ($ossRate !== null && $baseRate > 0.0) {
            $net = round(($unitGross * $qty) / (1.0 + ($baseRate / 100.0)), 2);
            $gross = round($net * (1.0 + ($ossRate / 100.0)), 2);
            return ['net' => $net, 'tax' => round($gross - $net, 2), 'gross' => $gross, 'rate' => $ossRate];
        }

        $effectiveRate = $baseRate;
        $gross = round($unitGross * $qty, 2);
        $net = $effectiveRate > 0.0 ? round($gross / (1.0 + ($effectiveRate / 100.0)), 2) : $gross;

        return [
            'net'   => $net,
            'tax'   => round($gross - $net, 2),
            'gross' => $gross,
            'rate'  => $effectiveRate > 0.0 ? $effectiveRate : 0.0,
        ];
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

    private function resolveEuOssRate(string $country, string $originCountry): ?float
    {
        if (!$this->euOssEnabled || $country === $originCountry || !$this->viesValidator->isEuCountry($country)) {
            return null;
        }

        return $this->taxRateRepository->resolveEuOssRate($country);
    }
}
