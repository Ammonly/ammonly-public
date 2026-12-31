<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\CostInvoices\Application\DTO\AllocatableOrdersQueryDto;
use App\Modules\Workspace\Accounting\CostInvoices\Application\DTO\AllocateCostInvoiceOrdersDto;
use App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository\{
    SqlCostInvoiceOrderAllocationReadRepository, SqlCostInvoiceOrderAllocationRepository
};
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PDO;

/**
 * Atomically allocates Cost Invoice (`#72`) net & gross costs across one or multiple
 * Sales Orders (`orders` `#69`) and Purchase Orders (`purchase_orders` `#158`) down to individual
 * order line items with durable `line_uuid` tracking and cross-currency exchange-rate conversion.
 */
final readonly class CostInvoiceOrderAllocationService
{
    private SqlCostInvoiceOrderAllocationRepository $repository;
    private AllocatableOrdersQueryService $queryService;

    public function __construct(
        PDO|SqlCostInvoiceOrderAllocationRepository $repoOrPdo,
        private ?PermissionGuard $permissionGuard = null,
        ?string $prefix = null,
    ) {
        $this->repository = $repoOrPdo instanceof SqlCostInvoiceOrderAllocationRepository
            ? $repoOrPdo
            : new SqlCostInvoiceOrderAllocationRepository($repoOrPdo, $prefix);
        $this->queryService = new AllocatableOrdersQueryService(
            $this->repository->readRepository(),
            $this->permissionGuard
        );
    }

    /** @return array<string, mixed> */
    public function listAllocatableOrders(
        int $costInvoiceId,
        AllocatableOrdersQueryDto $dto,
        PermissionContext $context,
    ): array {
        $this->assertCostAllocationCapability($context, false);
        $pfx = $this->repository->prefix();
        $costInv = $this->repository->findRowForUpdate($pfx . 'mod_cost_invoices_records', $costInvoiceId, false);
        if ($costInv === null) {
            throw RecordNotFoundException::forId('cost_invoices', $costInvoiceId);
        }
        InvoiceRecordAuthorizationGuard::assertRecordAccessible(
            $costInv,
            'cost_invoices',
            $context,
            $this->permissionGuard,
            'read'
        );

        return $this->queryService->buildPayload($costInvoiceId, $costInv, $dto, $context);
    }

    /** @return array<string, mixed> */
    public function allocateOrders(
        int $costInvoiceId,
        AllocateCostInvoiceOrdersDto $dto,
        PermissionContext $context,
    ): array {
        $this->assertCostAllocationCapability($context, true);

        return $this->repository->runInTransaction(function () use ($costInvoiceId, $dto, $context): array {
            $pfx = $this->repository->prefix();
            $costInv = $this->repository->findRowForUpdate($pfx . 'mod_cost_invoices_records', $costInvoiceId, true);
            if ($costInv === null) {
                throw RecordNotFoundException::forId('cost_invoices', $costInvoiceId);
            }
            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $costInv,
                'cost_invoices',
                $context,
                $this->permissionGuard,
                'edit'
            );

            [$headerRows, $lineRows, $totalAllocatedNet] = $this->compileValidatedAllocations(
                $costInv,
                $dto->allocations,
                $context
            );
            $invNet = BigDecimal::of((string) ($costInv['subtotal'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
            $this->assertWithinCostInvoiceBudget($invNet, $totalAllocatedNet);

            $affected = $this->repository->replaceAllCostInvoiceAllocations($costInvoiceId, $headerRows, $lineRows);
            $unallocated = $invNet->minus($totalAllocatedNet)->toScale(2, RoundingMode::HalfUp);
            $status = $this->resolveAllocationStatus($invNet, $totalAllocatedNet);
            $this->repository->updateCostInvoiceSummary(
                $costInvoiceId,
                $totalAllocatedNet->__toString(),
                $unallocated->__toString(),
                $status
            );
            foreach ($affected['purchase_orders'] as $poId) {
                $this->repository->recalculatePurchaseOrderCostSummary($poId);
            }

            return [
                'cost_invoice_id'        => $costInvoiceId,
                'subtotal_net'           => $invNet->__toString(),
                'allocated_cost_net'     => $totalAllocatedNet->__toString(),
                'unallocated_cost_net'   => $unallocated->__toString(),
                'cost_allocation_status' => $status,
                'allocated_orders_count' => count($headerRows),
                'allocated_lines_count'  => count($lineRows),
            ];
        });
    }

    private function assertCostAllocationCapability(PermissionContext $context, bool $requireWrite): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw new PermissionDeniedException('Authentication required.');
        }
        $canView = $this->permissionGuard->canView($context, 'module', 'cost_invoices');
        $canAct = $this->permissionGuard->canAction($context, 'allocate_cost_invoice_orders', 'cost_invoices')
            || $this->permissionGuard->canAction($context, 'edit', 'cost_invoices');
        if (!$canView || ($requireWrite && !$canAct)) {
            throw new PermissionDeniedException('Missing capability to allocate cost invoice expenses.');
        }
    }

    /**
     * @param array<string, mixed>     $costInv
     * @param array<int|string, mixed> $rawAllocations
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: BigDecimal}
     */
    private function compileValidatedAllocations(
        array $costInv,
        array $rawAllocations,
        PermissionContext $context,
    ): array {
        $headers = [];
        $lines = [];
        $seenTargets = [];
        $totalNet = BigDecimal::of('0.00');
        $invCtx = [
            'cost_inv' => $costInv,
            'def_curr' => $this->repository->readRepository()->resolveDefaultCurrency(),
            'inv_net'  => BigDecimal::of((string) ($costInv['subtotal'] ?? '0.00')),
            'inv_gross' => BigDecimal::of((string) ($costInv['grand_total'] ?? '0.00')),
        ];
        $invCtx['is_negative'] = $invCtx['inv_net']->isNegative();

        foreach ($rawAllocations as $idx => $entry) {
            $pos = (int) $idx + 1;
            [$mod, $targetId, $doc] = $this->loadAuthorizedAllocationTarget($entry, $pos, $seenTargets, $context);
            [$docHeader, $docLines, $docAllocNet] = $this->buildTargetAllocationRows(
                $mod,
                $targetId,
                $doc,
                $entry,
                $invCtx,
                $pos
            );
            if ($docHeader !== null) {
                $headers[] = $docHeader;
                $lines = array_merge($lines, $docLines);
                $totalNet = $totalNet->plus($docAllocNet);
            }
        }

        return [$headers, $lines, $totalNet->toScale(2, RoundingMode::HalfUp)];
    }

    /**
     * @param array<string, bool> $seenTargets
     * @return array{0: string, 1: int, 2: array<string, mixed>}
     */
    private function loadAuthorizedAllocationTarget(
        mixed $entry,
        int $pos,
        array &$seenTargets,
        PermissionContext $context,
    ): array {
        if (!is_array($entry)) {
            throw InvoiceDomainException::validationFailed(["invalid_allocation_{$pos}: Invalid entry."]);
        }
        $mod = strtolower(trim((string) ($entry['target_module'] ?? '')));
        $targetId = is_numeric($entry['target_id'] ?? null) ? (int) $entry['target_id'] : 0;
        $specs = SqlCostInvoiceOrderAllocationReadRepository::TARGET_SPECS;
        if (!isset($specs[$mod]) || $targetId <= 0) {
            throw InvoiceDomainException::validationFailed(["invalid_target_{$pos}: Unsupported order target."]);
        }
        $tKey = "{$mod}:{$targetId}";
        if (isset($seenTargets[$tKey])) {
            throw InvoiceDomainException::validationFailed(["duplicate_target_{$pos}: Duplicate order {$tKey}."]);
        }
        $seenTargets[$tKey] = true;

        $rawTable = $this->repository->prefix() . $specs[$mod]['table'];
        $doc = $this->repository->findRowForUpdate($rawTable, $targetId, false)
            ?? throw RecordNotFoundException::forId($mod, $targetId);
        $allowed = $this->permissionGuard?->canView($context, 'module', $mod) === true
            && $this->permissionGuard->canRecord($context, $doc + ['module_name' => $mod], 'read') === true;
        if (!$allowed) {
            throw new PermissionDeniedException('Access denied to target order.');
        }

        return [$mod, $targetId, $doc];
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $invCtx
     * @return array{0: array<string, mixed>|null, 1: list<array<string, mixed>>, 2: BigDecimal}
     */
    private function buildTargetAllocationRows(
        string $mod,
        int $targetId,
        array $doc,
        array $entry,
        array $invCtx,
        int $pos,
    ): array {
        $dbLines = $this->repository->readRepository()->fetchOrderLinesBatch($mod, [$targetId])[$targetId] ?? [];
        [$byUuid, $byId] = [[], []];
        foreach ($dbLines as $ln) {
            $byId[(int) $ln['id']] = $ln;
            $byUuid[(string) $ln['line_uuid']] = $ln;
        }
        $fx = AllocatableOrdersQueryService::computeFxRatio($invCtx['cost_inv'], $doc, $invCtx['def_curr']);
        $fxDec = BigDecimal::of(number_format($fx, 6, '.', ''));

        [$outLines, $docNetSum] = $this->collectRequestedLineRows(
            $mod,
            $targetId,
            $entry,
            ['by_uuid' => $byUuid, 'by_id' => $byId],
            $fxDec,
            $invCtx,
            $pos
        );
        if ($docNetSum->isZero()) {
            return [null, [], BigDecimal::of('0.00')];
        }
        $docGross = $this->scaleGross($docNetSum, $invCtx['inv_net'], $invCtx['inv_gross']);
        $docTargetNet = $docNetSum->multipliedBy($fxDec)->toScale(2, RoundingMode::HalfUp);

        return [[
            'target_module'       => $mod,
            'target_record_id'    => $targetId,
            'allocated_net'       => $docNetSum->toScale(2, RoundingMode::HalfUp)->__toString(),
            'allocated_gross'     => $docGross->__toString(),
            'target_currency_net' => $docTargetNet->__toString(),
            'exchange_rate_used'  => number_format($fx, 6, '.', ''),
        ], $outLines, $docNetSum];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array{by_uuid: array<string, array<string, mixed>>, by_id: array<int, array<string, mixed>>} $lookup
     * @param array<string, mixed> $invCtx
     * @return array{0: list<array<string, mixed>>, 1: BigDecimal}
     */
    private function collectRequestedLineRows(
        string $mod,
        int $targetId,
        array $entry,
        array $lookup,
        BigDecimal $fxDec,
        array $invCtx,
        int $pos,
    ): array {
        $reqLines = is_array($entry['lines'] ?? null) ? $entry['lines'] : [];
        if ($reqLines === [] && isset($entry['amount_net'])) {
            $reqLines = [['amount_net' => $entry['amount_net']]];
        }
        $outLines = [];
        $docNetSum = BigDecimal::of('0.00');
        foreach ($reqLines as $rawLn) {
            if (!is_array($rawLn)) {
                continue;
            }
            $rawVal = $rawLn['amount_net'] ?? ($rawLn['amount'] ?? '0');
            $amt = $this->parseDecimalAmount($rawVal, (bool) $invCtx['is_negative'], $pos);
            if ($amt->isZero()) {
                continue;
            }
            $matched = $this->matchTargetOrderLine($rawLn, $lookup['by_uuid'], $lookup['by_id'], $pos);
            $grossScaled = $this->scaleGross($amt, $invCtx['inv_net'], $invCtx['inv_gross']);
            $outLines[] = [
                'target_module'       => $mod,
                'target_record_id'    => $targetId,
                'target_line_id'      => $matched !== null ? (int) $matched['id'] : 0,
                'target_line_uuid'    => $matched !== null ? (string) $matched['line_uuid'] : 'header-level',
                'allocated_net'       => $amt->__toString(),
                'allocated_gross'     => $grossScaled->__toString(),
                'target_currency_net' => $amt->multipliedBy($fxDec)->toScale(2, RoundingMode::HalfUp)->__toString(),
            ];
            $docNetSum = $docNetSum->plus($amt);
        }

        return [$outLines, $docNetSum];
    }

    /**
     * @param array<string, mixed>                $rawLn
     * @param array<string, array<string, mixed>> $byUuid
     * @param array<int, array<string, mixed>>    $byId
     * @return array<string, mixed>|null
     */
    private function matchTargetOrderLine(array $rawLn, array $byUuid, array $byId, int $pos): ?array
    {
        $uuid = trim((string) ($rawLn['line_uuid'] ?? ''));
        $lid = is_numeric($rawLn['line_id'] ?? null) ? (int) $rawLn['line_id'] : 0;
        if ($uuid === '' && $lid === 0) {
            return null;
        }
        $found = ($uuid !== '' && isset($byUuid[$uuid])) ? $byUuid[$uuid] : ($byId[$lid] ?? null);
        if ($found === null) {
            throw InvoiceDomainException::validationFailed([
                "order_line_not_found_{$pos}: Referenced order line does not belong to target order.",
            ]);
        }

        return $found;
    }

    private function parseDecimalAmount(mixed $raw, bool $isNegativeInvoice, int $pos): BigDecimal
    {
        $str = trim(str_replace(',', '.', (string) $raw));
        if ($str === '' || !is_numeric($str)) {
            throw InvoiceDomainException::validationFailed(["invalid_amount_{$pos}: Invalid cost allocation amount."]);
        }
        $dec = BigDecimal::of($str)->toScale(2, RoundingMode::HalfUp);
        if ((!$isNegativeInvoice && $dec->isNegative()) || ($isNegativeInvoice && $dec->isPositive())) {
            throw InvoiceDomainException::validationFailed([
                "sign_mismatch_{$pos}: Allocation sign must match cost invoice subtotal sign.",
            ]);
        }

        return $dec;
    }

    private function assertWithinCostInvoiceBudget(BigDecimal $invNet, BigDecimal $allocatedNet): void
    {
        $exceeds = $invNet->isNegative()
            ? $allocatedNet->isLessThan($invNet)
            : $allocatedNet->isGreaterThan($invNet);
        if ($exceeds) {
            throw InvoiceDomainException::validationFailed([
                'cost_overallocated: Total allocated net exceeds cost invoice net subtotal.',
            ]);
        }
    }

    private function resolveAllocationStatus(BigDecimal $invNet, BigDecimal $allocatedNet): string
    {
        if ($allocatedNet->isZero()) {
            return 'unsettled';
        }
        $full = $invNet->isNegative()
            ? $allocatedNet->isLessThanOrEqualTo($invNet)
            : ($invNet->isPositive() && $allocatedNet->isGreaterThanOrEqualTo($invNet));

        return $full ? 'settled' : 'partially_settled';
    }

    private function scaleGross(BigDecimal $netPart, BigDecimal $invNet, BigDecimal $invGross): BigDecimal
    {
        return $invNet->isZero()
            ? $netPart->toScale(2, RoundingMode::HalfUp)
            : $netPart->multipliedBy($invGross)->dividedBy($invNet, 2, RoundingMode::HalfUp);
    }
}
