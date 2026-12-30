<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\CostInvoices\Domain\Service\CostInvoiceDeduplicationKeyBuilder;
use PDO;

/**
 * Enforces 4-layer transactional duplicate detection (`source_file_sha256`, `ksef_number` / `xml_sha256_hex`,
 * canonical `dedup_business_key` + legacy normalized NIP/Number fallback, and soft similarity detection)
 * with BOLA-safe duplicate disclosure.
 */
final readonly class SqlCostInvoiceDeduplicationRepository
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
     * Layer 1: Checks whether the exact binary file SHA-256 was already imported into an active cost invoice.
     *
     * @return array<string, mixed>|null
     */
    public function findDuplicateByFileSha256(
        string $fileSha256,
        ?PermissionContext $context = null,
        bool $forUpdate = false,
    ): ?array {
        $clean = strtolower(trim($fileSha256));
        $cols = $this->liveColumns();
        if ($clean === '' || !isset($cols['source_file_sha256'])) {
            return null;
        }
        $sql = sprintf(
            'SELECT %s FROM `%s` WHERE `source_file_sha256` = :sha AND %s LIMIT 1%s',
            $this->selectProjection($cols),
            $this->tableName(),
            $this->activeWherePredicate($cols),
            $this->lockSuffix($forUpdate)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':sha' => $clean]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->formatDuplicateMatch($row, 'exact_file_sha256', $context) : null;
    }

    /**
     * Layers 2 & 3: Checks KSeF number, XML SHA-256, canonical `dedup_business_key`, and normalized NIP + Invoice No.
     *
     * @param array<string, mixed> $candidate
     * @return array<string, mixed>|null
     */
    public function findDuplicateForCandidate(
        array $candidate,
        ?PermissionContext $context = null,
        ?int $excludeRecordId = null,
        bool $forUpdate = false,
    ): ?array {
        $cols = $this->liveColumns();
        if ($cols === []) {
            return null;
        }
        $ksefHit = $this->findByKsefOrXmlHash($candidate, $cols, $excludeRecordId, $forUpdate);
        if ($ksefHit !== null) {
            return $this->formatDuplicateMatch($ksefHit['row'], $ksefHit['reason'], $context);
        }

        $businessHit = $this->findByBusinessIdentity($candidate, $cols, $excludeRecordId, $forUpdate);

        return $businessHit !== null
            ? $this->formatDuplicateMatch($businessHit, 'business_key_seller_and_number', $context)
            : null;
    }

    /**
     * Layer 4: Detects soft similarity (same normalized seller tax ID, issue date, currency, and gross amount).
     */
    public function findPotentialSoftDuplicateId(array $candidate, ?int $excludeRecordId = null): ?int
    {
        $cols = $this->liveColumns();
        $normTax = CostInvoiceDeduplicationKeyBuilder::normalizeSellerTaxId((string) ($candidate['seller_nip'] ?? ''));
        $issueDate = trim((string) ($candidate['issue_date'] ?? ''));
        $gross = trim((string) ($candidate['grand_total'] ?? ''));
        if ($cols === [] || $normTax === '' || $issueDate === '' || $gross === '' || (float) $gross <= 0.0) {
            return null;
        }
        $plTax = 'PL' . $normTax;
        $exclSql = ($excludeRecordId !== null && $excludeRecordId > 0) ? ' AND `id` != :excl' : '';
        $sql = sprintf(
            'SELECT `id` FROM `%s` WHERE %s AND `issue_date` = :dt AND `grand_total` = :gr '
            . "AND REPLACE(REPLACE(UPPER(`seller_nip`), '-', ''), ' ', '') IN (:tax, :pltax)%s LIMIT 1",
            $this->tableName(),
            $this->activeWherePredicate($cols),
            $exclSql
        );
        $params = [':dt' => $issueDate, ':gr' => $gross, ':tax' => $normTax, ':pltax' => $plTax];
        if ($excludeRecordId !== null && $excludeRecordId > 0) {
            $params[':excl'] = $excludeRecordId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $found = $stmt->fetchColumn();

        return $found !== false ? (int) $found : null;
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $cols
     * @return array{row: array<string, mixed>, reason: string}|null
     */
    private function findByKsefOrXmlHash(
        array $candidate,
        array $cols,
        ?int $excludeId,
        bool $forUpdate,
    ): ?array {
        $ksefNo = trim((string) ($candidate['ksef_number'] ?? ''));
        if ($ksefNo !== '' && isset($cols['ksef_number'])) {
            $row = $this->querySingleRow($cols, '`ksef_number` = :val', [':val' => $ksefNo], $excludeId, $forUpdate);
            if ($row !== null) {
                return ['row' => $row, 'reason' => 'ksef_number'];
            }
        }
        $xmlSha = strtolower(trim((string) ($candidate['xml_sha256_hex'] ?? '')));
        if ($xmlSha !== '' && isset($cols['xml_sha256_hex'])) {
            $statusPred = isset($cols['invoice_status'])
                ? " AND `invoice_status` != 'awaiting_seller_offline_upload'"
                : '';
            $row = $this->querySingleRow(
                $cols, 'LOWER(`xml_sha256_hex`) = :val' . $statusPred, [':val' => $xmlSha], $excludeId, $forUpdate
            );
            if ($row !== null) {
                return ['row' => $row, 'reason' => 'xml_sha256_digest'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $cols
     * @return array<string, mixed>|null
     */
    private function findByBusinessIdentity(
        array $candidate,
        array $cols,
        ?int $excludeId,
        bool $forUpdate,
    ): ?array {
        $bKey = trim((string) ($candidate['dedup_business_key'] ?? ''));
        if ($bKey === '') {
            $bKey = (string) CostInvoiceDeduplicationKeyBuilder::buildBusinessKey(
                (string) ($candidate['seller_nip'] ?? ''),
                (string) ($candidate['invoice_number'] ?? ''),
                (string) ($candidate['invoice_kind'] ?? 'VAT'),
                (string) ($candidate['seller_name'] ?? ''),
                (string) ($candidate['issue_date'] ?? ''),
                (string) ($candidate['grand_total'] ?? '')
            );
        }
        if ($bKey !== '' && isset($cols['dedup_business_key'])) {
            $hit = $this->querySingleRow(
                $cols,
                '`dedup_business_key` = :val',
                [':val' => $bKey],
                $excludeId,
                $forUpdate
            );
            if ($hit !== null) {
                return $hit;
            }
        }

        $normTax = CostInvoiceDeduplicationKeyBuilder::normalizeSellerTaxId(
            (string) ($candidate['seller_nip'] ?? '')
        );
        $normNo = CostInvoiceDeduplicationKeyBuilder::normalizeInvoiceNumber(
            (string) ($candidate['invoice_number'] ?? '')
        );
        if ($normTax === '' || $normNo === '') {
            return null;
        }
        $pred = "REPLACE(REPLACE(UPPER(`seller_nip`), '-', ''), ' ', '') IN (:tax, :pltax) "
            . "AND REPLACE(UPPER(TRIM(`invoice_number`)), ' ', '') = :invno";
        $params = [':tax' => $normTax, ':pltax' => 'PL' . $normTax, ':invno' => str_replace(' ', '', $normNo)];

        return $this->querySingleRow($cols, $pred, $params, $excludeId, $forUpdate);
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function querySingleRow(
        array $cols,
        string $predicate,
        array $params,
        ?int $excludeId,
        bool $forUpdate,
    ): ?array {
        $exclSql = ($excludeId !== null && $excludeId > 0) ? ' AND `id` != :_excl' : '';
        if ($excludeId !== null && $excludeId > 0) {
            $params[':_excl'] = $excludeId;
        }
        $sql = sprintf(
            'SELECT %s FROM `%s` WHERE %s AND (%s)%s LIMIT 1%s',
            $this->selectProjection($cols),
            $this->tableName(),
            $this->activeWherePredicate($cols),
            $predicate,
            $exclSql,
            $this->lockSuffix($forUpdate)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Formats duplicate information while strictly preventing BOLA record disclosure to unauthorized principals.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatDuplicateMatch(array $row, string $reason, ?PermissionContext $context): array
    {
        $canRead = $context === null || $this->permissionGuard === null
            || $this->permissionGuard->canRecord($context, $row + ['module_name' => 'cost_invoices'], 'read');
        if (!$canRead) {
            return [
                'is_duplicate' => true,
                'reason' => $reason,
                'restricted' => true,
                'existing_id' => null,
                'message' => 'This purchase invoice is already registered in the workspace.',
            ];
        }
        $id = (int) ($row['id'] ?? 0);
        $src = (string) ($row['acquisition_source'] ?? 'manual_upload');

        return [
            'is_duplicate' => true,
            'reason' => $reason,
            'restricted' => false,
            'existing_id' => $id,
            'internal_number' => (string) ($row['internal_number'] ?? ''),
            'invoice_number' => (string) ($row['invoice_number'] ?? ''),
            'ksef_number' => $row['ksef_number'] ?? null,
            'acquisition_source' => $src,
            'existing_url' => $id > 0 ? '/cost-invoices/' . $id : null,
            'message' => sprintf(
                'Duplicate skipped: invoice "%s" already exists as %s (%s).',
                (string) ($row['invoice_number'] ?? '#' . $id),
                (string) ($row['internal_number'] ?? '#' . $id),
                $src
            ),
        ];
    }

    private function tableName(): string
    {
        return $this->prefix . 'mod_cost_invoices_records';
    }

    /** @return array<string, mixed> */
    private function liveColumns(): array
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tableName());
    }

    /** @param array<string, mixed> $cols */
    private function selectProjection(array $cols): string
    {
        $wanted = [
            'id', 'internal_number', 'invoice_number', 'ksef_number', 'acquisition_source',
            'owner', 'created_by', 'is_shared', 'shared_with', 'structure_id', 'company_id', 'special_access',
        ];
        $present = array_values(array_filter($wanted, static fn(string $c): bool => isset($cols[$c])));

        return implode(', ', array_map(static fn(string $c): string => "`{$c}`", $present));
    }

    /** @param array<string, mixed> $cols */
    private function activeWherePredicate(array $cols): string
    {
        $parts = ['1=1'];
        if (isset($cols['special_access'])) {
            $parts[] = '`special_access` = 1';
        }
        if (isset($cols['invoice_status'])) {
            $parts[] = "`invoice_status` != 'cancelled'";
        }

        return implode(' AND ', $parts);
    }

    private function lockSuffix(bool $forUpdate): string
    {
        if (!$forUpdate || !$this->pdo->inTransaction()) {
            return '';
        }

        return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite' ? '' : ' FOR UPDATE';
    }
}
