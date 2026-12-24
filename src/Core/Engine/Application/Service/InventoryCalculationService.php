<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Service for calculating inventory line items, margins, discounts, and currency totals.
 */
final class InventoryCalculationService
{
    public function __construct(
        private readonly InventoryMarginCalculator $marginCalculator = new InventoryMarginCalculator(),
        private readonly InventoryTaxBreakdownCalculator $taxCalculator = new InventoryTaxBreakdownCalculator(),
        private readonly InventoryRowMutationService $mutationService = new InventoryRowMutationService(),
        private readonly ?string $defaultCurrency = null,
        private readonly InventoryExchangeRateResolver $exchangeRateResolver = new InventoryExchangeRateResolver(),
    ) {
    }

    /**
     * Validates an array of submitted line items prior to persistence.
     *
     * @param array<int|string, mixed>            $rawItems
     * @param array<string, array<string, mixed>> $fieldRules
     */
    public function assertValidLineItems(array $rawItems, array $fieldRules = []): void
    {
        foreach ($rawItems as $item) {
            if (is_array($item)) {
                InventoryMarginCalculator::assertValidLineItem($item, $fieldRules);
            }
        }
    }

    /**
     * Calculates line item values, margins, discounts, tax breakdown and currency totals.
     *
     * @param array<int, array<string, mixed>> $rawItems
     * @param string                           $currencyCode
     * @param float                            $exchangeRate
     * @param bool                             $enableDiscounts
     * @param bool                             $enableTaxes
     * @param bool                             $enableCurrencies
     * @param array<string, float>             $currencyRates
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function calculateItemsSummary(
        array $rawItems,
        string $currencyCode,
        float $exchangeRate,
        bool $enableDiscounts = true,
        bool $enableTaxes = true,
        bool $enableCurrencies = true,
        array $currencyRates = []
    ): array {
        $baseCurrency = InventoryExchangeRateResolver::resolveConfiguredBaseCurrency($this->defaultCurrency);
        $docCurrency = $this->exchangeRateResolver->resolveDocumentCurrency(
            $currencyCode,
            $exchangeRate,
            $enableCurrencies,
            $baseCurrency
        );
        $resolvedCurrency = $docCurrency['currency'];
        $resolvedExchangeRate = $docCurrency['exchange_rate'];

        [$calculatedItems, $totals, $baseTotals, $taxBreakdown, $currencyBreakdown] = $this->calculateAllItems(
            $rawItems,
            [
                'base_currency'     => $baseCurrency,
                'resolved_currency' => $resolvedCurrency,
                'exchange_rate'     => $resolvedExchangeRate,
                'discounts'         => $enableDiscounts,
                'taxes'             => $enableTaxes,
                'currencies'        => $enableCurrencies,
                'rates'             => $currencyRates,
            ]
        );

        $summary = $this->taxCalculator->buildFinalSummary(
            $totals,
            $baseTotals,
            $currencyBreakdown,
            $taxBreakdown,
            $resolvedCurrency,
            $resolvedExchangeRate,
            $baseCurrency
        );

        return ['items' => $calculatedItems, 'summary' => $summary];
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     * @param array{
     *     base_currency: string,
     *     resolved_currency: string,
     *     exchange_rate: float,
     *     discounts: bool,
     *     taxes: bool,
     *     currencies: bool,
     *     rates: array<string, float>
     * } $opts
     * @return array{
     *     0: array<int, array<string, mixed>>,
     *     1: array<string, float>,
     *     2: array<string, float>,
     *     3: array<string, mixed>,
     *     4: array<string, mixed>
     * }
     */
    private function calculateAllItems(array $rawItems, array $opts): array
    {
        $calculatedItems = [];
        $totals = [
            'net' => 0.0, 'discount' => 0.0, 'after_discount' => 0.0,
            'purchase' => 0.0, 'tax' => 0.0, 'gross' => 0.0,
        ];
        $baseTotals = [
            'net' => 0.0, 'discount' => 0.0, 'after_discount' => 0.0,
            'purchase' => 0.0, 'tax' => 0.0, 'gross' => 0.0, 'margin' => 0.0,
        ];
        $taxBreakdown = [];
        $currencyBreakdown = [];

        foreach ($rawItems as $item) {
            $itemCurrency = $this->exchangeRateResolver->resolveItemCurrency(
                $item,
                $opts['resolved_currency'],
                $opts['currencies']
            );
            $itemExchangeRate = $this->exchangeRateResolver->resolveItemExchangeRate($item, $itemCurrency, $opts);
            $fin = $this->marginCalculator->calculateItemFinancials(
                $item,
                $itemExchangeRate,
                $opts['discounts'],
                $opts['taxes']
            );

            if ($opts['taxes']) {
                $this->taxCalculator->accumulateTaxRate(
                    $taxBreakdown,
                    $fin['tax_percent'],
                    $fin['base_net'],
                    $fin['base_tax']
                );
            }
            if ($opts['currencies']) {
                $this->taxCalculator->accumulateCurrency(
                    $currencyBreakdown,
                    $itemCurrency,
                    $itemExchangeRate,
                    $fin['price_after_discount'],
                    $fin['tax_amount'],
                    $fin['gross_amount'],
                    $fin['base_gross']
                );
            }

            $this->accumulateSummaryTotals($totals, $baseTotals, $fin);
            $calculatedItems[] = $this->mergeCalculatedItem($item, $itemCurrency, $itemExchangeRate, $fin);
        }

        return [$calculatedItems, $totals, $baseTotals, $taxBreakdown, $currencyBreakdown];
    }

    /**
     * Accumulates document totals and base-currency totals (pre-discount net, discount, post-discount net).
     *
     * @param array<string, float> $totals
     * @param array<string, float> $baseTotals
     * @param array<string, float> $fin
     */
    private function accumulateSummaryTotals(array &$totals, array &$baseTotals, array $fin): void
    {
        $totals['net'] += $fin['net_amount'];
        $totals['discount'] += $fin['discount_amount'];
        $totals['after_discount'] += $fin['price_after_discount'];
        $totals['purchase'] += $fin['total_purchase'];
        $totals['tax'] += $fin['tax_amount'];
        $totals['gross'] += $fin['gross_amount'];

        $baseTotals['net'] += round($fin['base_net'] + $fin['base_discount'], 2);
        $baseTotals['discount'] += $fin['base_discount'];
        $baseTotals['after_discount'] += $fin['base_net'];
        $baseTotals['purchase'] += $fin['base_purchase'];
        $baseTotals['tax'] += $fin['base_tax'];
        $baseTotals['gross'] += $fin['base_gross'];
        $baseTotals['margin'] += $fin['base_margin'];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, float> $fin
     * @return array<string, mixed>
     */
    private function mergeCalculatedItem(
        array $item,
        string $itemCurrency,
        float $itemExchangeRate,
        array $fin
    ): array {
        return array_merge($item, [
            'currency' => $itemCurrency,
            'exchange_rate' => $itemExchangeRate,
            'discount_mode' => (string) ($item['discount_mode'] ?? 'individual'),
            'tax_mode' => (string) ($item['tax_mode'] ?? 'individual'),
            'quantity' => $fin['quantity'],
            'unit_price' => $fin['unit_price'],
            'discount_percent' => $fin['discount_percent'],
            'discount_amount' => $fin['discount_amount'],
            'net_amount' => $fin['net_amount'],
            'price_after_discount' => $fin['price_after_discount'],
            'unit_price_after_discount' => $fin['unit_price_after_discount'],
            'purchase_cost' => $fin['purchase_cost'],
            'margin_amount' => $fin['margin_amount'],
            'margin_percent' => $fin['margin_percent'],
            'markup_percent' => $fin['markup_percent'] ?? 0.0,
            'tax_percent' => $fin['tax_percent'],
            'tax_amount' => $fin['tax_amount'],
            'gross_amount' => $fin['gross_amount'],
            'base_net_amount' => $fin['base_net'],
            'base_gross_amount' => $fin['base_gross'],
            'base_margin_amount' => $fin['base_margin'],
        ]);
    }

    /**
     * Resolves active exchange rate for selected currency.
     *
     * @param array<string, mixed>                                                        $body
     * @param string                                                                      $currencyCode
     * @param list<array{code: string, name: string, symbol: string, exchange_rate: float}> $currencies
     */
    public function resolveExchangeRate(array $body, string $currencyCode, array $currencies): float
    {
        $baseCurrency = null;
        foreach ($currencies as $curr) {
            if (!empty($curr['is_base']) && !empty($curr['code']) && is_string($curr['code'])) {
                $baseCurrency = strtoupper(trim($curr['code']));
                break;
            }
        }
        $baseCurrency ??= InventoryExchangeRateResolver::resolveConfiguredBaseCurrency($this->defaultCurrency);

        return $this->exchangeRateResolver->resolveExchangeRate($body, $currencyCode, $currencies, $baseCurrency);
    }

    /**
     * @param array<string, mixed>             $body
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<int, array<string, mixed>>
     */
    public function processRowMutations(array $body, array $rawItems): array
    {
        return $this->mutationService->processRowMutations($body, $rawItems);
    }

    /**
     * @return array<string, mixed>
     */
    public function createDefaultItemRow(int $sortOrder = 10, string $type = 'product'): array
    {
        return $this->mutationService->createDefaultItemRow($sortOrder, $type, $this->defaultCurrency);
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     * @param array<string, mixed>             $newRow
     * @return array<int, array<string, mixed>>
     */
    public function insertRowWithGroup(array $rawItems, array $newRow, string $targetGroup): array
    {
        return $this->mutationService->insertRowWithGroup($rawItems, $newRow, $targetGroup);
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<int, array<string, mixed>>
     */
    public function addNewGroupRow(array $rawItems): array
    {
        return $this->mutationService->addNewGroupRow($rawItems);
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<int, array<string, mixed>>
     */
    public function reindexSortOrders(array $rawItems): array
    {
        return $this->mutationService->reindexSortOrders($rawItems);
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     * @param array<string, float>             $currencyRates
     * @return array<int, array<string, mixed>>
     */
    public function convertItemPricesForCurrency(
        array $rawItems,
        string $previousCurrency,
        string $newCurrency,
        array $currencyRates
    ): array {
        return $this->mutationService->convertItemPricesForCurrency(
            $rawItems,
            $previousCurrency,
            $newCurrency,
            $currencyRates
        );
    }
}
