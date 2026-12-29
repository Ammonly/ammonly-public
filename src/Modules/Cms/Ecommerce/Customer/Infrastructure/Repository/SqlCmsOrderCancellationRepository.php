<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Cart\Infrastructure\Repository\SqlCmsCartWalletAndSavedRepository;
use PDO;

/**
 * Atomic transactional cancellation for unpaid storefront orders, blocking gateway-settled or digital orders.
 */
final readonly class SqlCmsOrderCancellationRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    public function cancelUnpaidCustomerOrder(int $orderId, int $customerId): bool
    {
        if ($orderId <= 0 || $customerId <= 0 || $this->hasDigitalDeliveries($orderId)) {
            return false;
        }
        $ordersTable = $this->ordersTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $access = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $paidGuard = $this->buildPaidAmountGuard($cols);

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $upd = $this->pdo->prepare(
                "UPDATE `{$ordersTable}` SET `status` = 'cancelled' "
                . 'WHERE `id` = :oid AND `user_id` = :uid '
                . "AND `status` IN ('new', 'pending', 'placed', 'confirmed') "
                . "AND `payment_status` = 'pending'{$access}{$paidGuard}"
            );
            $upd->execute([':oid' => $orderId, ':uid' => $customerId]);
            if ($upd->rowCount() <= 0) {
                if ($ownTx) {
                    $this->pdo->commit();
                }
                return false;
            }
            $walletRepo = new SqlCmsCartWalletAndSavedRepository($this->pdo, $this->tablePrefix);
            $walletRepo->voidOrderEscrowRows($orderId);
            $walletRepo->restoreCancelledOrderStockAndCredit($orderId);
            if ($ownTx) {
                $this->pdo->commit();
            }

            return true;
        } catch (\Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function hasDigitalDeliveries(int $orderId): bool
    {
        $deliveriesTable = $this->tablePrefix . 'mod_digital_deliveries_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $deliveriesTable) === []) {
            return false;
        }
        $stmt = $this->pdo->prepare("SELECT 1 FROM `{$deliveriesTable}` WHERE `order_id` = :oid LIMIT 1");
        $stmt->execute([':oid' => $orderId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $cols */
    private function buildPaidAmountGuard(array $cols): string
    {
        if (!isset($cols['paid_amount_gross'])) {
            return '';
        }

        return isset($cols['ewallet_used_gross'])
            ? ' AND COALESCE(`paid_amount_gross`, 0) <= COALESCE(`ewallet_used_gross`, 0)'
            : ' AND COALESCE(`paid_amount_gross`, 0) <= 0';
    }

    private function ordersTable(): string
    {
        return $this->tablePrefix . 'mod_orders_records';
    }
}
