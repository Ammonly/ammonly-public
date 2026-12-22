<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\InvoicePayments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\User\InvoicePayments\Infrastructure\Repository\SqlInvoicePaymentSettlementRepository;
use App\Modules\User\InvoicePayments\Infrastructure\Repository\SqlPaymentLineAllocationRepository;
use App\Modules\User\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use PDO;

/**
 * Lists candidate accounting documents (`invoices` incl. `KOR*`, `proforma_invoices`, `cost_invoices`, `orders`)
 * and their line-level settlement states for the `#74 invoice_payments` settlement cockpit.
 */
final readonly class SettleableDocumentsQueryService
{
    /** @var array<string, array{table: string, number_col: string}> */
    private const array DOC_META = [
        'invoices'          => ['table' => 'mod_invoices_records', 'number_col' => 'invoice_number'],
        'proforma_invoices' => ['table' => 'mod_proforma_invoices_records', 'number_col' => 'proforma_number'],
        'cost_invoices'     => ['table' => 'mod_cost_invoices_records', 'number_col' => 'invoice_number'],
        'orders'            => ['table' => 'mod_orders_records', 'number_col' => 'order_number'],
    ];

    public function __construct(
        private PDO $pdo,
        private SqlInvoicePaymentSettlementRepository $settlementRepo,
        private SqlPaymentLineAllocationRepository $lineRepo,
        private DocumentLineageSettlementCalculator $calculator,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function listForPayment(int $paymentId, PermissionContext $context): array
    {
        $pfx = $this->settlementRepo->prefix();
        $payment = $this->settlementRepo->findRowForUpdate($pfx . 'mod_invoice_payments_records', $paymentId);
        if ($payment === null) {
            throw RecordNotFoundException::forId('invoice_payments', $paymentId);
        }
        InvoiceRecordAuthorizationGuard::assertRecordAccessible(
            $payment, 'invoice_payments', $context, $this->permissionGuard, 'read'
        );

        $payCurrency = strtoupper(trim((string) ($payment['currency'] ?? '')));
        $documents = [];

        foreach (self::DOC_META as $mod => $meta) {
            if ($this->permissionGuard !== null && !$this->permissionGuard->canView($context, $mod)) {
                continue;
            }
            foreach ($this->queryCandidateHeaders($pfx . $meta['table'], $meta['number_col'], $payment) as $doc) {
                if (!$this->isCandidateAccessibleAndMatchingCurrency($doc, $mod, $payCurrency, $context)) {
                    continue;
                }
                $docId = (int) ($doc['id'] ?? 0);
                $evalOther = $this->calculator->evaluateDocument($mod, $docId, $doc, $paymentId);
                $ownByLine = $this->fetchOwnLineMap($paymentId, $mod, $docId);
                $documents[] = $this->formatCandidateDocument($mod, $meta['number_col'], $doc, $evalOther, $ownByLine);
            }
        }

        return [
            'payment' => [
                'id'                 => $paymentId,
                'payment_number'     => (string) ($payment['payment_number'] ?? ('#' . $paymentId)),
                'payment_direction'  => (string) ($payment['payment_direction'] ?? 'incoming'),
                'currency'           => $payCurrency,
                'amount'             => (string) ($payment['amount'] ?? '0.00'),
                'allocated_amount'   => (string) ($payment['allocated_amount'] ?? '0.00'),
                'unallocated_amount' => (string) ($payment['unallocated_amount'] ?? '0.00'),
            ],
            'documents' => $documents,
        ];
    }

    /**
     * @param array<string, mixed> $payment
     * @return list<array<string, mixed>>
     */
    private function queryCandidateHeaders(string $table, string $numCol, array $payment): array
    {
        $cols = $this->settlementRepo->getTableColumns($table);
        if ($cols === []) {
            return [];
        }
        $wanted = [
            'id', $numCol, 'subject', 'invoice_kind', 'currency', 'grand_total', 'paid_amount',
            'remaining_amount', 'payment_status', 'company_id', 'contact_id', 'supplier_id',
            'proforma_id', 'order_id', 'root_invoice_id', 'corrected_invoice_id', 'corrected_cost_invoice_id',
            'structure_id', 'owner', 'created_by', 'is_shared', 'shared_with', 'special_access',
        ];
        $sel = array_values(array_filter($wanted, static fn (string $c): bool => isset($cols[$c])));
        $selSql = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $sel ?: ['id']));

        $where = isset($cols['special_access']) ? ['`special_access` = 1'] : ['1 = 1'];
        $params = [];
        $cid = !empty($payment['company_id']) ? (int) $payment['company_id'] : 0;
        $sid = !empty($payment['supplier_id']) ? (int) $payment['supplier_id'] : 0;
        if ($cid > 0 && isset($cols['company_id'])) {
            $where[] = '`company_id` = :cid';
            $params[':cid'] = $cid;
        } elseif ($sid > 0 && isset($cols['supplier_id'])) {
            $where[] = '`supplier_id` = :sid';
            $params[':sid'] = $sid;
        }

        $whereSql = implode(' AND ', $where);
        $stmt = $this->pdo->prepare(
            sprintf('SELECT %s FROM `%s` WHERE %s ORDER BY `id` DESC LIMIT 50', $selSql, $table, $whereSql)
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $doc */
    private function isCandidateAccessibleAndMatchingCurrency(
        array $doc,
        string $mod,
        string $payCurrency,
        PermissionContext $context,
    ): bool {
        $docCurrency = strtoupper(trim((string) ($doc['currency'] ?? '')));
        if ($payCurrency !== '' && $docCurrency !== '' && $payCurrency !== $docCurrency) {
            return false;
        }

        return InvoiceRecordAuthorizationGuard::isRecordAccessible(
            $doc, $mod, $context, $this->permissionGuard, 'read'
        );
    }

    /** @return array<int, string> */
    private function fetchOwnLineMap(int $paymentId, string $mod, int $docId): array
    {
        if (!$this->lineRepo->hasLineAllocationTable()) {
            return [];
        }
        $tbl = $this->settlementRepo->prefix() . 'rel_payment_line_allocations';
        $stmt = $this->pdo->prepare(
            "SELECT `target_line_id`, `allocated_amount` FROM `{$tbl}` "
            . 'WHERE `payment_id` = :pid AND `target_module` = :mod AND `target_record_id` = :rid'
        );
        $stmt->execute([':pid' => $paymentId, ':mod' => $mod, ':rid' => $docId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['target_line_id']] = (string) $r['allocated_amount'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed>  $doc
     * @param array<string, mixed>  $evalOther
     * @param array<int, string>    $ownByLine
     * @return array<string, mixed>
     */
    private function formatCandidateDocument(
        string $mod,
        string $numCol,
        array $doc,
        array $evalOther,
        array $ownByLine,
    ): array {
        $linesOut = [];
        foreach ($evalOther['lines'] as $l) {
            $lid = (int) ($l['id'] ?? 0);
            $linesOut[] = [
                'line_id'           => $lid,
                'line_uuid'         => (string) ($l['line_uuid'] ?? ''),
                'item_name'         => (string) ($l['item_name'] ?? ''),
                'quantity'          => (string) ($l['quantity'] ?? '1'),
                'unit'              => (string) ($l['unit'] ?? 'pcs'),
                'target_gross'      => (string) $l['target_gross'],
                'settled_by_others' => (string) $l['settled_gross'],
                'open_balance'      => (string) $l['open_ceiling'],
                'current_allocated' => $ownByLine[$lid] ?? '0.00',
            ];
        }

        return [
            'target_module'     => $mod,
            'target_id'         => (int) $doc['id'],
            'document_number'   => (string) ($doc[$numCol] ?? ('#' . $doc['id'])),
            'document_kind'     => (string) ($doc['invoice_kind'] ?? $mod),
            'subject'           => (string) ($doc['subject'] ?? ''),
            'currency'          => strtoupper(trim((string) ($doc['currency'] ?? ''))),
            'target_gross'      => $evalOther['target_gross']->__toString(),
            'settled_by_others' => $evalOther['paid_amount']->__toString(),
            'open_balance'      => $evalOther['open_ceiling']->__toString(),
            'lines'             => $linesOut,
        ];
    }
}
