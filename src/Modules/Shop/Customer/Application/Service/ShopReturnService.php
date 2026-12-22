<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Core\Translation\Infrastructure\Source\ExactCatalogMessageLookup;
use App\Core\Translation\Infrastructure\Source\ModularPhpMessageSource;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\Shop\Customer\Domain\Exception\ShopAftersalesException;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopReturnRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Shared\Domain\Validation\IbanValidator;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Service managing consumer returns (contract withdrawals, statutory floor >= 14d) and statement generation.
 */
final readonly class ShopReturnService
{
    private StorefrontConfigService $configService;
    private SqlShopReturnRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?StorefrontConfigService $configService = null,
        ?string $tablePrefix = null,
        ?SqlShopReturnRepository $repository = null
    ) {
        $this->configService = $configService ?? new StorefrontConfigService(
            new SqlStorefrontLayoutRepository($pdo, $tablePrefix)
        );
        $this->repository = $repository ?? new SqlShopReturnRepository($pdo, $tablePrefix);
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

        $orderRow = ShopOrderRefundCapCalculator::findCustomerOrder($this->pdo, $orderId, $customerId);
        if ($orderRow === null) {
            throw new ShopAftersalesException('Order not found or insufficient permissions to return it.');
        }
        ShopOrderRefundCapCalculator::assertOrderReturnable($orderRow);

        $windowDays = $this->resolveReturnWindowDays();
        $referenceDate = new DateTimeImmutable(ShopOrderRefundCapCalculator::resolveWithdrawalStartDate($orderRow));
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
            $orderRow = ShopOrderRefundCapCalculator::findCustomerOrder($this->pdo, $orderId, $customerId, true)
                ?? throw new ShopAftersalesException('Order not found or insufficient permissions to return it.');
            ShopOrderRefundCapCalculator::assertOrderReturnable($orderRow);
            $remainingCap = ShopOrderRefundCapCalculator::resolveRemainingOrderRefundCap(
                $this->pdo,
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
            (new ShopSyncOutboxService(
                new SqlShopSyncOutboxRepository($this->pdo),
                $this->pdo
            ))->enqueueImmediateSync('shop_return', $returnId, 'create');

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
        $itemsSubtotal = ShopOrderRefundCapCalculator::fetchOrderItemsSubtotalGross($this->pdo, $orderId);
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
            $prorated = ShopOrderRefundCapCalculator::computeProratedLineRefund(
                round($unitPrice * $qty, 2), $itemsSubtotal, $orderRow
            );
            $lineRefund = ShopOrderRefundCapCalculator::clampLineRefundToCap($prorated, $remainingCap);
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
        $pfx = SqlShopCheckoutLogisticsRepository::resolveDocumentPrefix($this->pdo, 'returns');

        return sprintf('%s-%s-%s', $pfx, (new DateTimeImmutable())->format('Ym'), strtoupper(bin2hex(random_bytes(2))));
    }

    private function resolveIbanErrorMessage(): string
    {
        $locale = strtolower(substr($this->configService->defaultLocale(), 0, 2)) ?: 'en';
        $translationsDir = dirname(__DIR__, 5) . '/resources/translations';
        if (is_dir($translationsDir)) {
            $lookup = new ExactCatalogMessageLookup(new ModularPhpMessageSource($translationsDir));
            $translated = $lookup->findExactMessage('shop_iban_invalid_msg', 'shop', $locale);
            if ($translated !== null) {
                return $translated;
            }
        }

        return IbanValidator::DEFAULT_INVALID_MESSAGE;
    }
}
