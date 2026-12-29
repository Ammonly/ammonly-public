<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\InvoicePayments\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\RelationMmLinkHookInterface;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\InvoicePayments\Application\Service\DocumentLineageSettlementCalculator;
use App\Modules\Workspace\Accounting\InvoicePayments\Application\Service\InvoicePaymentSettlementService;
use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\SqlInvoicePaymentSettlementRepository;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use PDO;

/**
 * Automatically reconciles payment allocations and document balances whenever a CRM Payment (`#74`)
 * is linked via Ammonly's M:M Relation UI to `#70`, `#72`, `#73`, or `#69`.
 */
final readonly class InvoicePaymentMmLinkHook implements RelationMmLinkHookInterface
{
    private const array SUPPORTED_DOC_MODULES = [
        'invoices',
        'cost_invoices',
        'proforma_invoices',
        'orders',
    ];

    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    public function beforeLink(
        ModuleMetadata $sourceModule,
        int $sourceRecordId,
        ModuleMetadata $targetModule,
        int $targetRecordId,
        ?PermissionContext $context = null,
    ): ?array {
        if ($this->pdo === null) {
            return null;
        }
        $state = null;
        if (
            $sourceModule->name === 'invoice_payments'
            && in_array($targetModule->name, self::SUPPORTED_DOC_MODULES, true)
        ) {
            $state = [
                'payment_id' => $sourceRecordId,
                'target_module' => $targetModule->name,
                'target_id' => $targetRecordId,
            ];
        } elseif (
            $targetModule->name === 'invoice_payments'
            && in_array($sourceModule->name, self::SUPPORTED_DOC_MODULES, true)
        ) {
            $state = [
                'payment_id' => $targetRecordId,
                'target_module' => $sourceModule->name,
                'target_id' => $sourceRecordId,
            ];
        }

        if ($state !== null) {
            $this->assertAuthorizedAndCurrenciesMatchOnLink($state, $context);
        }

        return $state;
    }

    /** @param array{payment_id: int, target_module: string, target_id: int} $state */
    private function assertAuthorizedAndCurrenciesMatchOnLink(array $state, ?PermissionContext $context): void
    {
        if ($this->pdo === null) {
            return;
        }
        $repo = new SqlInvoicePaymentSettlementRepository($this->pdo);
        $pfx = $repo->prefix();
        $spec = DocumentLineageSettlementCalculator::TARGET_SPECS[$state['target_module']] ?? null;
        if (
            $spec === null
            || !$repo->hasTable($pfx . 'mod_invoice_payments_records')
            || !$repo->hasTable($pfx . $spec['table'])
        ) {
            return;
        }
        $pay = $repo->findRowForUpdate($pfx . 'mod_invoice_payments_records', $state['payment_id']);
        $doc = $repo->findRowForUpdate($pfx . $spec['table'], $state['target_id']);
        if ($this->permissionGuard !== null && $context !== null) {
            if ($pay !== null) {
                InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                    $pay, 'invoice_payments', $context, $this->permissionGuard, 'edit'
                );
            }
            if ($doc !== null) {
                InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                    $doc, $state['target_module'], $context, $this->permissionGuard, 'edit'
                );
            }
        }
        if ($pay !== null && $doc !== null && InvoicePaymentSettlementService::currenciesDiffer($pay, $doc)) {
            throw new ValidationException([
                'currency' => 'Payment currency differs from the target document currency.',
            ]);
        }
    }

    public function afterLink(array $state, ?PermissionContext $context = null): void
    {
        unset($context);
        if ($this->pdo === null) {
            return;
        }
        $targetModule = (string) ($state['target_module'] ?? '');
        $targetId = (int) ($state['target_id'] ?? 0);
        $paymentId = (int) ($state['payment_id'] ?? 0);
        if ($targetModule === '' || $targetId <= 0 || $paymentId <= 0) {
            return;
        }
        (new InvoicePaymentSettlementService($this->pdo))->syncAutoAllocationOnMmLink(
            $targetModule,
            $targetId,
            $paymentId
        );
    }
}
