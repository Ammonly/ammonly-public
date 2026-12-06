<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Infrastructure\Ksef\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Invoices\Application\Service\Fa3XmlParserService;
use App\Modules\User\Invoices\Application\Service\Fa3XsdValidatorService;
use DateTimeImmutable;
use PDO;
use PDOException;

/**
 * Persists KSeF Subject2 inbound purchase/cost FA(3) XML documents into `#72 c_mod_cost_invoices_records`.
 */
final readonly class KsefPurchaseInvoiceImporter
{
    public function __construct(
        private ?PDO $pdo = null,
        private Fa3XmlParserService $xmlParser = new Fa3XmlParserService(),
        private Fa3XsdValidatorService $xsdValidator = new Fa3XsdValidatorService(),
    ) {
    }

    /**
     * Imports a single Subject2 FA(3) invoice entry if not already imported by `ksef_number`.
     *
     * @param array<string, mixed> $entry
     */
    public function importIfNew(array $entry): bool
    {
        $crmPrefix = AppTier::crm()->prefix();
        if ($this->pdo === null) {
            return false;
        }
        $ksefNo = trim((string) ($entry['ksef_number'] ?? ''));
        if ($ksefNo !== '' && $this->existsByKsefNumber($ksefNo)) {
            return false;
        }

        $xml = (string) ($entry['fa3_xml'] ?? '');
        $this->xsdValidator->assertValidXml($xml);
        $parsed = $this->xmlParser->parse($xml);
        $sellerNip = (string) ($parsed['seller']['nip'] ?? ($entry['seller_nip'] ?? ''));
        $supplierId = $this->matchSupplierIdByNip($sellerNip);
        $internalNo = 'CINV/' . date('Y') . '/' . strtoupper(bin2hex(random_bytes(3)));
        $partiesJson = json_encode(
            ['seller' => $parsed['seller'], 'buyer' => $parsed['buyer']],
            JSON_THROW_ON_ERROR
        );

        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$crmPrefix}mod_cost_invoices_records` "
            . '(`internal_number`, `invoice_number`, `ksef_number`, `invoice_kind`, `invoice_status`, '
            . '`seller_nip`, `seller_name`, `supplier_id`, `issue_date`, `sale_date`, `received_at`, '
            . '`currency`, `exchange_rate`, `grand_total`, `is_split_payment_p18a`, `fa3_xml`, `xml_sha256_hex`, '
            . '`parsed_parties_json`, `parsed_lines_json`, `is_shared`) '
            . 'VALUES (:ino, :inv, :kno, :kind, :st, :snip, :sname, :sup, :idate, :sdate, :rcvd, '
            . ':cur, :rate, :gross, :mpp, :xml, :sha, :parties, :lines, 0)'
        );
        $stmt->execute([
            ':ino' => $internalNo,
            ':inv' => (string) ($parsed['invoice_number'] ?? 'EXTERNAL'),
            ':kno' => $ksefNo !== '' ? $ksefNo : null,
            ':kind' => (string) ($parsed['invoice_kind'] ?? 'VAT'),
            ':st' => 'verification',
            ':snip' => $sellerNip,
            ':sname' => (string) ($parsed['seller']['name'] ?? ($entry['seller_name'] ?? 'Supplier')),
            ':sup' => $supplierId,
            ':idate' => (string) ($parsed['issue_date'] ?: date('Y-m-d')),
            ':sdate' => $parsed['sale_date'] !== '' ? $parsed['sale_date'] : null,
            ':rcvd' => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
            ':cur' => (string) ($parsed['currency'] ?? 'PLN'),
            ':rate' => (string) ($parsed['exchange_rate'] ?? '1.000000'),
            ':gross' => (string) ($parsed['grand_total'] ?? '0.00'),
            ':mpp' => !empty($parsed['is_split_payment_p18a']) ? 1 : 0,
            ':xml' => $xml,
            ':sha' => hash('sha256', $xml),
            ':parties' => $partiesJson,
            ':lines' => json_encode($parsed['lines'], JSON_THROW_ON_ERROR),
        ]);

        return true;
    }

    private function existsByKsefNumber(string $ksefNo): bool
    {
        $crmPrefix = AppTier::crm()->prefix();
        if ($this->pdo === null) {
            return false;
        }
        $chk = $this->pdo->prepare(
            "SELECT `id` FROM `{$crmPrefix}mod_cost_invoices_records` WHERE `ksef_number` = :k LIMIT 1"
        );
        $chk->execute([':k' => $ksefNo]);

        return $chk->fetchColumn() !== false;
    }

    private function matchSupplierIdByNip(string $nip): ?int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $normalized = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]/', '', $nip)));
        $digitsOnly = (string) preg_replace('/^[A-Z]{2}/', '', $normalized);
        if ($this->pdo === null || $digitsOnly === '') {
            return null;
        }
        $supplierId = null;
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM `{$crmPrefix}mod_suppliers_records` "
                . 'WHERE `special_access` = 1 '
                . 'AND REPLACE(REPLACE(UPPER(`tax_identifier`), \'-\', \'\'), \' \', \'\') IN (:nip, :norm) LIMIT 1'
            );
            $stmt->execute([':nip' => $digitsOnly, ':norm' => $normalized]);
            $found = $stmt->fetchColumn();
            $supplierId = $found !== false ? (int) $found : null;
        } catch (PDOException $e) {
            error_log('[KsefPurchaseInvoiceImporter] Supplier lookup skipped: ' . $e->getMessage());
        }

        return $supplierId;
    }
}
