<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\CostInvoices\Application\DTO\AllocatableOrdersQueryDto;
use App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository\SqlCostInvoiceOrderAllocationReadRepository;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Read-side query service projecting authorized Sales Orders (`orders`) and Purchase Orders (`purchase_orders`)
 * with line-level cost allocation snapshots for a Cost Invoice (`#72`).
 */
final readonly class AllocatableOrdersQueryService
{
    public function __construct(
        private SqlCostInvoiceOrderAllocationReadRepository $readRepo,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * @param array<string, mixed> $costInv
     * @return array<string, mixed>
     */
    public function buildPayload(
        int $costInvoiceId,
        array $costInv,
        AllocatableOrdersQueryDto $dto,
        PermissionContext $context,
    ): array {
        $existing = $this->readRepo->fetchAllocationsForCostInvoice($costInvoiceId);
        $defCurr = $this->readRepo->resolveDefaultCurrency();
        $invCurr = $this->resolveCurrency($costInv, $defCurr);
        $invNet = BigDecimal::of((string) ($costInv['subtotal'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
        $invGross = BigDecimal::of((string) ($costInv['grand_total'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);

        $orders = [];
        foreach ($dto->resolvedModules() as $mod) {
            if ($this->permissionGuard?->canView($context, 'module', $mod) === true) {
                $orders = array_merge(
                    $orders,
                    $this->loadModuleCandidates($costInvoiceId, $costInv, $mod, $dto, $existing, $defCurr, $context)
                );
            }
        }

        $allocRaw = (string) ($costInv['allocated_cost_net'] ?? '0.00');
        $allocNet = BigDecimal::of($allocRaw)->toScale(2, RoundingMode::HalfUp);
        $unallocNet = $invNet->minus($allocNet)->toScale(2, RoundingMode::HalfUp);

        return [
            'cost_invoice' => [
                'id'                     => $costInvoiceId,
                'internal_number'        => (string) ($costInv['internal_number'] ?? ''),
                'invoice_number'         => (string) ($costInv['invoice_number'] ?? ''),
                'seller_name'            => (string) ($costInv['seller_name'] ?? ''),
                'currency'               => $invCurr,
                'exchange_rate'          => (float) ($costInv['exchange_rate'] ?? 1.0),
                'subtotal_net'           => $invNet->__toString(),
                'grand_total_gross'      => $invGross->__toString(),
                'allocated_cost_net'     => $allocNet->__toString(),
                'unallocated_cost_net'   => $unallocNet->__toString(),
                'cost_allocation_status' => (string) ($costInv['cost_allocation_status'] ?? 'unsettled'),
            ],
            'orders' => $orders,
        ];
    }

    /**
     * @param array<string, mixed> $costInv
     * @param array<string, mixed> $existing
     * @return list<array<string, mixed>>
     */
    private function loadModuleCandidates(
        int $costInvoiceId,
        array $costInv,
        string $mod,
        AllocatableOrdersQueryDto $dto,
        array $existing,
        string $defCurr,
        PermissionContext $context,
    ): array {
        $pinnedIds = [];
        foreach ($existing['headers'] as $h) {
            if ($h['target_module'] === $mod) {
                $pinnedIds[] = (int) $h['target_record_id'];
            }
        }
        $rawDocs = $this->readRepo->searchCandidateOrders(
            $mod,
            $dto->resolvedSearch(),
            $dto->resolvedLimit(),
            $pinnedIds
        );
        $authorized = [];
        foreach ($rawDocs as $doc) {
            if ($this->permissionGuard?->canRecord($context, $doc + ['module_name' => $mod], 'read') === true) {
                $authorized[(int) $doc['id']] = $doc;
            }
        }
        if ($authorized === []) {
            return [];
        }

        $docIds = array_keys($authorized);
        $linesByDoc = $this->readRepo->fetchOrderLinesBatch($mod, $docIds);
        $otherAlloc = $this->readRepo->fetchOtherCostAllocationsForTargets($mod, $docIds, $costInvoiceId);
        $out = [];
        foreach ($authorized as $docId => $doc) {
            $out[] = $this->projectOrderCandidate([
                'mod'         => $mod,
                'doc'         => $doc,
                'doc_lines'   => $linesByDoc[$docId] ?? [],
                'cur_allocs'  => $existing['lines']["{$mod}:{$docId}"] ?? [],
                'other_alloc' => $otherAlloc,
                'cost_inv'    => $costInv,
                'def_curr'    => $defCurr,
            ]);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function projectOrderCandidate(array $spec): array
    {
        $mod = (string) $spec['mod'];
        $doc = $spec['doc'];
        $docId = (int) $doc['id'];
        [$allocByUuid, $allocById] = $this->indexCurrentLineAllocations($spec['cur_allocs']);
        $otherAlloc = $spec['other_alloc'];

        $linesOut = [];
        $isAllocated = false;
        foreach ($spec['doc_lines'] as $ln) {
            $lid = (int) $ln['id'];
            $uuid = (string) $ln['line_uuid'];
            $curNet = $allocByUuid[$uuid] ?? ($allocById[$lid] ?? '0.00');
            if (!BigDecimal::of($curNet)->isZero()) {
                $isAllocated = true;
            }
            $lineNet = (float) ($ln['price_after_discount'] ?? 0.0) !== 0.0
                ? (string) $ln['price_after_discount']
                : (string) ($ln['net_amount'] ?? '0.00');
            $linesOut[] = [
                'line_id'               => $lid,
                'line_uuid'             => $uuid,
                'group_name'            => (string) ($ln['group_name'] ?? ''),
                'item_name'             => (string) ($ln['item_name'] ?? ''),
                'sku'                   => (string) ($ln['sku'] ?? ''),
                'quantity'              => (string) ($ln['quantity'] ?? '1'),
                'unit'                  => (string) ($ln['unit'] ?? 'pcs'),
                'line_net'              => BigDecimal::of($lineNet)->toScale(2, RoundingMode::HalfUp)->__toString(),
                'other_allocated_net'   => $otherAlloc["{$docId}:{$uuid}"]
                    ?? ($otherAlloc["{$docId}:id:{$lid}"] ?? '0.00'),
                'current_allocated_net' => BigDecimal::of($curNet)->toScale(2, RoundingMode::HalfUp)->__toString(),
            ];
        }

        $defCurr = (string) $spec['def_curr'];
        $fx = self::computeFxRatio($spec['cost_inv'], $doc, $defCurr);
        $subRaw = (string) ($doc['subtotal'] ?? '0.00');

        return [
            'target_module'     => $mod,
            'target_id'         => $docId,
            'module_badge'      => $mod === 'purchase_orders' ? 'PO' : 'ORD',
            'document_number'   => (string) ($doc['document_number'] ?? ('#' . $docId)),
            'subject'           => (string) ($doc['subject'] ?? ''),
            'counterparty_name' => (string) ($doc['counterparty_name'] ?? ''),
            'document_status'   => (string) ($doc['document_status'] ?? ''),
            'currency'          => $this->resolveCurrency($doc, $defCurr),
            'fx_ratio'          => number_format($fx, 6, '.', ''),
            'subtotal_net'      => BigDecimal::of($subRaw)->toScale(2, RoundingMode::HalfUp)->__toString(),
            'is_allocated'      => $isAllocated,
            'lines'             => $linesOut,
        ];
    }

    /**
     * @param list<array<string, mixed>> $curAllocs
     * @return array{0: array<string, string>, 1: array<int, string>}
     */
    private function indexCurrentLineAllocations(array $curAllocs): array
    {
        $byUuid = [];
        $byId = [];
        foreach ($curAllocs as $ca) {
            $u = trim((string) ($ca['target_line_uuid'] ?? ''));
            if ($u !== '') {
                $byUuid[$u] = (string) $ca['allocated_net'];
            }
            if ((int) ($ca['target_line_id'] ?? 0) > 0) {
                $byId[(int) $ca['target_line_id']] = (string) $ca['allocated_net'];
            }
        }

        return [$byUuid, $byId];
    }

    /** @param array<string, mixed> $row */
    public static function resolveCurrency(array $row, string $fallback): string
    {
        $curr = strtoupper(trim((string) ($row['currency'] ?? '')));

        return $curr !== '' ? $curr : $fallback;
    }

    /**
     * @param array<string, mixed> $costInv
     * @param array<string, mixed> $targetDoc
     */
    public static function computeFxRatio(array $costInv, array $targetDoc, string $defCurr): float
    {
        $cCurr = self::resolveCurrency($costInv, $defCurr);
        $tCurr = self::resolveCurrency($targetDoc, $defCurr);
        if ($cCurr === $tCurr) {
            return 1.0;
        }
        $cRate = max(0.000001, (float) ($costInv['exchange_rate'] ?? 1.0));
        $tRate = max(0.000001, (float) ($targetDoc['exchange_rate'] ?? 1.0));

        return round($cRate / $tRate, 6);
    }
}
