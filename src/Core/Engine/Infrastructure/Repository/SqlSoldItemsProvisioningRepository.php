<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;
use PDOException;

/**
 * Infrastructure SQL repository persisting provisioned Sold Items (`{prefix}mod_sold_items_records`)
 * created during Quote or Cart order conversion.
 */
final readonly class SqlSoldItemsProvisioningRepository
{
    /**
     * @param array<string, mixed> $payload
     */
    public function insertSoldItem(PDO $pdo, string $prefix, array $payload): void
    {
        $table = SqlIdentifierValidator::quote($prefix . 'mod_sold_items_records');
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO {$table}
                 (`sold_item_no`, `sold_item_name`, `item_type`, `catalog_item_ref`, `status`,
                  `company_id`, `product_id`, `service_id`, `digital_id`, `order_id`,
                  `quantity`, `sold_date`, `owner`, `created_by`, `special_access`)
                 VALUES (:no, :name, :type, :ref, :status, :comp, :prd, :srv, :dig, :ord,
                         :qty, CURRENT_DATE, :own, :cb, 1)"
            );
            if ($stmt === false) {
                return;
            }
            $stmt->execute([
                ':no'     => (string) $payload['sold_item_no'],
                ':name'   => (string) $payload['sold_item_name'],
                ':type'   => (string) $payload['item_type'],
                ':ref'    => $payload['catalog_item_ref'] ?? null,
                ':status' => (string) ($payload['status'] ?? 'active'),
                ':comp'   => $payload['company_id'] ?? null,
                ':prd'    => $payload['product_id'] ?? null,
                ':srv'    => $payload['service_id'] ?? null,
                ':dig'    => $payload['digital_id'] ?? null,
                ':ord'    => (int) $payload['order_id'],
                ':qty'    => max(1, (int) ($payload['quantity'] ?? 1)),
                ':own'    => (int) $payload['owner_id'],
                ':cb'     => (int) $payload['owner_id'],
            ]);
        } catch (PDOException $e) {
            error_log('[SqlSoldItemsProvisioningRepository] sold_items provisioning skipped: ' . $e->getMessage());
        }
    }
}
