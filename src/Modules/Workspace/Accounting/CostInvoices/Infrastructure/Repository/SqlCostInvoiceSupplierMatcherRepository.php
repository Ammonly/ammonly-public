<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\CostInvoices\Domain\Service\CostInvoiceDeduplicationKeyBuilder;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Shared\Domain\Validation\IbanValidator;
use App\Shared\Domain\Validation\TaxIdentifierValidator;
use PDO;

/**
 * Matches or 1-click creates `#96 suppliers` and `#110 bank_accounts` for inbound `#72 cost_invoices`,
 * evaluating Polish MF VAT White List vs foreign IBAN status without false-positive alerts on EU suppliers.
 */
final readonly class SqlCostInvoiceSupplierMatcherRepository
{
    private string $prefix;

    public function __construct(
        private PDO $pdo,
        private ?PermissionGuard $permissionGuard = null,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? AppTier::workspace()->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
    }

    /**
     * Resolves existing `supplier_id`, `supplier_bank_account_id`, and `whitelist_status` for an extracted draft.
     *
     * @return array{
     *     supplier_id: ?int,
     *     supplier_bank_account_id: ?int,
     *     whitelist_status: string,
     *     whitelist_warning: bool
     * }
     */
    public function matchExistingSupplierAndBank(string $sellerTaxId, ?string $sellerIban): array
    {
        $supplierId = $this->findSupplierIdByTaxId($sellerTaxId);
        [$bankId, $wlStatus] = $this->findBankAccountAndStatus($sellerIban, $supplierId);
        $isPolishSeller = $this->looksLikePolishTaxpayer($sellerTaxId, $sellerIban);
        $wlWarning = $isPolishSeller
            && $sellerIban !== null
            && trim($sellerIban) !== ''
            && in_array($wlStatus, ['not_listed', 'not_checked'], true);

        return [
            'supplier_id' => $supplierId,
            'supplier_bank_account_id' => $bankId,
            'whitelist_status' => $wlStatus,
            'whitelist_warning' => $wlWarning,
        ];
    }

    /**
     * One-click supplier creation & linking from an existing `#72 cost_invoices` record (`POST .../create-supplier`).
     *
     * @return array{supplier_id: int, supplier_name: string, bank_account_id: ?int, created_new: bool}
     */
    public function createAndLinkSupplierFromCostInvoice(int $costInvoiceId, PermissionContext $context): array
    {
        $this->assertCreateSupplierAuthorized($context);
        $invTable = $this->prefix . 'mod_cost_invoices_records';
        $invCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $invTable);
        if ($invCols === []) {
            throw RecordNotFoundException::forId('cost_invoices', $costInvoiceId);
        }
        $select = implode(', ', array_map(static fn(string $c): string => "`{$c}`", array_keys($invCols)));
        $stmt = $this->pdo->prepare("SELECT {$select} FROM `{$invTable}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $costInvoiceId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($invoice) || (isset($invoice['special_access']) && (int) $invoice['special_access'] !== 1)) {
            throw RecordNotFoundException::forId('cost_invoices', $costInvoiceId);
        }
        InvoiceRecordAuthorizationGuard::assertRecordAccessible(
            $invoice,
            'cost_invoices',
            $context,
            $this->permissionGuard,
            'write'
        );

        $taxId = trim((string) ($invoice['seller_nip'] ?? ''));
        $fallbackName = 'Supplier ' . ($taxId !== '' ? $taxId : '#' . $costInvoiceId);
        $sellerName = trim((string) ($invoice['seller_name'] ?? '')) ?: $fallbackName;
        $iban = trim((string) ($invoice['seller_iban'] ?? '')) ?: null;

        $existingSupplierId = $this->findSupplierIdByTaxId($taxId);
        $createdNew = false;
        $supplierId = $existingSupplierId;
        if ($supplierId === null) {
            $supplierId = $this->insertNewSupplierRecord($sellerName, $taxId, $invoice, max(1, $context->actorUserId));
            $createdNew = true;
        }
        $bankId = $this->ensureSupplierBankAccount($supplierId, $sellerName, $iban, max(1, $context->actorUserId));
        $this->linkSupplierOnCostInvoice($costInvoiceId, $supplierId, $bankId, $invCols);

        return [
            'supplier_id' => $supplierId,
            'supplier_name' => $sellerName,
            'bank_account_id' => $bankId,
            'created_new' => $createdNew,
        ];
    }

    public function findSupplierIdByTaxId(string $rawTaxId): ?int
    {
        $norm = CostInvoiceDeduplicationKeyBuilder::normalizeSellerTaxId($rawTaxId);
        $supTable = $this->prefix . 'mod_suppliers_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $supTable);
        if ($norm === '' || !isset($cols['tax_identifier'])) {
            return null;
        }
        $whereAccess = isset($cols['special_access']) ? '`special_access` = 1 AND ' : '';
        $sql = "SELECT `id` FROM `{$supTable}` WHERE {$whereAccess}"
            . "REPLACE(REPLACE(UPPER(`tax_identifier`), '-', ''), ' ', '') IN (:norm, :plnorm) LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':norm' => $norm, ':plnorm' => 'PL' . $norm]);
        $found = $stmt->fetchColumn();

        return $found !== false ? (int) $found : null;
    }

    /** @return array{0: ?int, 1: string} */
    private function findBankAccountAndStatus(?string $rawIban, ?int $supplierId): array
    {
        $normIban = IbanValidator::normalize((string) $rawIban);
        if ($normIban === '') {
            return [null, 'not_provided'];
        }
        $isForeign = !str_starts_with($normIban, 'PL') && preg_match('/^[A-Z]{2}/', $normIban) === 1;
        $defaultStatus = $isForeign ? 'foreign_account' : 'not_checked';

        $bnkTable = $this->prefix . 'mod_bank_accounts_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $bnkTable);
        if (!isset($cols['account_number_iban'])) {
            return [null, $defaultStatus];
        }
        $accessSql = isset($cols['special_access']) ? '`special_access` = 1 AND ' : '';
        $orderSql = ($supplierId !== null && isset($cols['supplier_id']))
            ? ' ORDER BY CASE WHEN `supplier_id` = :sid THEN 0 ELSE 1 END ASC, `id` ASC'
            : ' ORDER BY `id` ASC';
        $wlCol = isset($cols['whitelist_status']) ? ', `whitelist_status`' : '';
        $sql = "SELECT `id`{$wlCol} FROM `{$bnkTable}` WHERE {$accessSql}"
            . "REPLACE(UPPER(`account_number_iban`), ' ', '') = :iban{$orderSql} LIMIT 1";
        $params = [':iban' => $normIban];
        if ($supplierId !== null && isset($cols['supplier_id'])) {
            $params[':sid'] = $supplierId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row)
            ? [(int) $row['id'], (string) ($row['whitelist_status'] ?? $defaultStatus)]
            : [null, $defaultStatus];
    }

    private function looksLikePolishTaxpayer(string $sellerTaxId, ?string $sellerIban): bool
    {
        $normTax = CostInvoiceDeduplicationKeyBuilder::normalizeSellerTaxId($sellerTaxId);
        if (preg_match('/^\d{10}$/', $normTax) === 1 && TaxIdentifierValidator::isValidPolishNip($normTax)) {
            return true;
        }
        $normIban = IbanValidator::normalize((string) $sellerIban);

        return str_starts_with($normIban, 'PL');
    }

    private function assertCreateSupplierAuthorized(PermissionContext $context): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw PermissionDeniedException::superuserRequired('suppliers');
        }
        $canEditInv = $this->permissionGuard->canAction($context, 'edit', 'cost_invoices')
            || $this->permissionGuard->canAction($context, 'create', 'cost_invoices');
        $canCreateSup = $this->permissionGuard->canAction($context, 'create', 'suppliers');
        if (!$canEditInv || !$canCreateSup) {
            throw PermissionDeniedException::superuserRequired('suppliers');
        }
    }

    /** @param array<string, mixed> $invoice */
    private function insertNewSupplierRecord(string $name, string $taxId, array $invoice, int $actorId): int
    {
        $supTable = $this->prefix . 'mod_suppliers_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $supTable);
        [$address, $country] = $this->extractSellerAddressAndCountry($invoice, $taxId);
        $slugBase = strtolower(trim((string) preg_replace('/[^a-zA-Z\d]+/', '-', $name), '-')) ?: 'supplier';
        $slug = substr($slugBase, 0, 96) . '-' . strtolower(bin2hex(random_bytes(3)));
        $cleanTax = strtoupper((string) preg_replace('/[^A-Za-z\d]/', '', $taxId));
        $taxKind = 'none';
        if ($cleanTax !== '') {
            $taxKind = preg_match('/^(?:PL)?\d{10}$/', $cleanTax) === 1 ? 'nip' : 'eu_vat';
        }

        $candidate = [
            'name' => mb_substr($name, 0, 255, 'UTF-8'),
            'slug' => $slug,
            'tax_identifier' => $cleanTax !== '' ? $cleanTax : null,
            'tax_identifier_kind' => $taxKind,
            'postal_address' => $address,
            'country_code' => $country,
            'status' => 'active',
            'is_public' => 0,
            'special_access' => 1,
            'created_by' => $actorId,
            'owner' => $actorId,
        ];

        return $this->insertFilteredRow($supTable, $cols, $candidate);
    }

    private function ensureSupplierBankAccount(int $supplierId, string $name, ?string $rawIban, int $actorId): ?int
    {
        $normIban = IbanValidator::normalize((string) $rawIban);
        if ($normIban === '' || !IbanValidator::isValid($normIban)) {
            return null;
        }
        [$existingId] = $this->findBankAccountAndStatus($normIban, $supplierId);
        if ($existingId !== null) {
            return $existingId;
        }
        $bnkTable = $this->prefix . 'mod_bank_accounts_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $bnkTable);
        $whitelist = str_starts_with($normIban, 'PL') ? 'not_checked' : 'foreign_account';
        $id = 0;
        if ($cols !== []) {
            $id = $this->insertFilteredRow($bnkTable, $cols, [
                'account_label' => mb_substr($name . ' (' . substr($normIban, -4) . ')', 0, 160, 'UTF-8'),
                'owner_type' => 'supplier',
                'supplier_id' => $supplierId,
                'account_number_iban' => $normIban,
                'whitelist_status' => $whitelist,
                'is_default' => 1,
                'special_access' => 1,
                'created_by' => $actorId,
                'owner' => $actorId,
            ]);
        }

        return $id > 0 ? $id : null;
    }

    /** @param array<string, mixed> $invCols */
    private function linkSupplierOnCostInvoice(int $invId, int $supId, ?int $bankId, array $invCols): void
    {
        $sets = [];
        $params = [':id' => $invId];
        if (isset($invCols['supplier_id'])) {
            $sets[] = '`supplier_id` = :sid';
            $params[':sid'] = $supId;
        }
        if ($bankId !== null && isset($invCols['supplier_bank_account_id'])) {
            $sets[] = '`supplier_bank_account_id` = :bid';
            $params[':bid'] = $bankId;
        }
        if ($sets !== []) {
            $table = $this->prefix . 'mod_cost_invoices_records';
            $this->pdo->prepare(sprintf('UPDATE `%s` SET %s WHERE `id` = :id', $table, implode(', ', $sets)))
                ->execute($params);
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array{0: ?string, 1: ?string}
     */
    private function extractSellerAddressAndCountry(array $invoice, string $taxId): array
    {
        $rawParties = $invoice['parsed_parties_json'] ?? null;
        $parties = is_string($rawParties) && $rawParties !== '' ? json_decode($rawParties, true) : null;
        $seller = is_array($parties['seller'] ?? null) ? $parties['seller'] : [];
        $addr = trim((string) ($seller['address_line_1'] ?? ''));
        $country = strtoupper(trim((string) ($seller['country_code'] ?? '')));
        if ($country === '' && preg_match('/^([A-Z]{2})/', strtoupper($taxId), $m) === 1) {
            $country = $m[1];
        }

        return [$addr !== '' ? $addr : null, strlen($country) === 2 ? $country : null];
    }

    /**
     * @param array<string, mixed> $liveCols
     * @param array<string, mixed> $values
     */
    private function insertFilteredRow(string $table, array $liveCols, array $values): int
    {
        $filtered = $liveCols !== [] ? array_intersect_key($values, $liveCols) : $values;
        if ($filtered === []) {
            return 0;
        }
        $cols = [];
        $phs = [];
        $params = [];
        foreach ($filtered as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $cols[] = "`{$col}`";
            $phs[] = ":{$col}";
            $params[":{$col}"] = $val;
        }
        $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', $phs));
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }
}
