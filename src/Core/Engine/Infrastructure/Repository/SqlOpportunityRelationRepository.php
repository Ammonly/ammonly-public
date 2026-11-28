<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use Exception;
use PDO;

/**
 * Infrastructure SQL persistence for Opportunity-to-Contact/Product/Service relations (`c_rel_opportunities_*`).
 */
final readonly class SqlOpportunityRelationRepository
{
    public function linkContact(PDO $pdo, int $opportunityId, int $contactId, string $tablePrefix): void
    {
        $table = SqlIdentifierValidator::quote($tablePrefix . 'rel_opportunities_contacts_records');
        try {
            $exists = $pdo->prepare(
                "SELECT 1 FROM {$table} WHERE `opportunity_id` = :opp AND `contact_id` = :cnt LIMIT 1"
            );
            $params = [':opp' => $opportunityId, ':cnt' => $contactId];
            if ($exists !== false && $this->rowMissing($exists, $params)) {
                $stmt = $pdo->prepare(
                    "INSERT INTO {$table} (`opportunity_id`, `contact_id`, `role`) VALUES (:opp, :cnt, :role)"
                );
                if ($stmt !== false) {
                    $stmt->execute([':opp' => $opportunityId, ':cnt' => $contactId, ':role' => 'Shop Customer']);
                }
            }
        } catch (Exception $e) {
            error_log('[SqlOpportunityRelationRepository] opportunity contact link skipped: ' . $e->getMessage());
        }
    }

    public function linkCatalogEntity(
        PDO $pdo,
        int $opportunityId,
        string $kind,
        int $entityId,
        float $quantity,
        ?float $priceOverride,
        string $tablePrefix
    ): void {
        $relTable = SqlIdentifierValidator::quote(
            $tablePrefix . ($kind === 'service'
                ? 'rel_opportunities_services_records'
                : 'rel_opportunities_products_records')
        );
        $fkColumn = SqlIdentifierValidator::quote($kind === 'service' ? 'service_id' : 'product_id');
        $price = $priceOverride ?? $this->lookupEntityPrice($pdo, $kind, $entityId, $tablePrefix);

        try {
            $exists = $pdo->prepare(
                "SELECT 1 FROM {$relTable} WHERE `opportunity_id` = :opp AND {$fkColumn} = :ent LIMIT 1"
            );
            $params = [':opp' => $opportunityId, ':ent' => $entityId];
            if ($exists !== false && $this->rowMissing($exists, $params)) {
                $stmt = $pdo->prepare(
                    "INSERT INTO {$relTable} (`opportunity_id`, {$fkColumn}, `quantity`, `price`) "
                    . 'VALUES (:opp, :ent, :qty, :price)'
                );
                if ($stmt !== false) {
                    $stmt->execute([
                        ':opp'   => $opportunityId,
                        ':ent'   => $entityId,
                        ':qty'   => $quantity,
                        ':price' => $price,
                    ]);
                }
            }
        } catch (Exception $e) {
            error_log('[SqlOpportunityRelationRepository] opportunity entity link skipped: ' . $e->getMessage());
        }
    }

    private function lookupEntityPrice(PDO $pdo, string $kind, int $entityId, string $tablePrefix): float
    {
        $table = SqlIdentifierValidator::quote(
            $tablePrefix . ($kind === 'service' ? 'mod_services_records' : 'mod_products_records')
        );
        $resolved = 0.0;
        try {
            $stmt = $pdo->prepare(
                "SELECT `sales_price` FROM {$table} WHERE `id` = :id AND `special_access` != 3 LIMIT 1"
            );
            if ($stmt !== false) {
                $stmt->execute([':id' => $entityId]);
                $val = $stmt->fetchColumn();
                $resolved = $val !== false ? (float) $val : 0.0;
            }
        } catch (Exception $e) {
            error_log('[SqlOpportunityRelationRepository] price lookup skipped: ' . $e->getMessage());
        }

        return $resolved;
    }

    /** @param array<string, int> $params */
    private function rowMissing(\PDOStatement $stmt, array $params): bool
    {
        $stmt->execute($params);

        return $stmt->fetchColumn() === false;
    }
}
