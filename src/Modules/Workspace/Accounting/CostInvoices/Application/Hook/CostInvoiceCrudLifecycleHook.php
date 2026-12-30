<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\CostInvoices\Domain\Service\CostInvoiceDeduplicationKeyBuilder;
use App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository\SqlCostInvoiceDeduplicationRepository;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PDO;

/**
 * Enforces default currency, remaining balance initialization, and transactional `dedup_business_key`
 * duplicate prevention across Universal CRUD `before_create` and `before_update` operations on `#72 cost_invoices`.
 */
final readonly class CostInvoiceCrudLifecycleHook implements RecordLifecycleHookInterface
{
    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return $moduleName === 'cost_invoices' && in_array($phase, ['before_create', 'before_update'], true);
    }

    public function handle(RecordLifecycleHookContext $hookContext): array
    {
        $payload = $hookContext->payload;
        $snapshot = $hookContext->snapshot ?? [];

        if ($hookContext->phase === 'before_create') {
            $payload = $this->ensureDefaultCurrency($payload, $hookContext->module->tableName);
            $payload = $this->initializeRemainingBalance($payload);
        }

        $merged = array_merge($snapshot, $payload);
        $businessKey = CostInvoiceDeduplicationKeyBuilder::buildBusinessKey(
            (string) ($merged['seller_nip'] ?? ''),
            (string) ($merged['invoice_number'] ?? ''),
            (string) ($merged['invoice_kind'] ?? 'VAT'),
            (string) ($merged['seller_name'] ?? ''),
            (string) ($merged['issue_date'] ?? ''),
            (string) ($merged['grand_total'] ?? '')
        );
        if ($businessKey === null) {
            return $payload;
        }
        $payload['dedup_business_key'] = $businessKey;

        if ($this->pdo !== null) {
            $prefix = preg_match('/^([a-z\d]+_)(?:mod|core)_/i', $hookContext->module->tableName, $m) === 1
                ? strtolower($m[1])
                : AppTier::PREFIX_WORKSPACE;
            $excludeId = ($hookContext->phase === 'before_update' && isset($snapshot['id']))
                ? (int) $snapshot['id']
                : null;
            $dedupRepo = new SqlCostInvoiceDeduplicationRepository($this->pdo, $this->permissionGuard, $prefix);
            $duplicate = $dedupRepo->findDuplicateForCandidate(
                array_merge($merged, ['dedup_business_key' => $businessKey]),
                $hookContext->actorContext,
                $excludeId,
                true
            );
            if ($duplicate !== null) {
                throw new ValidationException([
                    'invoice_number' => (string) ($duplicate['message'] ?? 'Duplicate purchase invoice exists.'),
                ]);
            }
        }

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
        $prefix = preg_match('/^([a-z\d]+_)(?:mod|core)_/i', $tableName, $m) === 1 ? strtolower($m[1]) : null;
        $resolved = DefaultCurrencyResolver::resolve($this->pdo, $prefix);
        if ($resolved !== '') {
            $payload['currency'] = $resolved;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function initializeRemainingBalance(array $payload): array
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
