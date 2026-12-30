<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use App\Core\Security\Identity\ActorEmailVerificationInspector;

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Portal\Account\Domain\Repository\CmsOrderRefundLedgerRepositoryInterface;
use App\Core\Tier\Application\Service\ActiveTierContext;
use PDO;

/**
 * PDO repository enforcing customer email verification, BOLA ownership, `FOR UPDATE` locking,
 * and cumulative order refund totals for aftersales returns & withdrawals.
 */
final readonly class SqlTierOrderRefundLedgerRepository implements CmsOrderRefundLedgerRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
    }

    /** @return array<string, mixed>|null */
    public function findVerifiedCustomerOrder(int $orderId, int $customerId, bool $forUpdate = false): ?array
    {
        if ($orderId <= 0 || $customerId <= 0) {
            return null;
        }
        $tier = ActiveTierContext::tier($this->tablePrefix);
        $usersTable = $tier->moduleTable('users');
        $hasIdentitySchema = SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable) !== []
            || SqlTableSchemaHelper::getTableColumns(
                $this->pdo,
                ActorEmailVerificationInspector::tableName($this->tablePrefix)
            ) !== [];
        if (
            $hasIdentitySchema
            && !ActorEmailVerificationInspector::isCustomerEmailVerified(
                $this->pdo,
                $customerId,
                $this->tablePrefix
            )
        ) {
            return null;
        }

        $ordersTable = $tier->moduleTable('orders');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $ownerCol = isset($cols['user_id']) ? 'user_id' : 'customer_id';
        $optCols = [
            'status', 'payment_status', 'discount_gross', 'total_gross',
            'shipping_cost_gross', 'delivered_at', 'updated_at',
            'billing_country', 'shipping_country',
        ];
        $extra = array_values(array_filter($optCols, static fn(string $c): bool => isset($cols[$c])));
        $select = '`id`, `order_number`, `created_at`'
            . ($extra !== [] ? ', `' . implode('`, `', $extra) . '`' : '');
        $lock = $forUpdate && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            ? ' FOR UPDATE'
            : '';
        $quotedOrders = SqlIdentifierValidator::quote($ordersTable);
        $stmt = $this->pdo->prepare(
            "SELECT {$select} FROM {$quotedOrders} WHERE `id` = :oid AND `{$ownerCol}` = :cid LIMIT 1{$lock}"
        );
        $stmt->execute([':oid' => $orderId, ':cid' => $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function sumOrderItemsSubtotalGross(int $orderId): float
    {
        $orderItemsTable = ActiveTierContext::tier($this->tablePrefix)->moduleTable('order_items');
        if ($orderId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $orderItemsTable) === []) {
            return 0.0;
        }

        $quotedItems = SqlIdentifierValidator::quote($orderItemsTable);
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`unit_price_gross` * `quantity`), 0) FROM {$quotedItems} WHERE `order_id` = :oid"
        );
        $stmt->execute([':oid' => $orderId]);

        return round((float) $stmt->fetchColumn(), 2);
    }

    public function sumActiveRefundedGross(int $orderId): float
    {
        $returnsTable = ActiveTierContext::tier($this->tablePrefix)->moduleTable('returns');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $returnsTable);
        if ($orderId <= 0 || $cols === []) {
            return 0.0;
        }

        $amountCol = isset($cols['total_refund_gross']) ? 'total_refund_gross' : 'refund_amount';
        $quotedReturns = SqlIdentifierValidator::quote($returnsTable);
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`{$amountCol}`), 0) FROM {$quotedReturns} "
            . "WHERE `order_id` = :oid AND `status` NOT IN ('rejected', 'cancelled')"
        );
        $stmt->execute([':oid' => $orderId]);

        return round((float) $stmt->fetchColumn(), 2);
    }
}
