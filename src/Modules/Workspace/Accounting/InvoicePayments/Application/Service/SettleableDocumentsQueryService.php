<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\InvoicePayments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\SqlInvoicePaymentSettlementRepository;
use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\SqlPaymentLineAllocationRepository;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;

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
        mixed $pdo,
        private SqlInvoicePaymentSettlementRepository $settlementRepo,
        private SqlPaymentLineAllocationRepository $lineRepo,
        private DocumentLineageSettlementCalculator $calculator,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        unset($pdo);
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
            $candidates = $this->settlementRepo->querySettleableCandidateHeaders(
                $pfx . $meta['table'],
                $meta['number_col'],
                $payment
            );
            foreach ($candidates as $doc) {
                if (!$this->isCandidateAccessibleAndMatchingCurrency($doc, $mod, $payCurrency, $context)) {
                    continue;
                }
                $docId = (int) ($doc['id'] ?? 0);
                $evalOther = $this->calculator->evaluateDocument($mod, $docId, $doc, $paymentId);
                $ownByLine = $this->lineRepo->fetchPaymentLineAllocationMap($paymentId, $mod, $docId);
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
