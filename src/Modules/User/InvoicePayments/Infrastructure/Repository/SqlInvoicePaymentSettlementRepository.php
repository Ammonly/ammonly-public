<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\InvoicePayments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Brick\Math\BigDecimal;
use PDO;

/**
 * SQL persistence adapter for CRM Invoice Payments (`#74`) M:M pivot allocations and balance updates.
 */
final readonly class SqlInvoicePaymentSettlementRepository
{
    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? AppTier::crm()->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed
    {
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        $committed = false;

        try {
            $result = $callback();
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            $committed = true;

            return $result;
        } finally {
            if ($ownsTx && !$committed && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function hasTable(string $table): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [];
    }

    /** @return array<string, mixed> */
    public function getTableColumns(string $table): array
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
    }

    /** @return array<string, mixed>|null */
    public function findRowForUpdate(string $table, int $id): ?array
    {
        SqlIdentifierValidator::assertIdentifier($table);
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($id <= 0 || $liveCols === []) {
            return null;
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lock = ($this->pdo->inTransaction() && in_array($driver, ['mysql', 'pgsql'], true)) ? ' FOR UPDATE' : '';
        $cols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", array_keys($liveCols)));
        $sql = "SELECT {$cols} FROM `{$table}` WHERE `id` = :id AND `special_access` != 3 LIMIT 1{$lock}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findExistingPivotAmount(
        string $pivotTable,
        string $fkColumn,
        int $targetId,
        int $paymentId,
    ): BigDecimal {
        SqlIdentifierValidator::assertIdentifier($pivotTable);
        SqlIdentifierValidator::assertIdentifier($fkColumn);
        $stmt = $this->pdo->prepare(
            "SELECT `allocated_amount` FROM `{$pivotTable}` WHERE `{$fkColumn}` = :tid AND `payment_id` = :pid LIMIT 1"
        );
        $stmt->execute([':tid' => $targetId, ':pid' => $paymentId]);

        return BigDecimal::of((string) ($stmt->fetchColumn() ?: '0.00'));
    }

    public function upsertPivotAllocation(
        string $pivotTable,
        string $fkColumn,
        int $targetId,
        int $paymentId,
        string $amount,
        string $date,
    ): void {
        SqlIdentifierValidator::assertIdentifier($pivotTable);
        SqlIdentifierValidator::assertIdentifier($fkColumn);
        $this->pdo->prepare("DELETE FROM `{$pivotTable}` WHERE `{$fkColumn}` = :tid AND `payment_id` = :pid")
            ->execute([':tid' => $targetId, ':pid' => $paymentId]);
        $this->pdo->prepare(
            "INSERT INTO `{$pivotTable}` (`{$fkColumn}`, `payment_id`, `allocated_amount`, `allocation_date`) "
            . 'VALUES (:tid, :pid, :amt, :dt)'
        )->execute([':tid' => $targetId, ':pid' => $paymentId, ':amt' => $amount, ':dt' => $date]);
    }

    /** @return list<array<string, mixed>> */
    public function fetchInvoicePaymentAllocations(int $invoiceId): array
    {
        $pivot = $this->prefix . 'rel_invoices_payments_records';
        $payTable = $this->prefix . 'mod_invoice_payments_records';
        if (!$this->hasTable($pivot) || !$this->hasTable($payTable)) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT `r`.`allocated_amount`, `p`.`payment_date`, `p`.`payment_method_code`, `p`.`ksef_payment_id` "
            . "FROM `{$pivot}` `r` INNER JOIN `{$payTable}` `p` ON `p`.`id` = `r`.`payment_id` "
            . 'WHERE `r`.`invoice_id` = :iid AND `p`.`special_access` = 1 ORDER BY `p`.`payment_date` ASC, `p`.`id` ASC'
        );
        $stmt->execute([':iid' => $invoiceId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function sumPivotAllocationsForPayment(string $pivotTable, int $paymentId): BigDecimal
    {
        SqlIdentifierValidator::assertIdentifier($pivotTable);
        if (!$this->hasTable($pivotTable)) {
            return BigDecimal::zero();
        }
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`allocated_amount`), 0) FROM `{$pivotTable}` WHERE `payment_id` = :pid"
        );
        $stmt->execute([':pid' => $paymentId]);

        return BigDecimal::of((string) ($stmt->fetchColumn() ?: '0.00'));
    }

    public function updatePaymentSummary(int $paymentId, string $allocated, string $unallocated, string $state): void
    {
        $payTable = $this->prefix . 'mod_invoice_payments_records';
        $this->pdo->prepare(
            "UPDATE `{$payTable}` SET `allocated_amount` = :alloc, `unallocated_amount` = :unalloc, "
            . '`settlement_state` = :st WHERE `id` = :id'
        )->execute([':alloc' => $allocated, ':unalloc' => $unallocated, ':st' => $state, ':id' => $paymentId]);
    }

    /** @return array{paid_sum: string, last_date: ?string} */
    public function aggregateDocumentPaidTotals(string $pivotTable, string $fkColumn, int $targetId): array
    {
        SqlIdentifierValidator::assertIdentifier($pivotTable);
        SqlIdentifierValidator::assertIdentifier($fkColumn);
        $payTable = $this->prefix . 'mod_invoice_payments_records';
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`r`.`allocated_amount`), 0) AS `paid_sum`, MAX(`p`.`payment_date`) AS `last_date` "
            . "FROM `{$pivotTable}` `r` INNER JOIN `{$payTable}` `p` ON `p`.`id` = `r`.`payment_id` "
            . "WHERE `r`.`{$fkColumn}` = :tid AND `p`.`special_access` = 1"
        );
        $stmt->execute([':tid' => $targetId]);
        $agg = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'paid_sum' => (string) ($agg['paid_sum'] ?? '0.00'),
            'last_date' => isset($agg['last_date']) && $agg['last_date'] !== '' ? (string) $agg['last_date'] : null,
        ];
    }

    /**
     * @param list<string>         $setClauses
     * @param array<string, mixed> $params
     */
    public function updateDocumentBalanceColumns(string $docTable, array $setClauses, array $params): void
    {
        SqlIdentifierValidator::assertIdentifier($docTable);
        $this->pdo->prepare(sprintf('UPDATE `%s` SET %s WHERE `id` = :id', $docTable, implode(', ', $setClauses)))
            ->execute($params);
    }
}
