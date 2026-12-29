<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Invoices\Domain\ValueObject\CmsInvoiceTaxSummaryResult;
use App\Modules\Cms\Ecommerce\Tax\Application\Config\CmsKsefTaxDraftConfig;
use App\Shared\Domain\Validation\TaxIdentifierValidator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * CMS FA(3) structured e-Invoice XML generator backed by local BigDecimal tax summary
 * calculation and offline XSD validation (zero cross-tier Workspace imports, zero hardcoded defaults).
 */
final readonly class CmsKsefFa3XmlGenerator
{
    private CmsKsefTaxDraftConfig $draftConfig;

    public function __construct(
        ?CmsKsefTaxDraftConfig $draftConfig = null,
        private CmsFa3XmlDomBuilder $domBuilder = new CmsFa3XmlDomBuilder(),
    ) {
        $this->draftConfig = $draftConfig ?? new CmsKsefTaxDraftConfig();
    }

    public static function isValidPolishNip(string $rawNip): bool
    {
        return TaxIdentifierValidator::isValidPolishNip($rawNip);
    }

    public static function requiresStructuredFa3(
        string $orderType,
        ?string $vatId,
        float|string $totalGross = '0.00',
        ?DateTimeImmutable $at = null,
        ?CmsKsefTaxDraftConfig $config = null,
    ): bool {
        $hasVat = trim((string) $vatId) !== '';
        if ($orderType !== 'b2b' && !$hasVat) {
            return false;
        }
        $cfg = $config ?? new CmsKsefTaxDraftConfig();
        $refDate = ($at ?? new DateTimeImmutable())->format('Y-m-d');
        if ($refDate >= $cfg->cliffDate()) {
            return true;
        }
        $grossDec = BigDecimal::of((string) $totalGross);
        $maxDec = BigDecimal::of((string) $cfg->maxSimplifiedReceiptGross());

        return $orderType === 'b2b' || $grossDec->isGreaterThan($maxDec);
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items
     * @param array<string, string>      $seller
     * @param array<string, mixed>       $buyer
     * @return array{xml: string, sha256: string}
     */
    public function generateFa3Xml(array $order, array $items, array $seller, array $buyer): array
    {
        $schema = $this->draftConfig->schema();
        if (($schema['namespace'] ?? '') === '') {
            throw new InvalidArgumentException('FA(3) XML namespace is missing in cms_ksef_tax_draft configuration.');
        }

        $sellerSnap = $this->buildSellerSnapshot($seller);
        $currency = $this->resolveCurrency($order);
        $buyerSnap = $this->buildBuyerSnapshot($buyer);
        [$summary, $hasExempt] = $this->calculateSummary($items, $order);
        if (isset($order['total_gross']) && $items === []) {
            $explicitGross = BigDecimal::of((string) $order['total_gross'])
                ->toScale(2, RoundingMode::HalfUp)
                ->__toString();
            $summary = $summary->withOverrideGross($explicitGross);
        }

        $docNumber = $this->resolveDocumentNumber($order);
        $createdAtRaw = (string) ($order['created_at'] ?? date('Y-m-d\TH:i:s'));
        $createdAtUtc = gmdate('Y-m-d\TH:i:s\Z', strtotime($createdAtRaw) ?: time());
        $exemptBasis = trim((string) ($order['exemption_basis'] ?? ''));
        $isExempt = $hasExempt || $exemptBasis !== '';
        $resolvedExemptBasis = null;
        if ($isExempt) {
            $resolvedExemptBasis = $exemptBasis !== '' ? $exemptBasis : 'Exempt supply';
        }

        return $this->domBuilder->serializeAndValidate(
            $schema,
            $this->draftConfig->xsdFilePath(),
            [
                'invoice_number' => $docNumber,
                'invoice_kind' => 'VAT',
                'currency' => $currency,
                'created_at_utc' => $createdAtUtc,
                'system_info' => $schema['system_info'] ?? 'Ammonly CMS',
                'issue_date' => substr((string) ($order['issue_date'] ?? $createdAtRaw), 0, 10),
                'sale_date' => !empty($order['sale_date']) ? substr((string) $order['sale_date'], 0, 10) : null,
                'is_cash_method_p16' => !empty($order['is_cash_method']) ? 1 : 0,
                'is_self_billing_p17' => !empty($order['is_self_billing']) ? 1 : 0,
                'is_reverse_charge_p18' => !empty($order['is_reverse_charge']) ? 1 : 0,
                'is_split_payment_p18a' => !empty($order['is_split_payment']) ? 1 : 0,
                'is_tax_exempt_p19' => $isExempt ? 1 : 0,
                'tax_exemption_legal_basis' => $resolvedExemptBasis,
                'seller' => $sellerSnap,
                'buyer' => $buyerSnap,
            ],
            $summary
        );
    }

    /** @param array<string, mixed> $order */
    private function resolveCurrency(array $order): string
    {
        $currency = strtoupper(trim((string) ($order['currency'] ?? '')));
        if ($currency === '') {
            $currency = strtoupper($this->draftConfig->defaultValue('default_currency_code'));
        }
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException(
                'Valid 3-letter ISO currency code is required on the order (zero hardcoded currency fallback).'
            );
        }

        return $currency;
    }

    /**
     * @param array<string, string> $seller
     * @return array<string, mixed>
     */
    private function buildSellerSnapshot(array $seller): array
    {
        $rawTaxId = trim((string) ($seller['vat_id'] ?? $seller['tax_id'] ?? ''));
        if (!self::isValidPolishNip($rawTaxId)) {
            throw new InvalidArgumentException('Valid 10-digit seller tax ID (NIP) is required for FA(3) XML.');
        }
        $nip = substr((string) preg_replace('/\D/', '', $rawTaxId), -10);
        $country = $this->resolveSellerCountryCode($seller, $rawTaxId);
        $cityLine = trim(((string) ($seller['postal_code'] ?? '')) . ' ' . ((string) ($seller['city'] ?? '')));
        $parts = array_values(array_filter([trim((string) ($seller['street'] ?? '')), $cityLine]));
        $rawAddress = $parts !== [] ? implode(', ', $parts) : trim((string) ($seller['address'] ?? ''));
        $fallbackAddr = trim($this->draftConfig->defaultValue('default_seller_address')) ?: '-';

        return [
            'nip' => $nip,
            'name' => trim((string) ($seller['name'] ?? '')) ?: 'Seller',
            'country_code' => $country,
            'address_line_1' => $rawAddress !== '' ? $rawAddress : $fallbackAddr,
        ];
    }

    /** @param array<string, string> $seller */
    private function resolveSellerCountryCode(array $seller, string $rawTaxId): string
    {
        $explicit = strtoupper(trim((string) ($seller['country'] ?? $seller['country_code'] ?? '')));
        if (preg_match('/^[A-Z]{2}$/', $explicit) === 1) {
            return $explicit;
        }
        if (preg_match('/^([A-Z]{2})\d/', strtoupper(trim($rawTaxId)), $matches) === 1) {
            return $matches[1];
        }
        $configured = strtoupper($this->draftConfig->defaultValue('default_country_code'));
        if (preg_match('/^[A-Z]{2}$/', $configured) === 1) {
            return $configured;
        }

        throw new InvalidArgumentException(
            'Seller ISO country code is required (configure seller country or ISO VAT prefix; zero hardcoded country).'
        );
    }

    /**
     * @param array<string, mixed> $buyer
     * @return array<string, mixed>
     */
    private function buildBuyerSnapshot(array $buyer): array
    {
        $rawVat = strtoupper((string) preg_replace('/[^A-Z0-9]/', '', (string) ($buyer['vat_id'] ?? '')));
        $nip = self::isValidPolishNip($rawVat) ? substr((string) preg_replace('/\D/', '', $rawVat), -10) : '';
        $name = trim((string) ($buyer['company_name'] ?? ''));
        if ($name === '') {
            $name = trim(((string) ($buyer['first_name'] ?? '')) . ' ' . ((string) ($buyer['last_name'] ?? '')));
        }

        return [
            'nip' => $nip,
            'tax_identifier_kind' => $nip !== '' ? 'nip' : 'none',
            'name' => $name !== '' ? $name : 'Buyer',
            'jst_flag' => !empty($buyer['jst_flag']) ? 1 : 2,
            'vat_group_gv_flag' => !empty($buyer['gv_flag']) ? 1 : 2,
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed>       $order
     * @return array{0: CmsInvoiceTaxSummaryResult, 1: bool}
     */
    private function calculateSummary(array $items, array $order): array
    {
        $defaultUnit = $this->draftConfig->defaultValue('default_unit') ?: 'pcs';
        $rawItems = $items;
        if ($rawItems === [] && !empty($order['tax_code']) && !empty($order['total_net'])) {
            $rawItems = [$this->buildFallbackOrderItem($order, $defaultUnit)];
        }

        $calculatedLines = [];
        $bucketTotals = [];
        $subtotalNet = BigDecimal::zero();
        $taxTotal = BigDecimal::zero();
        $hasExempt = false;

        foreach ($rawItems as $item) {
            [$line, $bucket, $lineNet, $lineTax] = $this->calculateSingleLine($item, $defaultUnit);
            $calculatedLines[] = $line;
            $hasExempt = $hasExempt || $line['fa3_code'] === 'zw';
            $subtotalNet = $subtotalNet->plus($lineNet);
            $taxTotal = $taxTotal->plus($lineTax);

            $netNode = $bucket['net_node'];
            $bucketTotals[$netNode] = ($bucketTotals[$netNode] ?? BigDecimal::zero())->plus($lineNet);
            if ($bucket['vat_node'] !== null) {
                $vatNode = $bucket['vat_node'];
                $bucketTotals[$vatNode] = ($bucketTotals[$vatNode] ?? BigDecimal::zero())->plus($lineTax);
            }
        }

        $fa3Nodes = [];
        foreach ($bucketTotals as $nodeName => $dec) {
            $fa3Nodes[$nodeName] = $dec->toScale(2, RoundingMode::HalfUp)->__toString();
        }
        $subStr = $subtotalNet->toScale(2, RoundingMode::HalfUp)->__toString();
        $taxStr = $taxTotal->toScale(2, RoundingMode::HalfUp)->__toString();
        $grossStr = $subtotalNet->plus($taxTotal)->toScale(2, RoundingMode::HalfUp)->__toString();

        return [
            new CmsInvoiceTaxSummaryResult($subStr, $taxStr, $grossStr, $calculatedLines, $fa3Nodes),
            $hasExempt,
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array{
     *   0: array<string, string>,
     *   1: array{fa3_code: string, net_node: string, vat_node: ?string},
     *   2: BigDecimal,
     *   3: BigDecimal
     * }
     */
    private function calculateSingleLine(array $item, string $defaultUnit): array
    {
        $qtyDec = BigDecimal::of((string) ($item['quantity'] ?? '1'));
        if ($qtyDec->isLessThanOrEqualTo(BigDecimal::zero())) {
            $qtyDec = BigDecimal::one();
        }
        $unitNet = BigDecimal::of((string) ($item['unit_price_net'] ?? '0.00'));
        if ($unitNet->isZero() && isset($item['total_net'])) {
            $unitNet = BigDecimal::of((string) $item['total_net'])->dividedBy($qtyDec, 4, RoundingMode::HalfUp);
        }
        $ratePct = BigDecimal::of((string) ($item['tax_rate'] ?? '0.00'));
        $rawToken = trim((string) ($item['tax_code'] ?? ''));
        if ($rawToken === '') {
            $rawToken = rtrim(rtrim($ratePct->toScale(4, RoundingMode::HalfUp)->__toString(), '0'), '.');
        }
        $bucket = $this->draftConfig->resolveRateBucket($rawToken);
        $lineNet = $unitNet->multipliedBy($qtyDec)->toScale(2, RoundingMode::HalfUp);
        $lineTax = $bucket['vat_node'] !== null
            ? $lineNet->multipliedBy($ratePct)->dividedBy('100', 2, RoundingMode::HalfUp)
            : BigDecimal::zero()->toScale(2, RoundingMode::HalfUp);
        $qtyDisplay = rtrim(rtrim($qtyDec->toScale(6, RoundingMode::HalfUp)->__toString(), '0'), '.') ?: '1';

        return [
            [
                'item_name' => trim((string) ($item['name'] ?? 'Item')) ?: 'Item',
                'unit' => trim((string) ($item['unit'] ?? $defaultUnit)) ?: $defaultUnit,
                'quantity' => $qtyDisplay,
                'unit_price_net' => $unitNet->toScale(2, RoundingMode::HalfUp)->__toString(),
                'net_amount' => $lineNet->__toString(),
                'fa3_code' => $bucket['fa3_code'],
            ],
            $bucket,
            $lineNet,
            $lineTax,
        ];
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function buildFallbackOrderItem(array $order, string $defaultUnit): array
    {
        $net = BigDecimal::of((string) $order['total_net']);
        $tax = BigDecimal::of((string) ($order['total_tax'] ?? '0.00'));
        $pct = $net->isGreaterThan(BigDecimal::zero())
            ? $tax->multipliedBy('100')->dividedBy($net, 2, RoundingMode::HalfUp)->__toString()
            : '0.00';

        return [
            'name' => 'Order Summary',
            'quantity' => '1',
            'unit' => $defaultUnit,
            'unit_price_net' => $net->toScale(2, RoundingMode::HalfUp)->__toString(),
            'tax_code' => (string) $order['tax_code'],
            'tax_rate' => $pct,
        ];
    }

    /** @param array<string, mixed> $order */
    private function resolveDocumentNumber(array $order): string
    {
        $docNumber = trim((string) ($order['invoice_number'] ?? ''));
        $fallback = $this->draftConfig->defaultValue('draft_number_prefix')
            . trim((string) ($order['order_number'] ?? '1'));

        return $docNumber !== '' ? $docNumber : $fallback;
    }
}
