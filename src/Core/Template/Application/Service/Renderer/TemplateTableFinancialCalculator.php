<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Calculates net, tax, and gross totals from record data or line item rows.
 *
 * Provides defensive resolution across multiple CRM schema variants (quotes, invoices, orders).
 */
final readonly class TemplateTableFinancialCalculator
{
    /**
     * Calculates net, tax, and gross totals from record dictionary or item rows.
     *
     * @param array<string, mixed>|null $record       Optional parent record.
     * @param array<int, mixed>         $rawItems     Raw item rows.
     * @param bool                      $taxesEnabled Whether taxes are applicable.
     * @return array{0: float, 1: float, 2: float} Array containing [net, vat, gross]
     */
    public function calculateTotals(?array $record, array $rawItems, bool $taxesEnabled): array
    {
        $net = null;
        $vat = null;
        $gross = null;

        if ($record !== null) {
            $net = $this->resolveNumericField($record, ['amount_net', 'total_net', 'net_amount']);
            $vat = $this->resolveNumericField($record, ['amount_vat', 'total_vat', 'tax_amount']);
            $gross = $this->resolveNumericField($record, ['amount_gross', 'total_gross', 'gross_amount']);
        }

        if ($net === null || $gross === null) {
            [$sumNet, $sumVat, $sumGross] = $this->aggregateItemRows($rawItems);
            $net = $net ?? $sumNet;
            $vat = $vat ?? $sumVat;
            $gross = $gross ?? ($taxesEnabled ? $sumGross : $net);
        }

        return [$net, $vat ?? 0.0, $gross];
    }

    /**
     * Aggregates financial totals by iterating through raw item rows.
     *
     * @param array<int, mixed> $rawItems Line item rows.
     * @return array{0: float, 1: float, 2: float} Array containing [net, vat, gross]
     */
    private function aggregateItemRows(array $rawItems): array
    {
        $sumNet = 0.0;
        $sumVat = 0.0;
        $sumGross = 0.0;

        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemNet = (float)($item['net_amount'] ?? ($item['amount_net'] ?? ($item['total_net'] ?? 0.0)));
            if ($itemNet === 0.0 && (isset($item['unit_price']) || isset($item['price_after_discount']))) {
                $qty = (float)($item['quantity'] ?? ($item['qty'] ?? 1.0));
                $price = (float)($item['price_after_discount'] ?? ($item['unit_price'] ?? 0.0));
                $itemNet = $qty * $price;
            }
            $itemVat = (float)($item['tax_amount'] ?? ($item['amount_vat'] ?? 0.0));
            $itemGross = (float)($item['gross_amount'] ?? ($item['amount_gross'] ?? ($itemNet + $itemVat)));

            $sumNet += $itemNet;
            $sumVat += $itemVat;
            $sumGross += $itemGross;
        }

        return [$sumNet, $sumVat, $sumGross];
    }

    /**
     * Resolves first existing numeric field from a list of candidate keys.
     *
     * @param array<string, mixed> $data Record map.
     * @param array<int, string>   $keys Candidate key names.
     */
    private function resolveNumericField(array $data, array $keys): ?float
    {
        foreach ($keys as $k) {
            if (isset($data[$k]) && is_numeric($data[$k])) {
                return (float)$data[$k];
            }
        }
        return null;
    }
}
