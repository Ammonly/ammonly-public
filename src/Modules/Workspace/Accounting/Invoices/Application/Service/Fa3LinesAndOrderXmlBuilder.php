<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\Fa3TaxCodeNormalizer;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMDocument;
use DOMElement;

/**
 * Serializes FA(3) `line_item` invoice rows and `advance_order_line` (`*Z`) advance order nodes.
 */
final readonly class Fa3LinesAndOrderXmlBuilder
{
    private const string STATUTORY_PLN = 'PLN';

    public function __construct(
        private Fa3PartyAndFooterXmlBuilder $domHelper,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed>       $invoice
     */
    public function appendLineItems(
        DOMDocument $dom,
        DOMElement $fa,
        string $ns,
        array $lines,
        array $invoice,
        string $currency,
    ): void {
        $margin = MarginProcedure::tryFrom((string) ($invoice['margin_procedure'] ?? 'none')) ?? MarginProcedure::None;
        $invoiceRate = $this->resolveForeignExchangeRate($currency, $invoice);

        foreach ($lines as $idx => $line) {
            $row = $this->domHelper->addChild($dom, $fa, $ns, 'line_item');
            $this->domHelper->addText($dom, $row, $ns, 'line_number', (string) ($idx + 1));
            $this->appendOptionalLineIdentifiers($dom, $row, $ns, $line, false);

            $itemName = mb_substr((string) ($line['item_name'] ?? 'Item'), 0, 512, 'UTF-8');
            $this->domHelper->addText($dom, $row, $ns, 'line_name', $itemName);
            $this->appendOptionalClassificationCodes($dom, $row, $ns, $line, false);

            $this->domHelper->addText($dom, $row, $ns, 'line_unit', (string) ($line['unit'] ?? 'pcs'));
            $this->domHelper->addText($dom, $row, $ns, 'line_quantity', (string) ($line['quantity'] ?? '1.0000'));

            $isLineMargin = !empty($line['is_margin_line'])
                || ($margin->isMarginActive() && empty($line['oss_vat_rate']));
            $this->appendLinePricing($dom, $row, $ns, $line, $isLineMargin);
            $this->appendLineTaxAndFlags($dom, $row, $ns, $line, $isLineMargin, $invoiceRate);
        }
    }

    /**
     * Serializes `advance_order` and `advance_order_line` using statutory FA(3) `*Z` element tags (`#586`).
     *
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $fallbackLines
     */
    public function appendAdvanceOrderNode(
        DOMDocument $dom,
        DOMElement $fa,
        string $ns,
        array $invoice,
        array $fallbackLines,
        InvoiceTaxSummaryResult $summary,
    ): void {
        $rawOrderLines = $invoice['advance_order_lines']
            ?? $this->domHelper->decodeBag($invoice['advance_order_snapshot_json'] ?? []);
        $orderLines = is_array($rawOrderLines) && $rawOrderLines !== [] ? $rawOrderLines : $fallbackLines;
        if ($orderLines === []) {
            return;
        }

        $ordNode = $this->domHelper->addChild($dom, $fa, $ns, 'advance_order');
        $total = (string) (
            $invoice['order_gross_total'] ?? $invoice['advance_order_total'] ?? $summary->grandTotalGross
        );
        $this->domHelper->addText($dom, $ordNode, $ns, 'advance_order_total', $total);

        foreach ($orderLines as $idx => $line) {
            if (!is_array($line)) {
                continue;
            }
            $row = $this->domHelper->addChild($dom, $ordNode, $ns, 'advance_order_line');
            $this->domHelper->addText($dom, $row, $ns, 'advance_line_number', (string) ($idx + 1));
            $this->appendOptionalLineIdentifiers($dom, $row, $ns, $line, true);

            $name = mb_substr((string) ($line['item_name'] ?? $line['name'] ?? 'Order Item'), 0, 512, 'UTF-8');
            $this->domHelper->addText($dom, $row, $ns, 'adv_line_name', $name);
            $this->appendOptionalClassificationCodes($dom, $row, $ns, $line, true);

            $this->domHelper->addText($dom, $row, $ns, 'adv_line_unit', (string) ($line['unit'] ?? 'pcs'));
            $this->domHelper->addText($dom, $row, $ns, 'adv_line_quantity', (string) ($line['quantity'] ?? '1.0000'));

            $unitNet = $line['unit_price'] ?? $line['unit_price_net'] ?? '';
            if ((string) $unitNet !== '') {
                $this->domHelper->addText($dom, $row, $ns, 'adv_line_unit_net', (string) $unitNet);
            }
            if (isset($line['net_amount']) && (string) $line['net_amount'] !== '') {
                $this->domHelper->addText($dom, $row, $ns, 'adv_line_net_value', (string) $line['net_amount']);
            }
            if (isset($line['tax_amount']) && (string) $line['tax_amount'] !== '') {
                $this->domHelper->addText($dom, $row, $ns, 'adv_line_vat_value', (string) $line['tax_amount']);
            }

            $this->appendAdvanceLineTaxAndFlags($dom, $row, $ns, $line);
        }
    }

    /** @param array<string, mixed> $line */
    private function appendOptionalLineIdentifiers(
        DOMDocument $dom,
        DOMElement $row,
        string $ns,
        array $line,
        bool $isAdvanceOrder,
    ): void {
        if (!empty($line['unique_line_uuid'])) {
            $key = $isAdvanceOrder ? 'adv_line_uuid' : 'line_uuid';
            $this->domHelper->addText($dom, $row, $ns, $key, mb_substr((string) $line['unique_line_uuid'], 0, 50));
        }
        if (!$isAdvanceOrder && !empty($line['supply_date_p6a'])) {
            $this->domHelper->addText($dom, $row, $ns, 'line_supply_date', (string) $line['supply_date_p6a']);
        }
    }

    /** @param array<string, mixed> $line */
    private function appendOptionalClassificationCodes(
        DOMDocument $dom,
        DOMElement $row,
        string $ns,
        array $line,
        bool $isAdvanceOrder,
    ): void {
        $pairs = $isAdvanceOrder
            ? [
                'sku' => 'adv_line_sku',
                'gtin_ean' => 'adv_line_gtin',
                'pkwiu' => 'adv_line_pkwiu',
                'cn_code' => 'adv_line_cn',
                'pkob' => 'adv_line_pkob',
            ]
            : [
                'sku' => 'line_sku',
                'gtin_ean' => 'line_gtin',
                'pkwiu' => 'line_pkwiu',
                'cn_code' => 'line_cn',
                'pkob' => 'line_pkob',
            ];

        foreach ($pairs as $field => $nodeKey) {
            if (!empty($line[$field])) {
                $maxLen = $field === 'gtin_ean' ? 20 : 50;
                $val = mb_substr(trim((string) $line[$field]), 0, $maxLen, 'UTF-8');
                $this->domHelper->addText($dom, $row, $ns, $nodeKey, $val);
            }
        }
    }

    /** @param array<string, mixed> $line */
    private function appendLinePricing(
        DOMDocument $dom,
        DOMElement $row,
        string $ns,
        array $line,
        bool $isLineMargin,
    ): void {
        $basis = CalculationBasis::tryFrom((string) ($line['calculation_basis'] ?? 'net')) ?? CalculationBasis::Net;
        $useGross = $isLineMargin || $basis === CalculationBasis::Gross;

        if ($useGross) {
            $unitGross = (string) ($line['unit_price_gross'] ?? '0.00');
            $this->domHelper->addText($dom, $row, $ns, 'line_unit_gross', $unitGross);
        } else {
            $this->domHelper->addText($dom, $row, $ns, 'line_unit_net', (string) ($line['unit_price'] ?? '0.00'));
        }

        if (isset($line['discount_amount']) && (string) $line['discount_amount'] !== '') {
            $disc = BigDecimal::of((string) $line['discount_amount']);
            if ($disc->isGreaterThan(BigDecimal::zero())) {
                $discStr = $disc->toScale(2, RoundingMode::HalfUp)->__toString();
                $this->domHelper->addText($dom, $row, $ns, 'line_discount', $discStr);
            }
        }

        if ($useGross) {
            $this->domHelper->addText($dom, $row, $ns, 'line_gross_value', (string) ($line['gross_amount'] ?? '0.00'));
        } else {
            $this->domHelper->addText($dom, $row, $ns, 'line_net_value', (string) ($line['net_amount'] ?? '0.00'));
        }
    }

    /** @param array<string, mixed> $line */
    private function appendLineTaxAndFlags(
        DOMDocument $dom,
        DOMElement $row,
        string $ns,
        array $line,
        bool $isLineMargin,
        ?string $invoiceExchangeRate,
    ): void {
        if (!$isLineMargin) {
            if (!empty($line['oss_vat_rate'])) {
                $oss = BigDecimal::of((string) $line['oss_vat_rate'])->toScale(2, RoundingMode::HalfUp)->__toString();
                $this->domHelper->addText($dom, $row, $ns, 'line_oss_rate', $oss);
            } else {
                $rawTaxCode = (string) ($line['einvoice_rate_code'] ?? $line['tax_code'] ?? '');
                $fa3Rate = Fa3TaxCodeNormalizer::toFa3RateCode($rawTaxCode);
                $this->domHelper->addText($dom, $row, $ns, 'line_vat_code', $fa3Rate);
            }
        }
        if (!empty($line['is_mpp_annex15'])) {
            $this->domHelper->addText($dom, $row, $ns, 'line_mpp_annex15', '1');
        }
        if (
            !empty($line['excise_amount'])
            && BigDecimal::of((string) $line['excise_amount'])->isGreaterThan(BigDecimal::zero())
        ) {
            $excise = BigDecimal::of((string) $line['excise_amount'])->toScale(2, RoundingMode::HalfUp)->__toString();
            $this->domHelper->addText($dom, $row, $ns, 'line_excise', $excise);
        }
        if (!empty($line['gtu_code'])) {
            $this->domHelper->addText($dom, $row, $ns, 'line_gtu', (string) $line['gtu_code']);
        }
        if (!empty($line['procedure_code'])) {
            $this->domHelper->addText($dom, $row, $ns, 'line_procedure', (string) $line['procedure_code']);
        }
        $lineRate = !empty($line['line_exchange_rate'])
            ? BigDecimal::of((string) $line['line_exchange_rate'])->toScale(6, RoundingMode::HalfUp)->__toString()
            : $invoiceExchangeRate;
        if ($lineRate !== null) {
            $this->domHelper->addText($dom, $row, $ns, 'line_exchange_rate', $lineRate);
        }
        if (!empty($line['is_before_correction'])) {
            $this->domHelper->addText($dom, $row, $ns, 'line_before_correction', '1');
        }
    }

    /** @param array<string, mixed> $line */
    private function appendAdvanceLineTaxAndFlags(DOMDocument $dom, DOMElement $row, string $ns, array $line): void
    {
        if (!empty($line['oss_vat_rate'])) {
            $oss = BigDecimal::of((string) $line['oss_vat_rate'])->toScale(2, RoundingMode::HalfUp)->__toString();
            $this->domHelper->addText($dom, $row, $ns, 'adv_line_oss_rate', $oss);
        } elseif (empty($line['is_margin_line'])) {
            $rawCode = (string) ($line['einvoice_rate_code'] ?? $line['tax_code'] ?? '');
            $fa3Rate = Fa3TaxCodeNormalizer::toFa3RateCode($rawCode);
            $this->domHelper->addText($dom, $row, $ns, 'adv_line_vat_code', $fa3Rate);
        }
        if (!empty($line['is_mpp_annex15'])) {
            $this->domHelper->addText($dom, $row, $ns, 'adv_line_mpp_annex15', '1');
        }
        if (!empty($line['gtu_code'])) {
            $this->domHelper->addText($dom, $row, $ns, 'adv_line_gtu', (string) $line['gtu_code']);
        }
        if (!empty($line['procedure_code'])) {
            $this->domHelper->addText($dom, $row, $ns, 'adv_line_procedure', (string) $line['procedure_code']);
        }
        if (
            !empty($line['excise_amount'])
            && BigDecimal::of((string) $line['excise_amount'])->isGreaterThan(BigDecimal::zero())
        ) {
            $excise = BigDecimal::of((string) $line['excise_amount'])->toScale(2, RoundingMode::HalfUp)->__toString();
            $this->domHelper->addText($dom, $row, $ns, 'adv_line_excise', $excise);
        }
        if (!empty($line['is_before_correction'])) {
            $this->domHelper->addText($dom, $row, $ns, 'adv_line_before_correction', '1');
        }
    }

    /** @param array<string, mixed> $invoice */
    private function resolveForeignExchangeRate(string $currency, array $invoice): ?string
    {
        if ($currency === self::STATUTORY_PLN || empty($invoice['exchange_rate'])) {
            return null;
        }
        $rate = BigDecimal::of((string) $invoice['exchange_rate']);

        return $rate->isGreaterThan(BigDecimal::zero())
            ? $rate->toScale(6, RoundingMode::HalfUp)->__toString()
            : null;
    }
}
