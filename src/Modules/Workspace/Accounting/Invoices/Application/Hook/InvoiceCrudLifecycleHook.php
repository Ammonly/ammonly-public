<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\DocumentCounterpartySnapshotService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\InvoicePartySnapshotResolver;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\Policy\ImmutableInvoiceGuard;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlInvoicePersistenceRepository;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PDO;

/**
 * Enforces fiscal draft creation (`DRAFT-*` without gapless series consumption `#423`),
 * automatic party snapshot hydration, remaining balance initialization, and `ImmutableInvoiceGuard`
 * fiscal lock across Universal CRUD operations on `#70`, `#73`, and `#74`.
 */
final readonly class InvoiceCrudLifecycleHook implements RecordLifecycleHookInterface
{
    private BusinessRecordStateLockGuard $stateLockGuard;

    public function __construct(
        private ?PDO $pdo = null,
        private ImmutableInvoiceGuard $immutableGuard = new ImmutableInvoiceGuard(),
        private ?PermissionGuard $permissionGuard = null,
        ?BusinessRecordStateLockGuard $stateLockGuard = null,
    ) {
        $this->stateLockGuard = $stateLockGuard
            ?? new BusinessRecordStateLockGuard($this->pdo, AppTier::PREFIX_WORKSPACE);
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return match ($moduleName) {
            'invoices', 'proforma_invoices', 'quotes', 'orders'
                => in_array($phase, ['before_create', 'before_update'], true),
            'cost_invoices', 'invoice_payments' => $phase === 'before_create',
            default => false,
        };
    }

    public function handle(RecordLifecycleHookContext $hookContext): array
    {
        $moduleName = $hookContext->module->name;
        $payload = $hookContext->payload;
        $snapshot = $hookContext->snapshot ?? [];

        if ($moduleName === 'invoices' && $hookContext->phase === 'before_update') {
            $payload = $this->guardInvoiceUpdate($payload, $snapshot, $hookContext->actorContext);
            $stillLocked = $this->stateLockGuard->detectMutationBlockReason(
                'invoices',
                $snapshot,
                'edit',
                [],
                [],
                $hookContext->actorContext,
                $this->permissionGuard
            ) !== null;
            if ($stillLocked) {
                return $payload;
            }
        }
        if ($hookContext->phase === 'before_create') {
            $payload = $this->ensureDefaultCurrency($payload, $hookContext->module->tableName);
        }
        if ($hookContext->phase === 'before_create' && in_array($moduleName, ['invoices', 'invoice_payments'], true)) {
            return $moduleName === 'invoices'
                ? $this->hydrateNewInvoiceDraft($payload, $hookContext->actorContext)
                : $this->hydrateNewPayment($payload);
        }
        if (in_array($moduleName, ['invoices', 'proforma_invoices', 'quotes', 'orders'], true)) {
            $payload = $this->hydrateDocumentPartySnapshots(
                $moduleName, $payload, $snapshot, $hookContext->actorContext
            );
        }

        return $hookContext->phase === 'before_create'
            ? $this->initializeDocumentRemainingBalance($payload)
            : $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function guardInvoiceUpdate(
        array $payload,
        array $snapshot,
        ?PermissionContext $actorContext = null,
    ): array {
        if ($snapshot === []) {
            return $payload;
        }
        try {
            $this->immutableGuard->assertUpdateAllowed($snapshot, $payload);
        } catch (InvoiceDomainException $e) {
            throw new ValidationException(['invoice_status' => $e->getMessage()]);
        }
        $lockReason = $this->stateLockGuard->detectMutationBlockReason(
            'invoices',
            $snapshot,
            'edit',
            $payload,
            [],
            $actorContext,
            $this->permissionGuard
        );
        if ($lockReason !== null) {
            if (
                str_starts_with($lockReason, 'STATUS_TRANSITION_PERMISSION_DENIED:')
                || str_starts_with($lockReason, 'STATUS_UNLOCK_PERMISSION_DENIED:')
            ) {
                throw new PermissionDeniedException(sprintf('Status transition denied (%s).', $lockReason));
            }
            throw new ValidationException([
                'invoice_status' => sprintf('Record cannot be modified (%s).', $lockReason),
            ]);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function hydrateNewInvoiceDraft(array $payload, ?PermissionContext $actorContext = null): array
    {
        $rawNo = trim((string) ($payload['invoice_number'] ?? ''));
        if ($rawNo === '' || $rawNo === '[auto]') {
            $draftNo = sprintf('DRAFT-%s-%s', date('Ymd'), strtoupper(bin2hex(random_bytes(3))));
            $payload['invoice_number'] = $draftNo;
            $payload['draft_code'] = $draftNo;
        }
        $payload['invoice_status'] = InvoiceStatus::Draft->value;
        $payload['is_immutable'] = 0;
        $payload['ksef_sync_status'] ??= 'not_applicable';
        $payload = $this->initializeDocumentRemainingBalance($payload);

        return $this->hydrateDocumentPartySnapshots('invoices', $payload, [], $actorContext);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     * @return array<string, mixed>
     */
    private function hydrateDocumentPartySnapshots(
        string $moduleName,
        array $payload,
        array $existing,
        ?PermissionContext $actorContext = null,
    ): array {
        if ($this->pdo === null) {
            return $payload;
        }
        $merged = array_merge($existing, $payload);
        $repo = new SqlInvoicePersistenceRepository($this->pdo);
        $resolver = new InvoicePartySnapshotResolver($repo);
        $partyRoles = new DocumentCounterpartySnapshotService($repo, $resolver, $this->permissionGuard);
        $jsonFlags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;

        $this->hydrateSellerSnapshotIfNeeded($moduleName, $payload, $existing, $merged, $resolver, $jsonFlags);
        [$buyer, $buyerCid] = $this->hydrateBuyerSnapshot(
            $moduleName, $payload, $existing, $merged, $resolver, $actorContext
        );
        $this->hydrateSecondaryRoleSnapshots(
            $moduleName, $payload, $existing, $merged, $partyRoles, $buyer, $actorContext
        );

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $merged
     */
    private function hydrateSellerSnapshotIfNeeded(
        string $moduleName, array &$payload, array $existing, array $merged,
        InvoicePartySnapshotResolver $resolver, int $jsonFlags
    ): void {
        $shouldResolve = empty($payload['seller_snapshot_json'])
            && (empty($existing['seller_snapshot_json'])
                || array_key_exists('structure_id', $payload)
                || array_key_exists('seller_bank_account_id', $payload));
        if (!$shouldResolve) {
            return;
        }
        $structureId = !empty($merged['structure_id']) ? (int) $merged['structure_id'] : null;
        $bankId = !empty($merged['seller_bank_account_id']) ? (int) $merged['seller_bank_account_id'] : null;
        $resolvedCurr = trim((string) ($merged['currency'] ?? ''));
        if ($resolvedCurr === '') {
            $resolvedCurr = DefaultCurrencyResolver::resolve($this->pdo);
        }
        $seller = $resolver->resolveSellerSnapshot($structureId, $bankId, $resolvedCurr);
        $payload['seller_snapshot_json'] = json_encode($seller, $jsonFlags);
        if (in_array($moduleName, ['invoices', 'proforma_invoices'], true)) {
            $payload['bank_account_iban'] ??= $seller['iban'] ?? null;
            $payload['seller_bank_account_id'] ??= $seller['bank_account_id'] ?? null;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $merged
     * @return array{0: array<string, mixed>, 1: ?int}
     */
    private function hydrateBuyerSnapshot(
        string $moduleName, array &$payload, array $existing, array $merged,
        InvoicePartySnapshotResolver $resolver, ?PermissionContext $actorContext = null,
    ): array {
        $jsonFlags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        $buyerCid = !empty($merged['company_id']) ? (int) $merged['company_id'] : null;
        $rawPersonId = $merged['contact_id'] ?? $merged['account_id'] ?? null;
        $buyerPid = !empty($rawPersonId) ? (int) $rawPersonId : null;
        $compChanged = array_key_exists('company_id', $payload)
            && (int) ($payload['company_id'] ?? 0) !== (int) ($existing['company_id'] ?? 0);
        $contChanged = array_key_exists('contact_id', $payload)
            && (int) ($payload['contact_id'] ?? 0) !== (int) ($existing['contact_id'] ?? 0);
        $rawBuyerSnap = (($compChanged || $contChanged) && empty($payload['buyer_snapshot_json']))
            ? null
            : ($payload['buyer_snapshot_json'] ?? $existing['buyer_snapshot_json'] ?? null);
        if ($buyerCid !== null && ($compChanged || empty($rawBuyerSnap)) && $this->pdo !== null) {
            $this->assertBuyerCompanyReadable(
                new SqlInvoicePersistenceRepository($this->pdo), $buyerCid, $actorContext
            );
        }
        [$buyerType, $basis, $buyer] = $resolver->resolveBuyerProfile([
            'company_id' => $buyerCid, 'contact_id' => $buyerPid,
            'buyer_entity_type' => $merged['buyer_entity_type'] ?? null, 'buyer_snapshot_json' => $rawBuyerSnap,
        ]);
        $payload['buyer_entity_type'] ??= $buyerType->value;
        if (in_array($moduleName, ['invoices', 'proforma_invoices'], true)) {
            $payload['calculation_basis'] ??= $basis->value;
        }
        $payload['buyer_snapshot_json'] = json_encode($buyer, $jsonFlags);

        return [$buyer, $buyerCid];
    }

    private function assertBuyerCompanyReadable(
        SqlInvoicePersistenceRepository $repo,
        int $companyId,
        ?PermissionContext $actorContext,
    ): void {
        if ($this->permissionGuard === null || $actorContext === null) {
            return;
        }
        $company = $repo->findCompanyById($companyId);
        if ($company !== null) {
            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $company, 'companies', $actorContext, $this->permissionGuard, 'read'
            );
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $merged
     * @param array<string, mixed> $buyer
     */
    private function hydrateSecondaryRoleSnapshots(
        string $moduleName, array &$payload, array $existing, array $merged,
        DocumentCounterpartySnapshotService $partyRoles, array $buyer, ?PermissionContext $actorContext = null,
    ): void {
        $buyerCid = !empty($merged['company_id']) ? (int) $merged['company_id'] : null;
        $jsonFlags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        [$recCid, $recSnap] = $partyRoles->resolveSecondaryPartyRole(
            !empty($merged['recipient_company_id']) ? (int) $merged['recipient_company_id'] : null,
            2,
            self::pickSubmittedRoleSnapshot($payload, $existing, 'recipient_company_id', 'recipient_snapshot_json'),
            $buyer,
            $buyerCid,
            $actorContext
        );
        [$payCid, $paySnap] = $partyRoles->resolveSecondaryPartyRole(
            !empty($merged['payer_company_id']) ? (int) $merged['payer_company_id'] : null,
            5,
            self::pickSubmittedRoleSnapshot($payload, $existing, 'payer_company_id', 'payer_snapshot_json'),
            $buyer,
            $buyerCid,
            $actorContext
        );
        if (array_key_exists('recipient_company_id', $payload)
            || array_key_exists('recipient_snapshot_json', $payload)
        ) {
            $payload['recipient_company_id'] = $recCid;
            $payload['recipient_snapshot_json'] = $recSnap !== null ? json_encode($recSnap, $jsonFlags) : null;
        }
        if (array_key_exists('payer_company_id', $payload) || array_key_exists('payer_snapshot_json', $payload)) {
            $payload['payer_company_id'] = $payCid;
            $payload['payer_snapshot_json'] = $paySnap !== null ? json_encode($paySnap, $jsonFlags) : null;
        }
        if ($moduleName === 'invoices') {
            $thirdParties = DocumentCounterpartySnapshotService::buildThirdPartiesList(
                $recSnap, $paySnap, $merged['third_parties_json'] ?? null
            );
            $payload['third_parties_json'] = $thirdParties !== [] ? json_encode($thirdParties, $jsonFlags) : null;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     */
    private static function pickSubmittedRoleSnapshot(
        array $payload, array $existing, string $idKey, string $snapKey
    ): mixed {
        if (array_key_exists($snapKey, $payload)) {
            return $payload[$snapKey];
        }
        return array_key_exists($idKey, $payload) ? null : ($existing[$snapKey] ?? null);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function hydrateNewPayment(array $payload): array
    {
        $amt = BigDecimal::of((string) ($payload['amount'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
        $alloc = BigDecimal::of((string) ($payload['allocated_amount'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
        $payload['allocated_amount'] = $alloc->__toString();
        $payload['unallocated_amount'] = $amt->minus($alloc)->toScale(2, RoundingMode::HalfUp)->__toString();
        $payload['settlement_state'] ??= $alloc->isZero() ? 'recorded' : 'partially_allocated';

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function ensureDefaultCurrency(array $payload, string $tableName): array
    {
        if (trim((string) ($payload['currency'] ?? '')) !== '') {
            return $payload;
        }
        $prefix = '';
        if (preg_match('/^([a-z0-9]+_)(?:mod|core)_/i', $tableName, $m) === 1) {
            $prefix = strtolower($m[1]);
        }
        $resolved = DefaultCurrencyResolver::resolve($this->pdo, $prefix !== '' ? $prefix : null);
        if ($resolved !== '') {
            $payload['currency'] = $resolved;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function initializeDocumentRemainingBalance(array $payload): array
    {
        if (isset($payload['grand_total']) && !isset($payload['remaining_amount'])) {
            $gross = BigDecimal::of((string) $payload['grand_total']);
            $paid = BigDecimal::of((string) ($payload['paid_amount'] ?? '0.00'));
            $rem = $gross->minus($paid)->toScale(2, RoundingMode::HalfUp);
            $payload['remaining_amount'] = ($rem->isNegative() ? BigDecimal::zero()->toScale(2) : $rem)->__toString();
        }

        return $payload;
    }
}
