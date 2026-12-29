<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\InvoicePayments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\SqlInvoicePaymentSettlementRepository;
use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\SqlPaymentLineAllocationRepository;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Collects direct and upstream (`Order -> Proforma -> Invoice -> Correction`) payment allocations
 * without duplicating pivot rows, applying FIFO upstream consumption across sibling `ZAL` advance invoices.
 */
final readonly class UpstreamLineageAllocationCollector
{
    public function __construct(
        private SqlInvoicePaymentSettlementRepository $settlementRepo,
        private SqlPaymentLineAllocationRepository $lineRepo,
    ) {
    }

    /**
     * @param array<string, mixed> $doc
     * @return list<array<string, mixed>>
     */
    public function collect(
        string $targetModule,
        int $targetId,
        array $doc,
        BigDecimal $targetGross,
        bool $isCorrection,
        ?int $excludedPaymentId,
    ): array {
        if ($targetModule !== 'invoices') {
            return $this->filterExcluded($this->fetchModuleAllocations($targetModule, $targetId), $excludedPaymentId);
        }

        [$rootId, $rootDoc] = $this->resolveRootInvoice($targetId, $doc);
        $direct = $this->collectInvoiceTreeAllocations($rootId, $targetId, $excludedPaymentId);
        $proformaId = $this->pickPositiveInt($doc, $rootDoc, 'proforma_id');
        $orderId = $this->pickPositiveInt($doc, $rootDoc, 'order_id');
        $upstream = $this->collectUpstreamPool($proformaId, $orderId, $excludedPaymentId);
        if ($upstream === []) {
            return $direct;
        }

        $consumedBefore = $this->computeFifoConsumedBySiblings($rootId, $rootDoc, $proformaId, $orderId);
        $needed = $targetGross->minus($this->sumSignedAllocations('invoices', $direct));
        $cap = $this->resolveUpstreamCap($isCorrection, $needed);

        return array_merge($this->sliceUpstreamFifo($upstream, $consumedBefore, $cap), $direct);
    }

    /** @param array<string, mixed> $row */
    public static function signedAmount(string $targetModule, array $row): BigDecimal
    {
        $amt = BigDecimal::of((string) ($row['allocated_amount'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
        $dir = strtolower(trim((string) ($row['payment_direction'] ?? 'incoming')));
        $isRefund = $targetModule === 'cost_invoices'
            ? ($dir === 'refund' || $dir === 'incoming')
            : ($dir === 'refund' || $dir === 'outgoing');

        return $isRefund && $amt->isPositive() ? $amt->negated() : $amt;
    }

    /**
     * @param array<string, mixed> $doc
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function resolveRootInvoice(int $targetId, array $doc): array
    {
        $rootId = !empty($doc['root_invoice_id']) ? (int) $doc['root_invoice_id'] : $targetId;
        if ($rootId === $targetId) {
            return [$rootId, $doc];
        }
        $invTable = $this->settlementRepo->prefix() . 'mod_invoices_records';

        return [$rootId, $this->settlementRepo->findRowForUpdate($invTable, $rootId) ?? $doc];
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $rootDoc
     */
    private function pickPositiveInt(array $doc, array $rootDoc, string $key): int
    {
        if (!empty($doc[$key])) {
            return (int) $doc[$key];
        }

        return !empty($rootDoc[$key]) ? (int) $rootDoc[$key] : 0;
    }

    private function resolveUpstreamCap(bool $isCorrection, BigDecimal $needed): ?BigDecimal
    {
        if ($isCorrection) {
            return null;
        }

        return $needed->isNegative() ? BigDecimal::zero() : $needed;
    }

    /** @return list<array<string, mixed>> */
    private function collectInvoiceTreeAllocations(int $rootId, int $targetId, ?int $excludedPaymentId): array
    {
        $treeIds = $this->lineRepo->findDownstreamInvoiceIds(null, null, $rootId);
        if (!in_array($targetId, $treeIds, true)) {
            $treeIds[] = $targetId;
        }
        $direct = [];
        foreach ($treeIds as $id) {
            foreach ($this->fetchModuleAllocations('invoices', $id) as $row) {
                $direct[] = $row + ['source_module' => 'invoices'];
            }
        }

        return $this->filterExcluded($direct, $excludedPaymentId);
    }

    /** @return list<array<string, mixed>> */
    private function collectUpstreamPool(int $proformaId, int $orderId, ?int $excludedPaymentId): array
    {
        $upstream = [];
        if ($proformaId > 0) {
            foreach ($this->fetchModuleAllocations('proforma_invoices', $proformaId) as $r) {
                $upstream[] = $r + ['source_module' => 'proforma_invoices'];
            }
        }
        if ($orderId > 0) {
            foreach ($this->fetchModuleAllocations('orders', $orderId) as $r) {
                $upstream[] = $r + ['source_module' => 'orders'];
            }
        }

        return $this->filterExcluded($upstream, $excludedPaymentId);
    }

    /** @return list<array<string, mixed>> */
    private function fetchModuleAllocations(string $mod, int $id): array
    {
        $spec = DocumentLineageSettlementCalculator::TARGET_SPECS[$mod];

        return $this->lineRepo->fetchActiveAllocationsForDocument($mod, $spec['pivot'], $spec['fk'], $id);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterExcluded(array $rows, ?int $excludedPaymentId): array
    {
        if ($excludedPaymentId === null || $excludedPaymentId <= 0) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static fn (array $r): bool => (int) ($r['payment_id'] ?? 0) !== $excludedPaymentId
        ));
    }

    /** @param array<string, mixed> $rootDoc */
    private function computeFifoConsumedBySiblings(
        int $rootId,
        array $rootDoc,
        int $proformaId,
        int $orderId,
    ): BigDecimal {
        $kind = InvoiceKind::tryFrom((string) ($rootDoc['invoice_kind'] ?? 'VAT')) ?? InvoiceKind::Vat;
        $orderFilter = ($proformaId === 0 && $orderId > 0) ? $orderId : null;
        $proformaFilter = $proformaId > 0 ? $proformaId : null;
        $siblingIds = $this->lineRepo->findDownstreamInvoiceIds($orderFilter, $proformaFilter, null);

        $consumed = BigDecimal::zero();
        foreach ($siblingIds as $sibId) {
            if ($this->shouldSkipSibling($sibId, $rootId, $kind)) {
                continue;
            }
            $consumed = $consumed->plus($this->measureAdvanceSiblingUpstreamConsumption($sibId));
        }

        return $consumed->toScale(2, RoundingMode::HalfUp);
    }

    private function shouldSkipSibling(int $sibId, int $rootId, InvoiceKind $rootKind): bool
    {
        return $sibId === $rootId || ($rootKind === InvoiceKind::Advance && $sibId > $rootId);
    }

    private function measureAdvanceSiblingUpstreamConsumption(int $sibId): BigDecimal
    {
        $invTable = $this->settlementRepo->prefix() . 'mod_invoices_records';
        $sib = $this->settlementRepo->findRowForUpdate($invTable, $sibId);
        if ($sib === null || strtolower((string) ($sib['invoice_status'] ?? '')) === 'cancelled') {
            return BigDecimal::zero();
        }
        $sibKind = InvoiceKind::tryFrom((string) ($sib['invoice_kind'] ?? 'VAT')) ?? InvoiceKind::Vat;
        if ($sibKind !== InvoiceKind::Advance) {
            return BigDecimal::zero();
        }
        $sibGross = BigDecimal::of((string) ($sib['grand_total'] ?? '0.00'))->abs();
        $sibDirect = $this->sumSignedAllocations('invoices', $this->fetchModuleAllocations('invoices', $sibId));
        $fromUpstream = $sibGross->minus($sibDirect);

        return $fromUpstream->isPositive() ? $fromUpstream : BigDecimal::zero();
    }

    /**
     * @param list<array<string, mixed>> $upstream
     * @return list<array<string, mixed>>
     */
    private function sliceUpstreamFifo(array $upstream, BigDecimal $skipAmount, ?BigDecimal $takeCap): array
    {
        $toSkip = $skipAmount;
        $remainingCap = $takeCap;
        $sliced = [];

        foreach ($upstream as $row) {
            $amt = BigDecimal::of((string) ($row['allocated_amount'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
            $amt = $this->applyFifoSkip($amt, $toSkip);
            if (!$amt->isPositive()) {
                continue;
            }
            if ($remainingCap !== null && $remainingCap->isLessThanOrEqualTo(BigDecimal::zero())) {
                break;
            }
            $amt = $this->applyFifoCap($amt, $remainingCap);
            if ($amt->isPositive()) {
                $row['allocated_amount'] = $amt->toScale(2, RoundingMode::HalfUp)->__toString();
                $sliced[] = $row;
            }
        }

        return $sliced;
    }

    private function applyFifoSkip(BigDecimal $amt, BigDecimal &$toSkip): BigDecimal
    {
        if (!$amt->isPositive() || !$toSkip->isPositive()) {
            return $amt;
        }
        if ($amt->isLessThanOrEqualTo($toSkip)) {
            $toSkip = $toSkip->minus($amt);

            return BigDecimal::zero();
        }
        $afterSkip = $amt->minus($toSkip);
        $toSkip = BigDecimal::zero();

        return $afterSkip;
    }

    private function applyFifoCap(BigDecimal $amt, ?BigDecimal &$remainingCap): BigDecimal
    {
        if ($remainingCap === null) {
            return $amt;
        }
        $taken = $amt->isGreaterThan($remainingCap) ? $remainingCap : $amt;
        $remainingCap = $remainingCap->minus($taken);

        return $taken;
    }

    /** @param list<array<string, mixed>> $rows */
    private function sumSignedAllocations(string $targetModule, array $rows): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($rows as $r) {
            $sum = $sum->plus(self::signedAmount($targetModule, $r));
        }

        return $sum->toScale(2, RoundingMode::HalfUp);
    }
}
