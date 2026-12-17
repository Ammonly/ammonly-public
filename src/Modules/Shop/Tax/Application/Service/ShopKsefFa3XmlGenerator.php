<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Tax\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Tax\Application\Config\ShopKsefTaxDraftConfig;
use App\Shared\Domain\Validation\TaxIdentifierValidator;
use DateTimeImmutable;
use DOMDocument;
use InvalidArgumentException;
use XMLWriter;

/**
 * Storefront FA(3) structured e-Invoice XML draft skeleton generator & NIP modulo-11 validator.
 * Reads declarative `ShopKsefTaxDraftConfig` (zero hardcoded regional defaults; live KSeF hard-blocked).
 */
final readonly class ShopKsefFa3XmlGenerator
{
    private const array SUMMARY_NODE_ORDER = [
        'P_13_1', 'P_14_1', 'P_13_2', 'P_14_2', 'P_13_3', 'P_14_3', 'P_13_4', 'P_14_4',
        'P_13_6_1', 'P_13_6_2', 'P_13_6_3', 'P_13_7', 'P_13_8', 'P_13_9', 'P_13_10',
    ];

    private ShopKsefTaxDraftConfig $draftConfig;

    public function __construct(?ShopKsefTaxDraftConfig $draftConfig = null)
    {
        $this->draftConfig = $draftConfig ?? new ShopKsefTaxDraftConfig();
    }

    public static function isValidPolishNip(string $rawNip): bool
    {
        return TaxIdentifierValidator::isValidPolishNip($rawNip);
    }

    public static function requiresStructuredFa3(
        string $orderType,
        ?string $vatId,
        float $totalGross = 0.0,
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

        return $orderType === 'b2b' || $totalGross > $cfg->maxSimplifiedReceiptGross();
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
        $ns = $schema['namespace'] ?? '';
        if ($ns === '') {
            throw new InvalidArgumentException('FA(3) XML namespace is missing in shop_ksef_tax_draft configuration.');
        }

        $xw = new XMLWriter();
        $xw->openMemory();
        $xw->startDocument('1.0', 'UTF-8');
        $xw->startElementNS(null, 'Faktura', $ns);

        $this->writeHeader($xw, $schema, (string) ($order['created_at'] ?? date('Y-m-d\TH:i:s')));
        $this->writeSeller($xw, $seller);
        $this->writeBuyer($xw, $buyer);
        $this->writeInvoiceBody($xw, $order, $items);

        $xw->endElement();
        $xw->endDocument();
        $xml = $xw->outputMemory();
        $this->assertValidAgainstXsd($xml);

        return ['xml' => $xml, 'sha256' => hash('sha256', $xml)];
    }

    /** @param array<string, string> $schema */
    private function writeHeader(XMLWriter $xw, array $schema, string $createdAt): void
    {
        $xw->startElement('Naglowek');
        $xw->startElement('KodFormularza');
        $xw->writeAttribute('kodSystemowy', $schema['system_code'] ?? 'FA (3)');
        $xw->writeAttribute('wersjaSchemy', $schema['schema_version'] ?? '1-0E');
        $xw->text($schema['form_code'] ?? 'FA');
        $xw->endElement();
        $xw->writeElement('WariantFormularza', $schema['form_variant'] ?? '3');
        $xw->writeElement('DataWytworzeniaFa', gmdate('Y-m-d\TH:i:s\Z', strtotime($createdAt) ?: time()));
        if (!empty($schema['system_info'])) {
            $xw->writeElement('SystemInfo', $schema['system_info']);
        }
        $xw->endElement();
    }

    /** @param array<string, string> $seller */
    private function writeSeller(XMLWriter $xw, array $seller): void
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
        $fallbackAddr = trim($this->draftConfig->defaultValue('default_seller_address'));
        if ($fallbackAddr === '') {
            $fallbackAddr = '-';
        }
        $adresL1 = $rawAddress !== '' ? $rawAddress : $fallbackAddr;

        $xw->startElement('Podmiot1');
        $xw->startElement('DaneIdentyfikacyjne');
        $xw->writeElement('NIP', $nip);
        $xw->writeElement('Nazwa', trim((string) ($seller['name'] ?? '')) ?: 'Seller');
        $xw->endElement();
        $xw->startElement('Adres');
        $xw->writeElement('KodKraju', $country);
        $xw->writeElement('AdresL1', $adresL1);
        $xw->endElement();
        $xw->endElement();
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

    /** @param array<string, mixed> $buyer */
    private function writeBuyer(XMLWriter $xw, array $buyer): void
    {
        $rawVat = strtoupper((string) preg_replace('/[^A-Z0-9]/', '', (string) ($buyer['vat_id'] ?? '')));
        $nip = self::isValidPolishNip($rawVat) ? substr((string) preg_replace('/\D/', '', $rawVat), -10) : '';
        $name = trim((string) ($buyer['company_name'] ?? ''));
        if ($name === '') {
            $name = trim(((string) ($buyer['first_name'] ?? '')) . ' ' . ((string) ($buyer['last_name'] ?? '')));
        }

        $xw->startElement('Podmiot2');
        $xw->startElement('DaneIdentyfikacyjne');
        if ($nip !== '') {
            $xw->writeElement('NIP', $nip);
        } else {
            $xw->writeElement('BrakID', '1');
        }
        $xw->writeElement('Nazwa', $name !== '' ? $name : 'Buyer');
        $xw->endElement();
        $xw->writeElement('JST', !empty($buyer['jst_flag']) ? '1' : '2');
        $xw->writeElement('GV', !empty($buyer['gv_flag']) ? '1' : '2');
        $xw->endElement();
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items
     */
    private function writeInvoiceBody(XMLWriter $xw, array $order, array $items): void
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

        $docNumber = trim((string) ($order['invoice_number'] ?? ''));
        if ($docNumber === '') {
            $prefix = $this->draftConfig->defaultValue('draft_number_prefix');
            $ordNo = trim((string) ($order['order_number'] ?? '1'));
            $docNumber = $prefix . $ordNo;
        }

        [$preparedLines, $summaryTotals, $hasExempt] = $this->compileLinesAndBuckets($items, $order);

        $issueDate = substr((string) ($order['issue_date'] ?? $order['created_at'] ?? date('Y-m-d')), 0, 10);
        $xw->startElement('Fa');
        $xw->writeElement('KodWaluty', $currency);
        $xw->writeElement('P_1', $issueDate);
        $xw->writeElement('P_2', $docNumber);
        if (!empty($order['sale_date'])) {
            $xw->writeElement('P_6', substr((string) $order['sale_date'], 0, 10));
        }
        foreach (self::SUMMARY_NODE_ORDER as $node) {
            if (isset($summaryTotals[$node])) {
                $xw->writeElement($node, number_format($summaryTotals[$node], 2, '.', ''));
            }
        }
        $gross = isset($order['total_gross']) ? (float) $order['total_gross'] : $summaryTotals['gross'];
        $xw->writeElement('P_15', number_format($gross, 2, '.', ''));
        $this->writeAnnotations($xw, $order, $hasExempt);
        $xw->writeElement('RodzajFaktury', 'VAT');

        foreach ($preparedLines as $idx => $line) {
            $xw->startElement('FaWiersz');
            $xw->writeElement('NrWierszaFa', (string) ($idx + 1));
            $xw->writeElement('P_7', $line['name']);
            $xw->writeElement('P_8A', $line['unit']);
            $xw->writeElement('P_8B', $line['qty']);
            $xw->writeElement('P_9A', $line['unit_net']);
            $xw->writeElement('P_11', $line['line_net']);
            $xw->writeElement('P_12', $line['fa3_code']);
            $xw->endElement();
        }
        $xw->endElement();
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed>       $order
     * @return array{0: list<array<string, string>>, 1: array<string, float>, 2: bool}
     */
    private function compileLinesAndBuckets(array $items, array $order): array
    {
        $defaultUnit = $this->draftConfig->defaultValue('default_unit') ?: 'pcs';
        $prepared = [];
        $totals = ['gross' => 0.0];
        $hasExempt = false;

        foreach (array_values($items) as $item) {
            [$lineSpec, $bucket, $lineNet, $lineVat] = $this->compileSingleLine($item, $defaultUnit);
            $hasExempt = $hasExempt || $bucket['fa3_code'] === 'zw';
            $totals[$bucket['net_node']] = round(($totals[$bucket['net_node']] ?? 0.0) + $lineNet, 2);
            if ($bucket['vat_node'] !== null) {
                $totals[$bucket['vat_node']] = round(($totals[$bucket['vat_node']] ?? 0.0) + $lineVat, 2);
            }
            $totals['gross'] = round($totals['gross'] + $lineNet + $lineVat, 2);
            $prepared[] = $lineSpec;
        }

        $this->applyOrderLevelFallbackBucket($prepared, $order, $totals);

        return [$prepared, $totals, $hasExempt];
    }

    /**
     * @param array<string, mixed> $item
     * @return array{
     *     0: array<string, string>,
     *     1: array{fa3_code: string, net_node: string, vat_node: ?string},
     *     2: float,
     *     3: float
     * }
     */
    private function compileSingleLine(array $item, string $defaultUnit): array
    {
        $rawQty = (float) ($item['quantity'] ?? 1);
        $qtyFloat = $rawQty > 0.0 ? $rawQty : 1.0;
        $unitNet = (float) ($item['unit_price_net'] ?? 0.0);
        $lineNet = isset($item['total_net']) ? (float) $item['total_net'] : round($unitNet * $qtyFloat, 2);
        $ratePercent = (float) ($item['tax_rate'] ?? 0.0);
        $rawRateToken = trim((string) ($item['tax_code'] ?? ''));
        if ($rawRateToken === '') {
            $rawRateToken = rtrim(rtrim(number_format($ratePercent, 4, '.', ''), '0'), '.');
        }
        $bucket = $this->draftConfig->resolveRateBucket($rawRateToken);
        $lineVat = $this->resolveLineVatAmount($item, $lineNet, $ratePercent);
        $qtyStr = floor($qtyFloat) === $qtyFloat
            ? (string) (int) $qtyFloat
            : rtrim(rtrim(number_format($qtyFloat, 4, '.', ''), '0'), '.');

        $spec = [
            'name'     => trim((string) ($item['name'] ?? 'Item')) ?: 'Item',
            'unit'     => trim((string) ($item['unit'] ?? $defaultUnit)) ?: $defaultUnit,
            'qty'      => $qtyStr,
            'unit_net' => number_format($unitNet, 2, '.', ''),
            'line_net' => number_format($lineNet, 2, '.', ''),
            'fa3_code' => $bucket['fa3_code'],
        ];

        return [$spec, $bucket, $lineNet, $lineVat];
    }

    /** @param array<string, mixed> $item */
    private function resolveLineVatAmount(array $item, float $lineNet, float $ratePercent): float
    {
        if (isset($item['total_tax'])) {
            return (float) $item['total_tax'];
        }
        if (isset($item['total_gross'])) {
            return round(((float) $item['total_gross']) - $lineNet, 2);
        }

        return round($lineNet * ($ratePercent / 100.0), 2);
    }

    /**
     * @param list<array<string, string>> $prepared
     * @param array<string, mixed>        $order
     * @param array<string, float>        $totals
     */
    private function applyOrderLevelFallbackBucket(array $prepared, array $order, array &$totals): void
    {
        $orderToken = trim((string) ($order['tax_code'] ?? ''));
        if ($prepared !== [] || $orderToken === '' || (float) ($order['total_net'] ?? 0.0) <= 0.0) {
            return;
        }
        $bucket = $this->draftConfig->resolveRateBucket($orderToken);
        $totals[$bucket['net_node']] = (float) $order['total_net'];
        if ($bucket['vat_node'] !== null) {
            $totals[$bucket['vat_node']] = (float) ($order['total_tax'] ?? 0.0);
        }
    }

    /** @param array<string, mixed> $order */
    private function writeAnnotations(XMLWriter $xw, array $order, bool $hasExempt): void
    {
        $xw->startElement('Adnotacje');
        $xw->writeElement('P_16', !empty($order['is_cash_method']) ? '1' : '2');
        $xw->writeElement('P_17', !empty($order['is_self_billing']) ? '1' : '2');
        $xw->writeElement('P_18', !empty($order['is_reverse_charge']) ? '1' : '2');
        $xw->writeElement('P_18A', !empty($order['is_split_payment']) ? '1' : '2');
        $xw->startElement('Zwolnienie');
        $exemptBasis = trim((string) ($order['exemption_basis'] ?? ''));
        if ($hasExempt || $exemptBasis !== '') {
            $xw->writeElement('P_19', '1');
            $xw->writeElement('P_19A', $exemptBasis !== '' ? $exemptBasis : 'Exempt supply');
        } else {
            $xw->writeElement('P_19N', '1');
        }
        $xw->endElement();
        $xw->startElement('NoweSrodkiTransportu');
        $xw->writeElement('P_22N', '1');
        $xw->endElement();
        $xw->writeElement('P_23', '2');
        $xw->startElement('PMarzy');
        $xw->writeElement('P_PMarzyN', '1');
        $xw->endElement();
        $xw->endElement();
    }

    private function assertValidAgainstXsd(string $xml): void
    {
        $xsdPath = $this->draftConfig->xsdFilePath();
        if (!is_file($xsdPath)) {
            return;
        }
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xml, LIBXML_NONET);
        $valid = $loaded && $dom->schemaValidate($xsdPath);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$valid) {
            $first = isset($errors[0]) ? trim($errors[0]->message) : 'XSD validation failed';
            throw new InvalidArgumentException('Generated Storefront FA(3) XML violates FA(3) XSD: ' . $first);
        }
    }
}
