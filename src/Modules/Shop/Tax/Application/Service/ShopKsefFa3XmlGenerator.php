<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Tax\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use InvalidArgumentException;
use XMLWriter;

/**
 * Polish KSeF FA(3) structured e-Invoice generator & NIP modulo-11 checksum validator.
 *
 * Enforces the 2027-01-01 statutory cliff (abolition of NIP simplified receipts <= 450 PLN -> 100% B2B FA(3))
 * and supports JST (local government subordinate unit) and GV (VAT group member) flags.
 */
final readonly class ShopKsefFa3XmlGenerator
{
    private const string CLIFF_DATE_FA3 = '2027-01-01';
    private const array NIP_WEIGHTS = [6, 5, 7, 2, 3, 4, 5, 6, 7];

    /**
     * Validates a 10-digit Polish Tax Identification Number (NIP) using official modulo-11 weights.
     */
    public static function isValidPolishNip(string $rawNip): bool
    {
        $clean = strtoupper((string) preg_replace('/[^A-Z0-9]/', '', $rawNip));
        if (str_starts_with($clean, 'PL')) {
            $clean = substr($clean, 2);
        }
        if (preg_match('/^\d{10}$/', $clean) !== 1 || $clean === '0000000000') {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $clean[$i]) * self::NIP_WEIGHTS[$i];
        }
        $check = $sum % 11;

        return $check < 10 && $check === (int) $clean[9];
    }

    /**
     * Determines whether an order requires a structured KSeF FA(3) e-invoice (including post-2027-01-01 <= 450 PLN).
     */
    public static function requiresStructuredFa3(
        string $orderType,
        ?string $vatId,
        float $totalGross = 0.0,
        ?DateTimeImmutable $at = null
    ): bool {
        $hasVat = trim((string) $vatId) !== '';
        if ($orderType !== 'b2b' && !$hasVat) {
            return false;
        }
        $refDate = ($at ?? new DateTimeImmutable())->format('Y-m-d');
        if ($refDate >= self::CLIFF_DATE_FA3) {
            return true;
        }

        return $orderType === 'b2b' || $totalGross > 450.0;
    }

    /**
     * Generates a structured KSeF FA(3) XML payload and SHA-256 integrity hash.
     *
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items
     * @param array<string, string>      $seller
     * @param array<string, mixed>       $buyer
     * @return array{xml: string, sha256: string}
     */
    public function generateFa3Xml(array $order, array $items, array $seller, array $buyer): array
    {
        $xw = new XMLWriter();
        $xw->openMemory();
        $xw->startDocument('1.0', 'UTF-8');
        $xw->startElement('Faktura');
        $xw->writeAttribute('kodSystemowy', 'FA (3)');
        $xw->writeAttribute('wersjaSchemy', '1-0E');

        $this->writeHeader($xw, (string) ($order['created_at'] ?? date('Y-m-d\TH:i:s')));
        $this->writeSeller($xw, $seller);
        $this->writeBuyer($xw, $buyer);
        $this->writeInvoiceBody($xw, $order, $items);

        $xw->endElement();
        $xw->endDocument();
        $xml = $xw->outputMemory();

        return [
            'xml'    => $xml,
            'sha256' => hash('sha256', $xml),
        ];
    }

    private function writeHeader(XMLWriter $xw, string $createdAt): void
    {
        $xw->startElement('Naglowek');
        $xw->startElement('KodFormularza');
        $xw->writeAttribute('kodSystemowy', 'FA (3)');
        $xw->writeAttribute('wersjaSchemy', '1-0E');
        $xw->text('FA');
        $xw->endElement();
        $xw->writeElement('WariantFormularza', '3');
        $xw->writeElement('DataWytworzeniaFa', gmdate('Y-m-d\TH:i:s\Z', strtotime($createdAt) ?: time()));
        $xw->writeElement('SystemInfo', 'Ammonly Storefront 2.0');
        $xw->endElement();
    }

    /** @param array<string, string> $seller */
    private function writeSeller(XMLWriter $xw, array $seller): void
    {
        $rawTaxId = trim((string) ($seller['vat_id'] ?? $seller['tax_id'] ?? ''));
        $nip = (string) preg_replace('/\D/', '', $rawTaxId);
        if (!self::isValidPolishNip($rawTaxId)) {
            throw new InvalidArgumentException(
                'Valid 10-digit seller tax ID (NIP) is required to generate KSeF FA(3) XML.'
            );
        }

        $country = $this->resolveSellerCountryCode($seller, $rawTaxId);
        $cityLine = trim(((string) ($seller['postal_code'] ?? '')) . ' ' . ((string) ($seller['city'] ?? '')));
        $addrParts = array_values(array_filter(
            [trim((string) ($seller['street'] ?? '')), $cityLine],
            static fn(string $part): bool => $part !== ''
        ));
        $adresL1 = $addrParts !== [] ? implode(', ', $addrParts) : trim((string) ($seller['address'] ?? ''));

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
        if (preg_match('/^([A-Z]{2})\d/', strtoupper($rawTaxId), $matches) === 1) {
            return $matches[1];
        }

        return 'PL';
    }

    /** @param array<string, mixed> $buyer */
    private function writeBuyer(XMLWriter $xw, array $buyer): void
    {
        $rawVat = strtoupper((string) preg_replace('/[^A-Z0-9]/', '', (string) ($buyer['vat_id'] ?? '')));
        $nip = str_starts_with($rawVat, 'PL') ? substr($rawVat, 2) : $rawVat;
        $jst = !empty($buyer['jst_flag']) ? '1' : '2';
        $gv = !empty($buyer['gv_flag']) ? '1' : '2';
        $name = trim((string) ($buyer['company_name'] ?? ''));
        if ($name === '') {
            $name = trim(((string) ($buyer['first_name'] ?? '')) . ' ' . ((string) ($buyer['last_name'] ?? '')));
        }

        $xw->startElement('Podmiot2');
        $xw->startElement('DaneIdentyfikacyjne');
        if ($nip !== '') {
            $xw->writeElement('NIP', $nip);
        }
        $xw->writeElement('Nazwa', $name !== '' ? $name : 'Buyer');
        $xw->endElement();
        $xw->writeElement('JST', $jst);
        $xw->writeElement('GV', $gv);
        $xw->endElement();
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items
     */
    private function writeInvoiceBody(XMLWriter $xw, array $order, array $items): void
    {
        $xw->startElement('Fa');
        $xw->writeElement('KodWaluty', strtoupper((string) ($order['currency'] ?? 'PLN')));
        $xw->writeElement('P_1', substr((string) ($order['created_at'] ?? date('Y-m-d')), 0, 10));
        $xw->writeElement('P_2', (string) ($order['order_number'] ?? 'DOC-1'));
        $xw->writeElement('P_13_1', number_format((float) ($order['total_net'] ?? 0.0), 2, '.', ''));
        $xw->writeElement('P_14_1', number_format((float) ($order['total_tax'] ?? 0.0), 2, '.', ''));
        $xw->writeElement('P_15', number_format((float) ($order['total_gross'] ?? 0.0), 2, '.', ''));
        $xw->writeElement('RodzajFaktury', 'VAT');

        foreach (array_values($items) as $idx => $item) {
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unitNet = (float) ($item['unit_price_net'] ?? 0.0);
            $lineNet = isset($item['total_net']) ? (float) $item['total_net'] : round($unitNet * $qty, 2);
            $xw->startElement('FaWiersz');
            $xw->writeElement('NrWierszaFa', (string) ($idx + 1));
            $xw->writeElement('P_7', (string) ($item['name'] ?? 'Item'));
            $xw->writeElement('P_8B', (string) $qty);
            $xw->writeElement('P_9A', number_format($unitNet, 2, '.', ''));
            $xw->writeElement('P_11', number_format($lineNet, 2, '.', ''));
            $xw->writeElement('P_12', (string) (int) round((float) ($item['tax_rate'] ?? 0.0)));
            $xw->endElement();
        }
        $xw->endElement();
    }
}
