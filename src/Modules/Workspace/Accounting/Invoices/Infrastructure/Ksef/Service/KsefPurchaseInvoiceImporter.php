<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\CostInvoices\Domain\Service\CostInvoiceDeduplicationKeyBuilder;
use App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository\SqlCostInvoiceSupplierMatcherRepository;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\Fa3XmlParserService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\Fa3XsdValidatorService;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security\KsefCryptographyService;
use DateTimeImmutable;
use PDO;

/**
 * Persists KSeF Subject2 / Subject3 inbound purchase FA(3) XML documents into `#72 c_mod_cost_invoices_records`
 * (and `c_mod_cost_invoices_line_items`), auto-hydrating any matching offline QR stub by `expected_xml_sha256`.
 */
final readonly class KsefPurchaseInvoiceImporter
{
    private string $crmPrefix;

    public function __construct(
        private ?PDO $pdo = null,
        private Fa3XmlParserService $xmlParser = new Fa3XmlParserService(),
        private Fa3XsdValidatorService $xsdValidator = new Fa3XsdValidatorService(),
        private KsefCryptographyService $crypto = new KsefCryptographyService(),
        ?string $crmPrefix = null,
    ) {
        $this->crmPrefix = $crmPrefix ?? AppTier::workspace()->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->crmPrefix, '_'));
    }

    /**
     * Imports a single inbound FA(3) invoice entry if not already imported by `ksef_number`,
     * or hydrates an existing `awaiting_seller_offline_upload` QR stub matching its SHA-256 digest.
     *
     * @param array<string, mixed> $entry
     */
    public function importIfNew(array $entry): bool
    {
        return $this->importAndResolveId($entry)['imported'];
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{imported: bool, cost_invoice_id: ?int, hydrated_offline_stub: bool}
     */
    public function importAndResolveId(array $entry): array
    {
        if ($this->pdo === null) {
            return ['imported' => false, 'cost_invoice_id' => null, 'hydrated_offline_stub' => false];
        }
        $ksefNo = trim((string) ($entry['ksef_number'] ?? ''));
        if ($ksefNo !== '') {
            $existingId = $this->findIdByKsefNumber($ksefNo);
            if ($existingId !== null) {
                return ['imported' => false, 'cost_invoice_id' => $existingId, 'hydrated_offline_stub' => false];
            }
        }

        $xml = (string) ($entry['fa3_xml'] ?? '');
        $this->xsdValidator->assertValidXml($xml);
        $parsed = $this->xmlParser->parse($xml);
        $shaHex = hash('sha256', $xml);
        $shaB64Url = $this->crypto->base64UrlEncode((string) hex2bin($shaHex));

        $sellerNip = (string) ($parsed['seller']['nip'] ?? ($entry['seller_nip'] ?? ''));
        $supplierId = $this->matchSupplierIdByNip($sellerNip);
        $values = $this->buildCostInvoiceColumnValues(
            $entry, $parsed, $xml, $shaHex, $shaB64Url, $sellerNip, $supplierId
        );
        $stubId = $this->findOfflineStubIdByDigest($shaHex, $shaB64Url)
            ?? $this->findPreImportedDuplicateId((string) ($values['dedup_business_key'] ?? ''), $shaHex);
        if ($stubId !== null) {
            $this->updateCostInvoiceRow($stubId, $values);
            $this->replaceCostInventoryLines($stubId, $parsed['lines'], (string) ($parsed['currency'] ?? ''));
            $result = ['imported' => true, 'cost_invoice_id' => $stubId, 'hydrated_offline_stub' => true];
        } else {
            $values['internal_number'] = 'CINV/' . date('Y') . '/' . strtoupper(bin2hex(random_bytes(3)));
            $newId = $this->insertCostInvoiceRow($values);
            if ($newId > 0) {
                $this->replaceCostInventoryLines($newId, $parsed['lines'], (string) ($parsed['currency'] ?? ''));
            }
            $result = [
                'imported' => $newId > 0,
                'cost_invoice_id' => $newId > 0 ? $newId : null,
                'hydrated_offline_stub' => false,
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $parsed
     * @return array<string, mixed>
     */
    private function buildCostInvoiceColumnValues(
        array $entry,
        array $parsed,
        string $xml,
        string $shaHex,
        string $shaB64Url,
        string $sellerNip,
        ?int $supplierId,
    ): array {
        $ksefNo = trim((string) ($entry['ksef_number'] ?? ''));
        $gross = (string) ($parsed['grand_total'] ?? '0.00');
        $partiesJson = json_encode(['seller' => $parsed['seller'], 'buyer' => $parsed['buyer']], JSON_THROW_ON_ERROR);

        return [
            'invoice_number' => (string) ($parsed['invoice_number'] ?? 'EXTERNAL'),
            'ksef_number' => $ksefNo !== '' ? $ksefNo : null,
            'ksef_subject_role' => (string) ($entry['subject_type'] ?? 'Subject2'),
            'invoice_kind' => (string) ($parsed['invoice_kind'] ?? 'VAT'),
            'invoice_status' => 'verification',
            'seller_nip' => $sellerNip,
            'seller_name' => (string) ($parsed['seller']['name'] ?? ($entry['seller_name'] ?? 'Supplier')),
            'supplier_id' => $supplierId,
            'issue_date' => (string) (($parsed['issue_date'] ?? '') !== '' ? $parsed['issue_date'] : date('Y-m-d')),
            'sale_date' => ($parsed['sale_date'] ?? '') !== '' ? $parsed['sale_date'] : null,
            'payment_due_date' => ($parsed['payment_due_date'] ?? '') !== '' ? $parsed['payment_due_date'] : null,
            'payment_method_code' => ($parsed['payment_method_code'] ?? '') !== ''
                ? $parsed['payment_method_code']
                : null,
            'bank_account_iban' => ($parsed['bank_account_iban'] ?? '') !== '' ? $parsed['bank_account_iban'] : null,
            'received_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
            'currency' => (string) ($parsed['currency'] ?? ''),
            'exchange_rate' => (string) ($parsed['exchange_rate'] ?? '1.000000'),
            'subtotal' => (string) ($parsed['subtotal'] ?? '0.00'),
            'tax_total' => (string) ($parsed['tax_total'] ?? '0.00'),
            'grand_total' => $gross,
            'remaining_amount' => $gross,
            'is_split_payment_p18a' => !empty($parsed['is_split_payment_p18a']) ? 1 : 0,
            'dedup_business_key' => CostInvoiceDeduplicationKeyBuilder::buildBusinessKey(
                $sellerNip,
                (string) ($parsed['invoice_number'] ?? ''),
                (string) ($parsed['invoice_kind'] ?? 'VAT'),
                (string) ($parsed['seller']['name'] ?? ''),
                (string) ($parsed['issue_date'] ?? ''),
                $gross
            ),
            'extraction_method' => 'ksef_api',
            'fa3_xml' => $xml,
            'xml_sha256_hex' => $shaHex,
            'expected_xml_sha256' => $shaB64Url,
            'qr_verification_status' => 'verified_matched',
            'parsed_parties_json' => $partiesJson,
            'parsed_lines_json' => json_encode($parsed['lines'], JSON_THROW_ON_ERROR),
            'is_shared' => 0,
        ];
    }

    /** @param array<string, mixed> $values */
    private function insertCostInvoiceRow(array $values): int
    {
        $table = $this->crmPrefix . 'mod_cost_invoices_records';
        $liveCols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        $filtered = $liveCols !== [] ? array_intersect_key($values, $liveCols) : $values;
        if ($this->pdo === null || $filtered === []) {
            return 0;
        }
        $cols = [];
        $placeholders = [];
        $params = [];
        foreach ($filtered as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $cols[] = "`{$col}`";
            $placeholders[] = ":{$col}";
            $params[":{$col}"] = $val;
        }
        $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', $placeholders));
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $values */
    private function updateCostInvoiceRow(int $id, array $values): void
    {
        $table = $this->crmPrefix . 'mod_cost_invoices_records';
        $liveCols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        $filtered = $liveCols !== [] ? array_intersect_key($values, $liveCols) : $values;
        if ($this->pdo === null || $filtered === []) {
            return;
        }
        $sets = [];
        $params = [':_id' => $id];
        foreach ($filtered as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $sets[] = "`{$col}` = :{$col}";
            $params[":{$col}"] = $val;
        }
        $this->pdo->prepare(sprintf('UPDATE `%s` SET %s WHERE `id` = :_id', $table, implode(', ', $sets)))
            ->execute($params);
    }

    /** @param list<array<string, mixed>> $lines */
    private function replaceCostInventoryLines(int $costInvoiceId, array $lines, string $currency): void
    {
        $invTable = $this->crmPrefix . 'mod_cost_invoices_line_items';
        $liveCols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $invTable) : [];
        if ($this->pdo === null || $liveCols === [] || $lines === []) {
            return;
        }
        $this->pdo->prepare("DELETE FROM `{$invTable}` WHERE `record_id` = :rid")->execute([':rid' => $costInvoiceId]);

        $firstCandidate = array_intersect_key(
            $this->buildCostInventoryLineCandidate($costInvoiceId, 0, $lines[0], $currency),
            $liveCols
        );
        $colKeys = array_keys($firstCandidate);
        if ($colKeys === []) {
            return;
        }
        $quotedCols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $colKeys));
        foreach (array_chunk($lines, 100, true) as $chunk) {
            $rowTuples = [];
            $params = [];
            foreach ($chunk as $idx => $line) {
                $candidate = $this->buildCostInventoryLineCandidate($costInvoiceId, $idx, $line, $currency);
                $phs = [];
                foreach ($colKeys as $col) {
                    $ph = ":p_{$idx}_{$col}";
                    $phs[] = $ph;
                    $params[$ph] = $candidate[$col] ?? null;
                }
                $rowTuples[] = '(' . implode(', ', $phs) . ')';
            }
            $this->pdo->prepare(
                sprintf('INSERT INTO `%s` (%s) VALUES %s', $invTable, $quotedCols, implode(', ', $rowTuples))
            )->execute($params);
        }
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function buildCostInventoryLineCandidate(
        int $costInvoiceId,
        int $idx,
        array $line,
        string $currency,
    ): array {
        return [
            'record_id' => $costInvoiceId,
            'item_name' => (string) ($line['item_name'] ?? 'Item'),
            'pkwiu' => $this->nonEmptyOrNull($line, 'pkwiu'),
            'cn_code' => $this->nonEmptyOrNull($line, 'cn_code'),
            'pkob' => $this->nonEmptyOrNull($line, 'pkob'),
            'gtin_ean' => $this->nonEmptyOrNull($line, 'gtin_ean'),
            'gtu_code' => $this->nonEmptyOrNull($line, 'gtu_code'),
            'is_mpp_annex15' => !empty($line['is_mpp_annex15']) ? 1 : 0,
            'calculation_basis' => (string) ($line['calculation_basis'] ?? 'net'),
            'is_before_correction' => !empty($line['is_before_correction']) ? 1 : 0,
            'currency' => $currency,
            'unit' => $this->nonEmptyOrDefault($line, 'unit', 'pcs'),
            'quantity' => $this->nonEmptyOrDefault($line, 'quantity', '1'),
            'unit_price' => $this->nonEmptyOrDefault($line, 'unit_price', '0.00'),
            'unit_price_gross' => $this->nonEmptyOrDefault($line, 'unit_price_gross', '0.00'),
            'net_amount' => $this->nonEmptyOrDefault($line, 'net_amount', '0.00'),
            'tax_percent' => $this->nonEmptyOrDefault($line, 'tax_percent', '0.00'),
            'tax_code' => $this->nonEmptyOrDefault($line, 'tax_code', ''),
            'tax_amount' => $this->nonEmptyOrDefault($line, 'tax_amount', '0.00'),
            'gross_amount' => $this->nonEmptyOrDefault($line, 'gross_amount', '0.00'),
            'sort_order' => ($idx + 1) * 10,
        ];
    }

    /** @param array<string, mixed> $bag */
    private function nonEmptyOrNull(array $bag, string $key): ?string
    {
        $val = isset($bag[$key]) ? trim((string) $bag[$key]) : '';

        return $val !== '' ? $val : null;
    }

    /** @param array<string, mixed> $bag */
    private function nonEmptyOrDefault(array $bag, string $key, string $default): string
    {
        $val = isset($bag[$key]) ? trim((string) $bag[$key]) : '';

        return $val !== '' ? $val : $default;
    }

    private function findIdByKsefNumber(string $ksefNo): ?int
    {
        if ($this->pdo === null) {
            return null;
        }
        $chk = $this->pdo->prepare(
            "SELECT `id` FROM `{$this->crmPrefix}mod_cost_invoices_records` WHERE `ksef_number` = :k LIMIT 1"
        );
        $chk->execute([':k' => $ksefNo]);
        $val = $chk->fetchColumn();

        return $val !== false ? (int) $val : null;
    }

    private function findPreImportedDuplicateId(string $businessKey, string $shaHex): ?int
    {
        $table = $this->crmPrefix . 'mod_cost_invoices_records';
        $liveCols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        if ($this->pdo === null || $liveCols === []) {
            return null;
        }
        $conds = [];
        $params = [];
        if ($businessKey !== '' && isset($liveCols['dedup_business_key'])) {
            $conds[] = '`dedup_business_key` = :bkey';
            $params[':bkey'] = $businessKey;
        }
        if ($shaHex !== '' && isset($liveCols['xml_sha256_hex'])) {
            $conds[] = 'LOWER(`xml_sha256_hex`) = :sha';
            $params[':sha'] = strtolower($shaHex);
        }
        if ($conds === []) {
            return null;
        }
        $access = isset($liveCols['special_access']) ? '`special_access` = 1 AND ' : '';
        $sql = sprintf(
            "SELECT `id` FROM `%s` WHERE %s`ksef_number` IS NULL AND (%s) LIMIT 1",
            $table,
            $access,
            implode(' OR ', $conds)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $found = $stmt->fetchColumn();

        return $found !== false ? (int) $found : null;
    }

    private function findOfflineStubIdByDigest(string $shaHex, string $shaB64Url): ?int
    {
        $table = $this->crmPrefix . 'mod_cost_invoices_records';
        $liveCols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        if ($this->pdo === null || !isset($liveCols['qr_verification_status'])) {
            return null;
        }
        $conds = [];
        $params = [];
        if (isset($liveCols['xml_sha256_hex'])) {
            $conds[] = 'LOWER(`xml_sha256_hex`) = :hex';
            $params[':hex'] = strtolower($shaHex);
        }
        if (isset($liveCols['expected_xml_sha256'])) {
            $conds[] = '`expected_xml_sha256` = :b64';
            $params[':b64'] = $shaB64Url;
        }
        if ($conds === []) {
            return null;
        }
        $sql = sprintf(
            "SELECT `id` FROM `%s` WHERE `ksef_number` IS NULL "
            . "AND `qr_verification_status` = 'awaiting_seller_offline_upload' AND (%s) LIMIT 1",
            $table,
            implode(' OR ', $conds)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
    }

    private function matchSupplierIdByNip(string $nip): ?int
    {
        if ($this->pdo === null || trim($nip) === '') {
            return null;
        }

        return (new SqlCostInvoiceSupplierMatcherRepository($this->pdo, null, $this->crmPrefix))
            ->findSupplierIdByTaxId($nip);
    }
}
