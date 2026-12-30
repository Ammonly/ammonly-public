<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\BuyerEntityType;

/**
 * Builds KSeF FA(3) XML Header (`Naglowek`), Party (`Podmiot1..3`, `PodmiotUpowazniony`, `Podmiot1K`, `Podmiot2K`),
 * Footer (`Stopka` + `Rejestry`), and Attachment (`Zalacznik`) nodes.
 */
final readonly class Fa3PartyAndFooterXmlBuilder
{
    private const string IDENTIFICATION_KEY = 'identification';
    private const string ADDRESS_KEY = 'address';
    private const string FULL_NAME_KEY = 'full_name';
    private const string COUNTRY_CODE_KEY = 'country_code';
    private const string ADDRESS_L1_KEY = 'address_line_1';
    private const string ADDRESS_L2_KEY = 'address_line_2';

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

    /** @param array<string, mixed> $invoice */
    public function appendSeller(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        $sellerData = $this->decodeBag($invoice['seller_snapshot_json'] ?? ($invoice['seller'] ?? []));
        $sellerNode = $this->addChild($dom, $root, $ns, 'seller');
        if (!empty($sellerData['eu_vat_prefix'])) {
            $prefix = strtoupper(trim((string) $sellerData['eu_vat_prefix']));
            $this->addText($dom, $sellerNode, $ns, 'tax_prefix', $prefix);
        }
        if (!empty($sellerData['eori'])) {
            $this->addText($dom, $sellerNode, $ns, 'eori', trim((string) $sellerData['eori']));
        }

        $ident = $this->addChild($dom, $sellerNode, $ns, self::IDENTIFICATION_KEY);
        $this->addText($dom, $ident, $ns, 'nip', $this->cleanNip((string) ($sellerData['nip'] ?? '')));
        $this->addText($dom, $ident, $ns, self::FULL_NAME_KEY, trim((string) ($sellerData['name'] ?? '')));

        $this->appendAddressNode($dom, $sellerNode, $ns, $sellerData, true);
        $this->appendContactData($dom, $sellerNode, $ns, $sellerData, false);
        if (!empty($sellerData['taxpayer_status_code'])) {
            $status = (string) max(1, min(4, (int) $sellerData['taxpayer_status_code']));
            $this->addText($dom, $sellerNode, $ns, 'taxpayer_status', $status);
        }
    }

    /** @param array<string, mixed> $invoice */
    public function appendBuyer(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        $buyerData = $this->decodeBag($invoice['buyer_snapshot_json'] ?? ($invoice['buyer'] ?? []));
        $buyerType = BuyerEntityType::tryFrom((string) ($invoice['buyer_entity_type'] ?? 'company'))
            ?? BuyerEntityType::Company;

        $buyerNode = $this->addChild($dom, $root, $ns, 'buyer');
        if (!empty($buyerData['eori'])) {
            $this->addText($dom, $buyerNode, $ns, 'eori', trim((string) $buyerData['eori']));
        }
        $ident = $this->addChild($dom, $buyerNode, $ns, self::IDENTIFICATION_KEY);
        $this->appendPolymorphicIdentifier($dom, $ident, $ns, $buyerData, $buyerType, false);
        if (!empty($buyerData['name'])) {
            $this->addText($dom, $ident, $ns, self::FULL_NAME_KEY, trim((string) $buyerData['name']));
        }

        $this->appendAddressNode($dom, $buyerNode, $ns, $buyerData, false);
        $this->appendContactData($dom, $buyerNode, $ns, $buyerData, false);
        if (!empty($buyerData['customer_code'])) {
            $this->addText($dom, $buyerNode, $ns, 'customer_number', trim((string) $buyerData['customer_code']));
        }
        if (!empty($buyerData['buyer_link_id'])) {
            $this->addText($dom, $buyerNode, $ns, 'buyer_link_id', trim((string) $buyerData['buyer_link_id']));
        }

        $jst = (int) ($invoice['buyer_jst_flag'] ?? $buyerData['jst_flag'] ?? 2) === 1 ? '1' : '2';
        $gv = (int) ($invoice['buyer_gv_flag'] ?? $buyerData['gv_flag'] ?? 2) === 1 ? '1' : '2';
        $this->addText($dom, $buyerNode, $ns, 'jst_flag', $jst);
        $this->addText($dom, $buyerNode, $ns, 'gv_flag', $gv);
    }

    /** @param array<string, mixed> $invoice */
    public function appendThirdParties(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        $parties = $this->decodeBag($invoice['third_parties_json'] ?? ($invoice['third_parties'] ?? []));
        foreach ($parties as $party) {
            if (is_array($party)) {
                $this->appendSingleThirdParty($dom, $root, $ns, $party);
            }
        }
    }

    /** @param array<string, mixed> $party */
    private function appendSingleThirdParty(DOMDocument $dom, DOMElement $root, string $ns, array $party): void
    {
        $node = $this->addChild($dom, $root, $ns, 'third_party');
        if (!empty($party['buyer_link_id'])) {
            $this->addText($dom, $node, $ns, 'buyer_link_id', trim((string) $party['buyer_link_id']));
        }
        if (!empty($party['eori'])) {
            $this->addText($dom, $node, $ns, 'eori', trim((string) $party['eori']));
        }
        $ident = $this->addChild($dom, $node, $ns, self::IDENTIFICATION_KEY);
        $this->appendPolymorphicIdentifier($dom, $ident, $ns, $party, BuyerEntityType::Company, true);
        if (!empty($party['name'])) {
            $this->addText($dom, $ident, $ns, self::FULL_NAME_KEY, trim((string) $party['name']));
        }
        $this->appendAddressNode($dom, $node, $ns, $party, false);
        $this->appendContactData($dom, $node, $ns, $party, false);

        $role = (int) ($party['role'] ?? 2);
        if ($role === 11 || !empty($party['role_description'])) {
            $this->addText($dom, $node, $ns, 'other_role_flag', '1');
            $desc = mb_substr(trim((string) ($party['role_description'] ?? 'Other role')), 0, 256, 'UTF-8');
            $this->addText($dom, $node, $ns, 'role_description', $desc);
        } else {
            $this->addText($dom, $node, $ns, 'role', (string) max(1, min(10, $role)));
        }
        if (!empty($party['share_percent'])) {
            $this->addText($dom, $node, $ns, 'share_percent', trim((string) $party['share_percent']));
        }
        if (!empty($party['customer_code'])) {
            $this->addText($dom, $node, $ns, 'customer_number', trim((string) $party['customer_code']));
        }
    }

    /** @param array<string, mixed> $invoice */
    public function appendAuthorizedParty(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        $auth = $this->decodeBag($invoice['authorized_party_json'] ?? ($invoice['authorized_party'] ?? []));
        if ($auth === [] || empty($auth['nip']) || empty($auth['name'])) {
            return;
        }
        $node = $this->addChild($dom, $root, $ns, 'authorized_party');
        if (!empty($auth['eori'])) {
            $this->addText($dom, $node, $ns, 'eori', trim((string) $auth['eori']));
        }
        $ident = $this->addChild($dom, $node, $ns, self::IDENTIFICATION_KEY);
        $this->addText($dom, $ident, $ns, 'nip', $this->cleanNip((string) $auth['nip']));
        $this->addText($dom, $ident, $ns, self::FULL_NAME_KEY, trim((string) $auth['name']));
        $this->appendAddressNode($dom, $node, $ns, $auth, true);
        $this->appendContactData($dom, $node, $ns, $auth, true);
        $rolePu = (string) max(1, min(3, (int) ($auth['role_pu'] ?? 1)));
        $this->addText($dom, $node, $ns, 'authorized_role', $rolePu);
    }

    /** @param array<string, mixed> $invoice */
    public function appendCorrectedParties(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $corrSeller = $this->decodeBag($invoice['corrected_seller_snapshot_json'] ?? []);
        if ($corrSeller !== [] && !empty($corrSeller['nip']) && !empty($corrSeller['name'])) {
            $p1k = $this->addChild($dom, $fa, $ns, 'corrected_seller');
            if (!empty($corrSeller['eu_vat_prefix'])) {
                $this->addText($dom, $p1k, $ns, 'tax_prefix', strtoupper(trim((string) $corrSeller['eu_vat_prefix'])));
            }
            $ident = $this->addChild($dom, $p1k, $ns, self::IDENTIFICATION_KEY);
            $this->addText($dom, $ident, $ns, 'nip', $this->cleanNip((string) $corrSeller['nip']));
            $this->addText($dom, $ident, $ns, self::FULL_NAME_KEY, trim((string) $corrSeller['name']));
            $this->appendAddressNode($dom, $p1k, $ns, $corrSeller, true);
        }

        $corrBuyer = $this->decodeBag($invoice['corrected_buyer_snapshot_json'] ?? []);
        if ($corrBuyer !== [] && !empty($corrBuyer['name'])) {
            $p2k = $this->addChild($dom, $fa, $ns, 'corrected_buyer');
            $ident = $this->addChild($dom, $p2k, $ns, self::IDENTIFICATION_KEY);
            $this->appendPolymorphicIdentifier($dom, $ident, $ns, $corrBuyer, BuyerEntityType::Company, false);
            $this->addText($dom, $ident, $ns, self::FULL_NAME_KEY, trim((string) $corrBuyer['name']));
            $this->appendAddressNode($dom, $p2k, $ns, $corrBuyer, false);
            if (!empty($corrBuyer['buyer_link_id'])) {
                $this->addText($dom, $p2k, $ns, 'buyer_link_id', trim((string) $corrBuyer['buyer_link_id']));
            }
        }
    }

    /** @param array<string, mixed> $invoice */
    public function appendFooter(DOMDocument $dom, DOMElement $root, string $ns, array $invoice): void
    {
        $seller = $this->decodeBag($invoice['seller_snapshot_json'] ?? ($invoice['seller'] ?? []));
        $krs = trim((string) ($invoice['registry_krs'] ?? $seller['krs'] ?? ''));
        $regon = trim((string) ($invoice['registry_regon'] ?? $seller['regon'] ?? ''));
        $bdo = trim((string) ($invoice['registry_bdo'] ?? $seller['bdo'] ?? ''));
        $notes = trim((string) ($invoice['footer_notes'] ?? ''));
        $hasRegistries = $krs !== '' || $regon !== '' || $bdo !== '';

        if ($notes === '' && !$hasRegistries) {
            return;
        }
        $footer = $this->addChild($dom, $root, $ns, 'footer');
        if ($notes !== '') {
            $info = $this->addChild($dom, $footer, $ns, 'footer_info');
            $this->addText($dom, $info, $ns, 'footer_text', $notes);
        }
        if ($hasRegistries) {
            $reg = $this->addChild($dom, $footer, $ns, 'registries');
            if (!empty($seller['full_legal_name'])) {
                $this->addText($dom, $reg, $ns, 'full_legal_name', trim((string) $seller['full_legal_name']));
            }
            if ($krs !== '') {
                $this->addText($dom, $reg, $ns, 'krs', $krs);
            }
            if ($regon !== '') {
                $this->addText($dom, $reg, $ns, 'regon', $regon);
            }
            if ($bdo !== '') {
                $this->addText($dom, $reg, $ns, 'bdo', $bdo);
            }
        }
    }

    /** @param array<string, mixed> $invoice */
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

    /** @return array<int|string, mixed> */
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

    /** @param array<string, mixed> $partyData */
    private function appendAddressNode(
        DOMDocument $dom,
        DOMElement $parent,
        string $ns,
        array $partyData,
        bool $alwaysEmit,
    ): void {
        $line1 = trim((string) ($partyData[self::ADDRESS_L1_KEY] ?? ''));
        if (!$alwaysEmit && $line1 === '') {
            return;
        }
        $addr = $this->addChild($dom, $parent, $ns, self::ADDRESS_KEY);
        $country = strtoupper(trim((string) ($partyData[self::COUNTRY_CODE_KEY] ?? '')));
        $this->addText($dom, $addr, $ns, self::COUNTRY_CODE_KEY, $country);
        $this->addText($dom, $addr, $ns, self::ADDRESS_L1_KEY, $line1);
        if (!empty($partyData[self::ADDRESS_L2_KEY])) {
            $this->addText($dom, $addr, $ns, self::ADDRESS_L2_KEY, trim((string) $partyData[self::ADDRESS_L2_KEY]));
        }
        if (!empty($partyData['gln'])) {
            $this->addText($dom, $addr, $ns, 'gln', trim((string) $partyData['gln']));
        }
    }

    /** @param array<string, mixed> $partyData */
    private function appendContactData(
        DOMDocument $dom,
        DOMElement $parent,
        string $ns,
        array $partyData,
        bool $isAuthorized,
    ): void {
        $email = trim((string) ($partyData['email'] ?? ''));
        $phone = mb_substr(trim((string) ($partyData['phone'] ?? '')), 0, 16, 'UTF-8');
        if ($email === '' && $phone === '') {
            return;
        }
        $cnt = $this->addChild($dom, $parent, $ns, 'contact_data');
        if ($email !== '') {
            $this->addText($dom, $cnt, $ns, $isAuthorized ? 'authorized_email' : 'email', $email);
        }
        if ($phone !== '') {
            $this->addText($dom, $cnt, $ns, $isAuthorized ? 'authorized_phone' : 'phone', $phone);
        }
    }

    /** @param array<string, mixed> $data */
    private function appendPolymorphicIdentifier(
        DOMDocument $dom,
        DOMElement $ident,
        string $ns,
        array $data,
        BuyerEntityType $buyerType,
        bool $allowInternalId,
    ): void {
        $internalId = trim((string) ($data['internal_id'] ?? ''));
        $nip = $this->cleanNip((string) ($data['nip'] ?? ''));
        $euVat = trim((string) ($data['eu_vat_id'] ?? ''));
        $foreignId = trim((string) ($data['foreign_tax_id'] ?? ''));

        if ($allowInternalId && $internalId !== '') {
            $this->addText($dom, $ident, $ns, 'internal_id', $internalId);
        } elseif ($buyerType === BuyerEntityType::Person && $nip === '' && $euVat === '' && $foreignId === '') {
            $this->addText($dom, $ident, $ns, 'no_tax_id', '1');
        } elseif ($euVat !== '' && !empty($data['eu_code'])) {
            $this->addText($dom, $ident, $ns, 'eu_code', strtoupper(trim((string) $data['eu_code'])));
            $this->addText($dom, $ident, $ns, 'eu_vat_id', $euVat);
        } elseif ($nip !== '') {
            $this->addText($dom, $ident, $ns, 'nip', $nip);
        } elseif ($foreignId !== '') {
            if (!empty($data[self::COUNTRY_CODE_KEY])) {
                $country = strtoupper(trim((string) $data[self::COUNTRY_CODE_KEY]));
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
