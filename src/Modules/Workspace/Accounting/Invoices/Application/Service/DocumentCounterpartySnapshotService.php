<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\CounterpartyRolesTransformer;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;

/**
 * Resolves and normalizes multi-party document counterparty snapshots (`Buyer`, `Recipient` Rola=2, `Payer` Rola=5)
 * with CBAC/BOLA verification and automatic collapse of redundant self-references (`recipient/payer == buyer -> null`).
 */
final readonly class DocumentCounterpartySnapshotService
{
    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
        private InvoicePartySnapshotResolver $partyResolver,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Resolves an authorized snapshot payload for UI copy-on-select (`GET /api/v1/accounting/counterparty-snapshot`).
     *
     * @return array<string, mixed>
     */
    public function resolveAuthorizedEntitySnapshot(
        string $entityType,
        int $entityId,
        PermissionContext $context,
    ): array {
        $isPerson = strtolower(trim($entityType)) === 'person' || strtolower(trim($entityType)) === 'contact';
        $targetModule = $isPerson ? 'contacts' : 'companies';
        if (
            !$context->isAuthenticated()
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($context, 'module', $targetModule)
        ) {
            throw PermissionDeniedException::superuserRequired($targetModule);
        }

        $row = $isPerson
            ? $this->repository->findContactById($entityId)
            : $this->repository->findCompanyById($entityId);
        if ($row === null) {
            throw RecordNotFoundException::forId($targetModule, $entityId);
        }
        InvoiceRecordAuthorizationGuard::assertRecordAccessible(
            $row,
            $targetModule,
            $context,
            $this->permissionGuard,
            'read'
        );

        if ($isPerson) {
            [, , $snap] = $this->partyResolver->resolveBuyerProfile([
                'contact_id' => $entityId,
                'buyer_entity_type' => 'person',
            ]);

            return $snap;
        }

        return $this->partyResolver->buildCompanyBuyerSnapshot($row);
    }

    /**
     * Resolves an optional Recipient (`role=2`) or Payer (`role=5`) snapshot, collapsing self-duplicates to `null`.
     *
     * @param array<string, mixed> $buyerSnapshot
     * @return array{0: ?int, 1: ?array<string, mixed>}
     */
    public function resolveSecondaryPartyRole(
        ?int $roleCompanyId,
        int $fa3Role,
        mixed $rawExistingSnapshot,
        array $buyerSnapshot,
        ?int $buyerCompanyId,
        ?PermissionContext $context = null,
    ): array {
        $existing = CounterpartyRolesTransformer::decodeSnapshot($rawExistingSnapshot);
        $cid = ($roleCompanyId !== null && $roleCompanyId > 0) ? $roleCompanyId : null;
        $snap = $existing;
        if ($cid !== null && ($snap === [] || empty($snap['name']) || ((int) ($snap['source_id'] ?? $cid) !== $cid))) {
            $company = $this->resolveAuthorizedCompanyForRole($cid, $context);
            $snap = $company !== null ? $this->partyResolver->buildCompanyBuyerSnapshot($company) : $snap;
        }
        if ($snap === [] || empty($snap['name'])) {
            return [null, null];
        }
        $snap['source_id'] = $cid;
        $snap['role'] = $fa3Role;
        $isDuplicateBuyer = $cid !== null
            && $buyerCompanyId !== null
            && $cid === $buyerCompanyId
            && CounterpartyRolesTransformer::areSnapshotsEquivalent($buyerSnapshot, $snap);

        return $isDuplicateBuyer ? [null, null] : [$cid, $snap];
    }

    /** @return array<string, mixed>|null */
    private function resolveAuthorizedCompanyForRole(int $companyId, ?PermissionContext $context): ?array
    {
        if (
            $this->permissionGuard !== null
            && $context !== null
            && (!$context->isAuthenticated() || !$this->permissionGuard->canView($context, 'module', 'companies'))
        ) {
            throw PermissionDeniedException::superuserRequired('companies');
        }
        $company = $this->repository->findCompanyById($companyId);
        if ($company !== null && $this->permissionGuard !== null && $context !== null) {
            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $company, 'companies', $context, $this->permissionGuard, 'read'
            );
        }

        return $company;
    }

    /**
     * Synthesizes `FA(3) Podmiot3` (`third_parties_json`) entries from Recipient (`Rola=2`) and Payer (`Rola=5`).
     *
     * @param array<string, mixed>|null $recipientSnap
     * @param array<string, mixed>|null $payerSnap
     * @return list<array<string, mixed>>
     */
    public static function buildThirdPartiesList(
        ?array $recipientSnap,
        ?array $payerSnap,
        mixed $existingThirdParties = null,
    ): array {
        $preserved = [];
        foreach (self::decodeThirdPartyEntries($existingThirdParties) as $item) {
            if (is_array($item) && !in_array((int) ($item['role'] ?? 0), [2, 5], true)) {
                $preserved[] = $item;
            }
        }
        $out = [];
        if ($recipientSnap !== null && !empty($recipientSnap['name'])) {
            $out[] = $recipientSnap + ['role' => 2];
        }
        if ($payerSnap !== null && !empty($payerSnap['name'])) {
            $out[] = $payerSnap + ['role' => 5];
        }

        return [...$out, ...$preserved];
    }

    /** @return list<mixed> */
    private static function decodeThirdPartyEntries(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values($raw);
        }
        if (is_string($raw) && trim($raw) !== '') {
            $parsed = json_decode($raw, true);
            return is_array($parsed) ? array_values($parsed) : [];
        }

        return [];
    }
}
