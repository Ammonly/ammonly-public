<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Books an accepted advance invoice (`ZAL`) or advance correction (`KOR_ZAL`) on its source order
 * and keeps the order value as the authoritative upper bound.
 *
 * Computes the running balance directly from all accepted `ZAL` and `KOR_ZAL` documents of the order
 * (including advances already linked to a `ROZ` settlement) under the order row lock, preventing both
 * concurrent over-issuance and double-counting of drafts created before `f034022ff`.
 */
final readonly class AcceptedAdvanceOrderBalanceService
{
    private const string ZERO = '0.00';

    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
    ) {
    }

    /**
     * Must run inside the acceptance transaction.
     *
     * @param array<string, mixed> $invoice Advance or advance-correction invoice being accepted.
     */
    public function register(int $invoiceId, array $invoice, BigDecimal $payableGross): void
    {
        $orderId = (int) ($invoice['order_id'] ?? 0);
        $order = $orderId > 0 ? $this->repository->findOrderById($orderId, true) : null;
        if ($order === null) {
            return;
        }

        $orderGross = $this->amount($order['grand_total'] ?? null);
        $next = $this->sumOfAcceptedAdvances($orderId, $invoiceId)->plus($payableGross);
        if ($orderGross->isPositive()) {
            $this->assertWithinOrderValue($next, $orderGross);
        }
        $clamped = $next->isNegative() ? BigDecimal::zero() : $next;

        $this->repository->updateOrderInvoicingState($orderId, [
            'invoiced_advance_gross' => $clamped->toScale(2, RoundingMode::HalfUp)->__toString(),
        ]);
    }

    /**
     * Sums all accepted `ZAL` and `KOR_ZAL` rows of the order (including settled ones), excluding the target row.
     */
    private function sumOfAcceptedAdvances(int $orderId, int $excludedInvoiceId): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($this->repository->findAllAcceptedOrderAdvances($orderId) as $advance) {
            if ((int) ($advance['id'] ?? 0) !== $excludedInvoiceId) {
                $sum = $sum->plus($this->amount($advance['grand_total'] ?? null));
            }
        }

        return $sum;
    }

    private function assertWithinOrderValue(BigDecimal $acceptedAdvances, BigDecimal $orderGross): void
    {
        if (!$acceptedAdvances->isGreaterThan($orderGross)) {
            return;
        }

        throw InvoiceDomainException::validationFailed([sprintf(
            'invalid_advance_amount: Accepted advances (%s) cannot exceed the order value (%s).',
            $acceptedAdvances->toScale(2, RoundingMode::HalfUp)->__toString(),
            $orderGross->toScale(2, RoundingMode::HalfUp)->__toString()
        )]);
    }

    private function amount(mixed $value): BigDecimal
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';

        return BigDecimal::of(is_numeric($raw) ? $raw : self::ZERO);
    }
}
