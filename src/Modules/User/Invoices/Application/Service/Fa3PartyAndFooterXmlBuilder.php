<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Invoices\Domain\Enum\BuyerEntityType;
use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;

/**
 * Builds KSeF FA(3) XML Header (`Naglowek`), Party (`Podmiot1..3`), Footer (`Stopka`),
 * and Attachment (`Zalacznik`) nodes.
 */
final readonly class Fa3PartyAndFooterXmlBuilder
{
    public function __construct(
        private Fa3SchemaRegistry $registry = new Fa3SchemaRegistry(),
    ) {
    }

    /**
     * @param array<string, string> $meta
     * @param array<string, mixed>  $invoice
     */
    public function appendHeader(
        DOMDocument $dom,
        DOMElement $root,
        string $ns,
        array $meta,
        array $invoice,
    ): void {
        $header = $this->addChild($dom, $root, $ns, 'header');
        $formCode = $this->addText($dom, $header, $ns, 'form_code', $meta['form_code_value'] ?? 'FA');
        $formCode->setAttribute($meta['system_code_attr'] ?? 'kodSystemowy', $meta['system_code_value'] ?? 'FA (3)');
        $verAttr = $meta['schema_version_attr'] ?? 'wersjaSchemy';
        $formCode->setAttribute($verAttr, $meta['schema_version_value'] ?? '1-0E');

        $this->addText($dom, $header, $ns, 'form_variant', $meta['form_variant_value'] ?? '3');
        $createdAt = isset($invoice['xml_created_at']) && is_string($invoice['xml_created_at'])
            ? $invoice['xml_created_at']
            : (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        $this->addText($dom, $header, $ns, 'created_at', $createdAt);
        $this->addText($dom, $header, $ns, 'system_info', (string) ($invoice['system_info'] ?? 'Ammonly Platform'));
    }

    /**
     * @param array<string, mixed> $invoice
     */
    public function appendSeller(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        $sellerData = $this->decodeBag($invoice['seller_snapshot_json'] ?? ($invoice['seller'] ?? []));
        $sellerNode = $this->addChild($dom, $root, $ns, 'seller');
        $ident = $this->addChild($dom, $sellerNode, $ns, 'identification');
        $this->addText($dom, $ident, $ns, 'nip', $this->cleanNip((string) ($sellerData['nip'] ?? '')));
        $this->addText($dom, $ident, $ns, 'full_name', (string) ($sellerData['name'] ?? 'Seller'));

        $addr = $this->addChild($dom, $sellerNode, $ns, 'address');
        $this->addText($dom, $addr, $ns, 'country_code', strtoupper((string) ($sellerData['country_code'] ?? 'PL')));
        $this->addText($dom, $addr, $ns, 'address_line_1', (string) ($sellerData['address_line_1'] ?? 'Street 1'));
        if (!empty($sellerData['address_line_2'])) {
            $this->addText($dom, $addr, $ns, 'address_line_2', (string) $sellerData['address_line_2']);
        }
    }

    /**
     * @param array<string, mixed> $invoice
     */
    public function appendBuyer(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        $buyerData = $this->decodeBag($invoice['buyer_snapshot_json'] ?? ($invoice['buyer'] ?? []));
        $buyerType = BuyerEntityType::tryFrom((string) ($invoice['buyer_entity_type'] ?? 'company'))
            ?? BuyerEntityType::Company;

        $buyerNode = $this->addChild($dom, $root, $ns, 'buyer');
        $ident = $this->addChild($dom, $buyerNode, $ns, 'identification');
        $this->appendBuyerIdentifier($dom, $ident, $ns, $buyerData, $buyerType);

        if (!empty($buyerData['name'])) {
            $this->addText($dom, $ident, $ns, 'full_name', (string) $buyerData['name']);
        }
        if (!empty($buyerData['address_line_1'])) {
            $addr = $this->addChild($dom, $buyerNode, $ns, 'address');
            $country = strtoupper((string) ($buyerData['country_code'] ?? 'PL'));
            $this->addText($dom, $addr, $ns, 'country_code', $country);
            $this->addText($dom, $addr, $ns, 'address_line_1', (string) $buyerData['address_line_1']);
            if (!empty($buyerData['address_line_2'])) {
                $this->addText($dom, $addr, $ns, 'address_line_2', (string) $buyerData['address_line_2']);
            }
        }

        $jst = (int) ($buyerData['jst_flag'] ?? 2) === 1 ? '1' : '2';
        $gv = (int) ($buyerData['gv_flag'] ?? 2) === 1 ? '1' : '2';
        $this->addText($dom, $buyerNode, $ns, 'jst_flag', $jst);
        $this->addText($dom, $buyerNode, $ns, 'gv_flag', $gv);
    }

    /**
     * @param array<string, mixed> $invoice
     */
    public function appendThirdParties(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        $parties = $this->decodeBag($invoice['third_parties_json'] ?? ($invoice['third_parties'] ?? []));
        foreach ($parties as $party) {
            if (!is_array($party)) {
                continue;
            }
            $node = $this->addChild($dom, $root, $ns, 'third_party');
            $ident = $this->addChild($dom, $node, $ns, 'identification');
            $nip = $this->cleanNip((string) ($party['nip'] ?? ''));
            if ($nip !== '') {
                $this->addText($dom, $ident, $ns, 'nip', $nip);
            } else {
                $this->addText($dom, $ident, $ns, 'no_tax_id', '1');
            }
            if (!empty($party['name'])) {
                $this->addText($dom, $ident, $ns, 'full_name', (string) $party['name']);
            }
            $this->addText($dom, $node, $ns, 'role', (string) max(1, (int) ($party['role'] ?? 2)));
        }
    }

    /**
     * @param array<string, mixed> $invoice
     */
    public function appendFooter(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        if (empty($invoice['footer_notes'])) {
            return;
        }
        $footer = $this->addChild($dom, $root, $ns, 'footer');
        $info = $this->addChild($dom, $footer, $ns, 'footer_info');
        $this->addText($dom, $info, $ns, 'footer_text', (string) $invoice['footer_notes']);
    }

    /**
     * @param array<string, mixed> $invoice
     */
    public function appendAttachment(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        $blocks = $this->decodeBag($invoice['structured_attachment_json'] ?? []);
        if ($blocks === []) {
            return;
        }
        $att = $this->addChild($dom, $root, $ns, 'attachment');
        foreach ($blocks as $block) {
            if (!is_array($block) || empty($block['meta']) || !is_array($block['meta'])) {
                continue;
            }
            $blk = $this->addChild($dom, $att, $ns, 'data_block');
            if (!empty($block['header'])) {
                $this->addText($dom, $blk, $ns, 'block_header', (string) $block['header']);
            }
            foreach ($block['meta'] as $metaPair) {
                if (!is_array($metaPair) || empty($metaPair['key'])) {
                    continue;
                }
                $mNode = $this->addChild($dom, $blk, $ns, 'meta_data');
                $this->addText($dom, $mNode, $ns, 'meta_key', (string) $metaPair['key']);
                $this->addText($dom, $mNode, $ns, 'meta_value', (string) ($metaPair['value'] ?? ''));
            }
        }
    }

    public function addChild(DOMDocument $dom, DOMElement $parent, string $ns, string $logicalKey): DOMElement
    {
        $child = $dom->createElementNS($ns, $this->registry->node($logicalKey));
        $parent->appendChild($child);

        return $child;
    }

    public function addText(
        DOMDocument $dom,
        DOMElement $parent,
        string $ns,
        string $logicalKey,
        string $value,
    ): DOMElement {
        $child = $dom->createElementNS($ns, $this->registry->node($logicalKey));
        $child->appendChild($dom->createTextNode($value));
        $parent->appendChild($child);

        return $child;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function decodeBag(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $buyerData
     */
    private function appendBuyerIdentifier(
        DOMDocument $dom,
        DOMElement $ident,
        string $ns,
        array $buyerData,
        BuyerEntityType $buyerType,
    ): void {
        $nip = $this->cleanNip((string) ($buyerData['nip'] ?? ''));
        $euVat = trim((string) ($buyerData['eu_vat_id'] ?? ''));
        $foreignId = trim((string) ($buyerData['foreign_tax_id'] ?? ''));

        if ($buyerType === BuyerEntityType::Person && $nip === '' && $euVat === '' && $foreignId === '') {
            $this->addText($dom, $ident, $ns, 'no_tax_id', '1');
        } elseif ($euVat !== '' && !empty($buyerData['eu_code'])) {
            $this->addText($dom, $ident, $ns, 'eu_code', strtoupper((string) $buyerData['eu_code']));
            $this->addText($dom, $ident, $ns, 'eu_vat_id', $euVat);
        } elseif ($nip !== '') {
            $this->addText($dom, $ident, $ns, 'nip', $nip);
        } elseif ($foreignId !== '') {
            if (!empty($buyerData['country_code'])) {
                $country = strtoupper((string) $buyerData['country_code']);
                $this->addText($dom, $ident, $ns, 'foreign_country_code', $country);
            }
            $this->addText($dom, $ident, $ns, 'foreign_tax_id', $foreignId);
        } else {
            $this->addText($dom, $ident, $ns, 'no_tax_id', '1');
        }
    }

    private function cleanNip(string $nip): string
    {
        $clean = strtoupper(trim($nip));
        if (str_starts_with($clean, 'PL')) {
            $clean = substr($clean, 2);
        }

        return (string) preg_replace('/\D/', '', $clean);
    }
}
