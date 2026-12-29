<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * PDO repository managing BOLA-scoped customer shopping lists and list items
 * (`<prefix>mod_shopping_lists_records` and `<prefix>mod_shopping_list_items_records`).
 */
final readonly class SqlCmsCustomerShoppingListRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    /** @param list<array<string, mixed>> $items */
    public function insertShoppingListWithItems(int $customerId, string $cleanName, array $items): int
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO `' . $this->listsTable() . '` (`customer_id`, `list_name`) VALUES (:cid, :nm)'
        );
        $ins->execute([':cid' => $customerId, ':nm' => $cleanName]);
        $listId = (int) $this->pdo->lastInsertId();

        if ($items !== []) {
            $tuples = [];
            $flat = [];
            foreach ($items as $it) {
                $tuples[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
                array_push(
                    $flat,
                    $listId,
                    $it['item_type'],
                    $it['product_id'],
                    $it['variant_id'],
                    $it['service_id'],
                    $it['item_name'],
                    $it['sku'],
                    $it['quantity']
                );
            }
            $this->pdo->prepare(
                'INSERT INTO `' . $this->listItemsTable() . '` '
                . '(`list_id`, `item_type`, `product_id`, `variant_id`, `service_id`, `item_name`, `sku`, `quantity`) '
                . 'VALUES ' . implode(', ', $tuples)
            )->execute($flat);
        }

        return $listId;
    }

    /** @return list<array<string, mixed>> */
    public function fetchShoppingLists(int $customerId): array
    {
        $listsTable = $this->listsTable();
        if ($customerId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $listsTable) === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT l.`id`, l.`list_name`, l.`created_at`, COUNT(i.`id`) AS `items_count` '
            . "FROM `{$listsTable}` l "
            . 'LEFT JOIN `' . $this->listItemsTable() . '` i ON i.`list_id` = l.`id` '
            . 'WHERE l.`customer_id` = :cid AND l.`special_access` = 1 '
            . 'GROUP BY l.`id`, l.`list_name`, l.`created_at` ORDER BY l.`id` DESC LIMIT 25'
        );
        $stmt->execute([':cid' => $customerId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return ?list<array<string, mixed>> `null` when shopping list is not owned by customer */
    public function fetchOwnedShoppingListItems(int $listId, int $customerId): ?array
    {
        $chk = $this->pdo->prepare(
            'SELECT `id` FROM `' . $this->listsTable() . '` '
            . 'WHERE `id` = :lid AND `customer_id` = :cid AND `special_access` = 1 LIMIT 1'
        );
        $chk->execute([':lid' => $listId, ':cid' => $customerId]);
        if (!$chk->fetchColumn()) {
            return null;
        }
        $itemsStmt = $this->pdo->prepare(
            'SELECT `item_type`, `product_id`, `variant_id`, `service_id`, `quantity` '
            . 'FROM `' . $this->listItemsTable() . '` WHERE `list_id` = :lid'
        );
        $itemsStmt->execute([':lid' => $listId]);

        /** @var list<array<string, mixed>> */
        return $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function listsTable(): string
    {
        return $this->tablePrefix . 'mod_shopping_lists_records';
    }

    private function listItemsTable(): string
    {
        return $this->tablePrefix . 'mod_shopping_list_items_records';
    }
}
