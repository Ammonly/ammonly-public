<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Tax\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Tax\Application\Config\ShopKsefTaxDraftConfig;
use App\Modules\User\Invoices\Application\Service\Fa3XmlSerializerService;
use App\Modules\User\Invoices\Application\Service\Fa3XsdValidatorService;
use App\Modules\User\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\User\Invoices\Domain\Service\Fa3TaxCodeNormalizer;
use App\Modules\User\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use App\Modules\User\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use App\Shared\Domain\Validation\TaxIdentifierValidator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Storefront FA(3) structured e-Invoice XML adapter backed by the shared `BigDecimal`
 * `InvoiceTaxSummaryCalculator` and `Fa3XmlSerializerService` (zero float rounding drift,
 * zero hardcoded regional defaults).
 */
final readonly class ShopKsefFa3XmlGenerator
{
    private ShopKsefTaxDraftConfig $draftConfig;

    public function __construct(
        ?ShopKsefTaxDraftConfig $draftConfig = null,
        private InvoiceTaxSummaryCalculator $calculator = new InvoiceTaxSummaryCalculator(),
        private Fa3XmlSerializerService $serializer = new Fa3XmlSerializerService(),
        private Fa3XsdValidatorService $xsdValidator = new Fa3XsdValidatorService(),
    ) {
        $this->draftConfig = $draftConfig ?? new ShopKsefTaxDraftConfig();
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
        ?ShopKsefTaxDraftConfig $config = null,
    ): bool {
        $hasVat = trim((string) $vatId) !== '';
        if ($orderType !== 'b2b' && !$hasVat) {
            return false;
        }
        $cfg = $config ?? new ShopKsefTaxDraftConfig();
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
            throw new InvalidArgumentException('FA(3) XML namespace is missing in shop_ksef_tax_draft configuration.');
        }

        $sellerSnap = $this->buildSellerSnapshot($seller);
        $currency = $this->resolveCurrency($order);
        $buyerSnap = $this->buildBuyerSnapshot($buyer);
        [$lineInputs, $hasExempt] = $this->buildLineInputs($items, $order);

        $summary = $this->calculator->calculate($lineInputs, $currency, '1.000000');
        $calculatedLines = $this->normalizeDisplayQuantities($summary->calculatedLines);
        $summary = $this->applyExplicitEmptyOrderGross($order, $items, $summary, $calculatedLines);

        $docNumber = $this->resolveDocumentNumber($order);
        $createdAtRaw = (string) ($order['created_at'] ?? date('Y-m-d\TH:i:s'));
        $createdAtUtc = gmdate('Y-m-d\TH:i:s\Z', strtotime($createdAtRaw) ?: time());
        $exemptBasis = trim((string) ($order['exemption_basis'] ?? ''));
        $isExempt = $hasExempt || $exemptBasis !== '';
        $resolvedExemptBasis = null;
        if ($isExempt) {
            $resolvedExemptBasis = $exemptBasis !== '' ? $exemptBasis : 'Exempt supply';
        }

        $serialized = $this->serializer->serialize([
            'invoice_number' => $docNumber,
            'invoice_kind' => 'VAT',
            'currency' => $currency,
            'created_at_utc' => $createdAtUtc,
            'system_info' => $schema['system_info'] ?? 'Ammonly Storefront',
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
        ], $calculatedLines, $summary);

        $errors = $this->xsdValidator->validateXml($serialized['xml']);
        if ($errors !== []) {
            throw new InvalidArgumentException('Generated Storefront FA(3) XML violates FA(3) XSD: ' . $errors[0]);
        }

        return ['xml' => $serialized['xml'], 'sha256' => $serialized['sha256_hex']];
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
     * @return array{0: list<InvoiceLineCalculationInput>, 1: bool}
     */
    private function buildLineInputs(array $items, array $order): array
    {
        $defaultUnit = $this->draftConfig->defaultValue('default_unit') ?: 'pcs';
        $inputs = [];
        $hasExempt = false;

        foreach ($items as $item) {
            [$lineInput, $isLineExempt] = $this->mapSingleShopItem($item, $defaultUnit);
            $inputs[] = $lineInput;
            $hasExempt = $hasExempt || $isLineExempt;
        }

        if ($inputs === [] && !empty($order['tax_code']) && !empty($order['total_net'])) {
            $inputs[] = $this->buildFallbackOrderSummaryInput($order);
        }

        return [$inputs, $hasExempt];
    }

    /**
     * @param array<string, mixed> $item
     * @return array{0: InvoiceLineCalculationInput, 1: bool}
     */
    private function mapSingleShopItem(array $item, string $defaultUnit): array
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
        $fa3Code = Fa3TaxCodeNormalizer::toFa3RateCode($this->draftConfig->resolveRateBucket($rawToken)['fa3_code']);

        return [
            new InvoiceLineCalculationInput(
                itemName: trim((string) ($item['name'] ?? 'Item')) ?: 'Item',
                quantity: $qtyDec->__toString(),
                unitPrice: $unitNet->__toString(),
                taxCode: $fa3Code,
                taxPercent: $ratePct->toScale(2, RoundingMode::HalfUp)->__toString(),
                basis: CalculationBasis::Net,
                unit: trim((string) ($item['unit'] ?? $defaultUnit)) ?: $defaultUnit,
            ),
            $fa3Code === 'zw',
        ];
    }

    /** @param array<string, mixed> $order */
    private function buildFallbackOrderSummaryInput(array $order): InvoiceLineCalculationInput
    {
        $bucket = $this->draftConfig->resolveRateBucket((string) $order['tax_code']);
        $fa3Code = Fa3TaxCodeNormalizer::toFa3RateCode($bucket['fa3_code']);
        $net = BigDecimal::of((string) $order['total_net']);
        $tax = BigDecimal::of((string) ($order['total_tax'] ?? '0.00'));
        $pct = $net->isGreaterThan(BigDecimal::zero())
            ? $tax->multipliedBy('100')->dividedBy($net, 2, RoundingMode::HalfUp)->__toString()
            : '0.00';

        return new InvoiceLineCalculationInput(
            itemName: 'Order Summary',
            quantity: '1',
            unitPrice: $net->toScale(2, RoundingMode::HalfUp)->__toString(),
            taxCode: $fa3Code,
            taxPercent: $pct,
        );
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $calculatedLines
     */
    private function applyExplicitEmptyOrderGross(
        array $order,
        array $items,
        \App\Modules\User\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult $summary,
        array $calculatedLines,
    ): \App\Modules\User\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult {
        if (!isset($order['total_gross']) || $items !== []) {
            return $summary;
        }
        $explicitGross = BigDecimal::of((string) $order['total_gross'])->toScale(2, RoundingMode::HalfUp);

        return new \App\Modules\User\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult(
            subtotalNet: $summary->subtotalNet,
            discountTotal: $summary->discountTotal,
            taxTotal: $summary->taxTotal,
            taxTotalPln: $summary->taxTotalPln,
            grandTotalGross: $explicitGross->__toString(),
            payableAfterAdvancesGross: $explicitGross->__toString(),
            requiresSplitPaymentMpp: $summary->requiresSplitPaymentMpp,
            calculatedLines: $calculatedLines,
            rateBuckets: $summary->rateBuckets,
            fa3SummaryNodes: $summary->fa3SummaryNodes,
        );
    }

    /** @param array<string, mixed> $order */
    private function resolveDocumentNumber(array $order): string
    {
        $docNumber = trim((string) ($order['invoice_number'] ?? ''));
        $fallback = $this->draftConfig->defaultValue('draft_number_prefix')
            . trim((string) ($order['order_number'] ?? '1'));

        return $docNumber !== '' ? $docNumber : $fallback;
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private function normalizeDisplayQuantities(array $lines): array
    {
        foreach ($lines as $idx => $line) {
            $qtyStr = rtrim(rtrim((string) ($line['quantity'] ?? '1'), '0'), '.');
            $lines[$idx]['quantity'] = $qtyStr !== '' ? $qtyStr : '1';
        }

        return $lines;
    }
}
