<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Translation\Infrastructure\Source\ExactCatalogMessageLookup;
use App\Core\Translation\Infrastructure\Source\ModularPhpMessageSource;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsCheckoutLogisticsRepository;
use App\Modules\Cms\Ecommerce\Customer\Domain\Exception\CmsAftersalesException;
use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\CmsOrderRefundLedgerRepositoryInterface;
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\{
    SqlCmsOrderRefundLedgerRepository,
    SqlCmsReturnRepository
};
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use App\Shared\Domain\Validation\IbanValidator;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Service managing consumer returns (contract withdrawals, statutory floor >= 14d) and statement generation.
 */
final readonly class CmsReturnService
{
    private CmsConfigService $configService;
    private SqlCmsReturnRepository $repository;
    private CmsOrderRefundLedgerRepositoryInterface $refundLedgerRepository;

    public function __construct(
        private PDO $pdo,
        ?CmsConfigService $configService = null,
        ?string $tablePrefix = null,
        ?SqlCmsReturnRepository $repository = null,
        ?CmsOrderRefundLedgerRepositoryInterface $refundLedgerRepository = null,
    ) {
        $this->configService = $configService ?? new CmsConfigService(
            new SqlCmsLayoutRepository($pdo, $tablePrefix)
        );
        $this->repository = $repository ?? new SqlCmsReturnRepository($pdo, $tablePrefix);
        $this->refundLedgerRepository = $refundLedgerRepository
            ?? new SqlCmsOrderRefundLedgerRepository($pdo, $tablePrefix);
    }

    public function resolveReturnWindowDays(): int
    {
        return max(14, $this->configService->returnWindowDays());
    }

    /**
     * Submits a new return request with anti-IDOR ownership check and cumulative quantity validation. The order
     * row is locked for the whole transaction, so parallel requests cannot both pass the quantity / refund-cap check.
     *
     * @param list<array{order_item_id: int, quantity: int}> $selectedItems
     * @return array{id: int, return_number: string, refund_amount: float, total_refund_gross: float}
     */
    public function createReturn(
        int $orderId, int $customerId, array $selectedItems, ?string $reason = null, ?string $refundIban = null
    ): array {
        if ($selectedItems === []) {
            throw new InvalidArgumentException('Please select at least one product to return.');
        }

        $orderRow = CmsOrderRefundCapCalculator::findCustomerOrder(
            $this->refundLedgerRepository,
            $orderId,
            $customerId
        );
        if ($orderRow === null) {
            throw new CmsAftersalesException('Order not found or insufficient permissions to return it.');
        }
        CmsOrderRefundCapCalculator::assertOrderReturnable($orderRow);

        $windowDays = $this->resolveReturnWindowDays();
        $referenceDate = new DateTimeImmutable(CmsOrderRefundCapCalculator::resolveWithdrawalStartDate($orderRow));
        if ($referenceDate < (new DateTimeImmutable())->modify(sprintf('-%d days', $windowDays))) {
            throw new InvalidArgumentException(sprintf(
                'The %d-day withdrawal period for this order has expired.',
                $windowDays
            ));
        }

        $orderCountry = (string) ($orderRow['billing_country']
            ?? $orderRow['shipping_country']
            ?? $this->configService->companyCountry());
        $cleanIban = IbanValidator::normalizeOrNull(
            $refundIban,
            $orderCountry,
            $this->resolveIbanErrorMessage()
        );
        $cleanReason = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $orderRow = CmsOrderRefundCapCalculator::findCustomerOrder(
                $this->refundLedgerRepository,
                $orderId,
                $customerId,
                true
            ) ?? throw new CmsAftersalesException('Order not found or insufficient permissions to return it.');
            CmsOrderRefundCapCalculator::assertOrderReturnable($orderRow);
            $remainingCap = CmsOrderRefundCapCalculator::resolveRemainingOrderRefundCap(
                $this->refundLedgerRepository,
                $orderId,
                $orderRow
            );
            $returnNumber = $this->generateReturnNumber();
            $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
            $returnId = $this->repository->insertReturnHeader(
                $returnNumber, $orderId, $customerId, $cleanReason, $cleanIban, $now
            );
            $totalRefundAmount = $this->insertReturnItems(
                $returnId, $orderId, $selectedItems, $orderRow, $remainingCap
            );
            $this->repository->updateReturnRefundTotal($returnId, $totalRefundAmount);

            if ($ownTx) {
                $this->pdo->commit();
            }
            (new CmsSyncOutboxService(null, $this->pdo))->enqueueImmediateSync('cms_return', $returnId, 'create');

            return [
                'id'                 => $returnId,
                'return_number'      => $returnNumber,
                'refund_amount'      => $totalRefundAmount,
                'total_refund_gross' => $totalRefundAmount,
            ];
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> */
    public function getCustomerReturns(int $customerId): array
    {
        return $this->repository->fetchCustomerReturns($customerId);
    }

    /** @return array<string, mixed>|null */
    public function getReturnDetails(int $returnId, int $customerId): ?array
    {
        return $this->repository->fetchReturnDetails($returnId, $customerId);
    }

    /**
     * @param list<array{order_item_id: int, quantity: int}> $selectedItems
     * @param array<string, mixed> $orderRow
     */
    private function insertReturnItems(
        int $returnId,
        int $orderId,
        array $selectedItems,
        array $orderRow,
        ?float $remainingCap
    ): float {
        $itemsSubtotal = CmsOrderRefundCapCalculator::fetchOrderItemsSubtotalGross(
            $this->refundLedgerRepository,
            $orderId
        );
        [$totalRefundAmount, $insertedCount] = [0.0, 0];
        foreach ($selectedItems as $si) {
            [$oiId, $qty] = [(int) $si['order_item_id'], max(1, (int) $si['quantity'])];
            $itemRow = $this->repository->findOrderItem($oiId, $orderId);
            if ($itemRow === null) {
                continue;
            }
            $remainingQty = (int) $itemRow['quantity'] - $this->repository->sumActiveReturnedQuantity($orderId, $oiId);
            if ($remainingQty <= 0 || $qty > $remainingQty) {
                throw new InvalidArgumentException(sprintf(
                    'Requested return quantity (%d) exceeds remaining returnable quantity (%d).',
                    $qty,
                    max(0, $remainingQty)
                ));
            }
            $unitPrice = (float) $itemRow['unit_price_gross'];
            $prorated = CmsOrderRefundCapCalculator::computeProratedLineRefund(
                round($unitPrice * $qty, 2), $itemsSubtotal, $orderRow
            );
            $lineRefund = CmsOrderRefundCapCalculator::clampLineRefundToCap($prorated, $remainingCap);
            $this->repository->persistReturnItem($returnId, $oiId, $itemRow, $qty, $unitPrice, $lineRefund);
            $totalRefundAmount += $lineRefund;
            $insertedCount++;
        }
        if ($insertedCount === 0) {
            throw new InvalidArgumentException('Selected items do not belong to this order.');
        }

        return round($totalRefundAmount, 2);
    }

    private function generateReturnNumber(): string
    {
        $pfx = SqlCmsCheckoutLogisticsRepository::resolveDocumentPrefix($this->pdo, 'returns');

        return sprintf('%s-%s-%s', $pfx, (new DateTimeImmutable())->format('Ym'), strtoupper(bin2hex(random_bytes(2))));
    }

    private function resolveIbanErrorMessage(): string
    {
        $locale = strtolower(substr($this->configService->defaultLocale(), 0, 2)) ?: 'en';
        $translationsDir = dirname(__DIR__, 6) . '/resources/translations';
        if (is_dir($translationsDir)) {
            $lookup = new ExactCatalogMessageLookup(new ModularPhpMessageSource($translationsDir));
            $translated = $lookup->findExactMessage('shop_iban_invalid_msg', 'cms', $locale);
            if ($translated !== null) {
                return $translated;
            }
        }

        return IbanValidator::DEFAULT_INVALID_MESSAGE;
    }
}
