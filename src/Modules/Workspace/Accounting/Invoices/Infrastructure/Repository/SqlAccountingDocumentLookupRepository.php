<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * SQL lookup & offline stub persistence adapter for KSeF QR code verification and Proforma/Cost visualizations.
 */
final readonly class SqlAccountingDocumentLookupRepository
{
    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? AppTier::workspace()->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /** @return array<string, mixed>|null */
    public function findRecordById(string $moduleTableSuffix, int $id): ?array
    {
        $table = $this->prefix . $moduleTableSuffix;
        SqlIdentifierValidator::assertIdentifier($table);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($id <= 0 || $cols === []) {
            return null;
        }
        $select = implode(', ', array_map(static fn(string $c): string => "`{$c}`", array_keys($cols)));
        $accessSql = isset($cols['special_access']) ? ' AND `special_access` != 3' : '';
        $stmt = $this->pdo->prepare("SELECT {$select} FROM `{$table}` WHERE `id` = :id{$accessSql} LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function findInventoryLines(string $inventoryTableSuffix, int $recordId): array
    {
        $table = $this->prefix . $inventoryTableSuffix;
        SqlIdentifierValidator::assertIdentifier($table);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($cols === []) {
            return [];
        }
        $select = implode(', ', array_map(static fn(string $c): string => "`{$c}`", array_keys($cols)));
        $order = isset($cols['sort_order']) ? ' ORDER BY `sort_order` ASC, `id` ASC' : ' ORDER BY `id` ASC';
        $stmt = $this->pdo->prepare("SELECT {$select} FROM `{$table}` WHERE `record_id` = :rid{$order}");
        $stmt->execute([':rid' => $recordId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findSalesInvoiceBySha256Hex(string $shaHex): ?array
    {
        $salesTable = $this->prefix . 'mod_invoices_records';
        if (!isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $salesTable)['ksef_xml_sha256'])) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `invoice_number`, `ksef_number`, `grand_total`, `currency`, `owner`, `created_by`, "
            . "`is_shared`, `special_access` FROM `{$salesTable}` "
            . 'WHERE LOWER(`ksef_xml_sha256`) = :hex AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':hex' => strtolower($shaHex)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findCostInvoiceByDigest(string $shaHex, string $shaB64Url): ?array
    {
        $costTable = $this->prefix . 'mod_cost_invoices_records';
        $costCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $costTable);
        if (!isset($costCols['xml_sha256_hex'])) {
            return null;
        }
        $b64Clause = isset($costCols['expected_xml_sha256']) ? ' OR `expected_xml_sha256` = :b64' : '';
        $params = [':hex' => strtolower($shaHex)];
        if ($b64Clause !== '') {
            $params[':b64'] = $shaB64Url;
        }
        $qrCol = isset($costCols['qr_verification_status']) ? '`qr_verification_status`, ' : '';
        $accessCol = isset($costCols['special_access']) ? '`special_access` = 1 AND ' : '';
        $sql = "SELECT `id`, `invoice_number`, `ksef_number`, `grand_total`, `currency`, {$qrCol}`is_shared` "
            . "FROM `{$costTable}` WHERE {$accessCol}(LOWER(`xml_sha256_hex`) = :hex{$b64Clause}) LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $values */
    public function insertOfflineCostInvoiceStub(array $values): int
    {
        $table = $this->prefix . 'mod_cost_invoices_records';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $filtered = $liveCols !== [] ? array_intersect_key($values, $liveCols) : $values;
        $cols = array_map(static fn(string $c): string => "`{$c}`", array_keys($filtered));
        $phs = array_map(static fn(string $c): string => ":{$c}", array_keys($filtered));
        $params = [];
        foreach ($filtered as $k => $v) {
            $params[":{$k}"] = $v;
        }
        $this->pdo->prepare(
            sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', $phs))
        )->execute($params);

        return (int) $this->pdo->lastInsertId();
    }
}
