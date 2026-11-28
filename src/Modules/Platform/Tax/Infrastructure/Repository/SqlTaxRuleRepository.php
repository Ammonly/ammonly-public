<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Tax\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Repository\TenantAwareRepositoryTrait;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Tax\Domain\Model\TaxRule;
use App\Modules\Tax\Domain\Repository\TaxRateRepositoryInterface;
use App\Modules\Tax\Domain\Repository\TaxRuleRepositoryInterface;
use PDO;

/**
 * SQL/PDO repository for managing TaxRule entities.
 */
final readonly class SqlTaxRuleRepository implements TaxRuleRepositoryInterface
{
    use TenantAwareRepositoryTrait;

    private string $tablePrefix;

    /**
     * SqlTaxRuleRepository constructor.
     */
    public function __construct(
        protected PDO $pdo,
        private TaxRateRepositoryInterface $taxRateRepo,
        ?string $tablePrefix = null,
        protected ?InstanceContextManagerInterface $instanceManager = null,
        protected ?PDO $userPdo = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * @inheritDoc
     */
    public function findById(int $id): ?TaxRule
    {
        $table = $this->quotedTable();
        $sql = "SELECT `id`, `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
                       `target_tax_rate_id`, `is_active`, `owner`, `created_at`, `updated_at`
                FROM {$table}
                WHERE `id` = :id AND `special_access` != 3
                LIMIT 1";

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->mapRowToEntity($row) : null;
    }

    /**
     * @inheritDoc
     */
    public function findAllActive(): array
    {
        return $this->findAll(['is_active' => 1]);
    }

    /**
     * @inheritDoc
     */
    public function findAll(array $filters = []): array
    {
        $table = $this->quotedTable();
        $where = [!empty($filters['is_active']) ? '`special_access` = 1' : '`special_access` != 3'];
        $params = [];

        if (isset($filters['is_active'])) {
            $where[] = '`is_active` = :is_active';
            $params[':is_active'] = (int) $filters['is_active'];
        }

        $whereSql = implode(' AND ', $where);
        $sql = "SELECT `id`, `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
                       `target_tax_rate_id`, `is_active`, `owner`, `created_at`, `updated_at`
                FROM {$table}
                WHERE {$whereSql}
                ORDER BY `priority` ASC, `id` ASC";

        $stmt = $this->getPdo()->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();

        $rules = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rules[] = $this->mapRowToEntity($row);
        }

        return $rules;
    }

    /**
     * @inheritDoc
     */
    public function save(TaxRule $taxRule): TaxRule
    {
        $table = $this->quotedTable();

        if ($taxRule->id !== null && $taxRule->id > 0) {
            $sql = "UPDATE {$table} SET
                        `rule_name` = :rule_name,
                        `priority` = :priority,
                        `customer_type` = :customer_type,
                        `geo_zone` = :geo_zone,
                        `item_type` = :item_type,
                        `target_tax_rate_id` = :target_tax_rate_id,
                        `is_active` = :is_active,
                        `owner` = :owner
                    WHERE `id` = :id";
            $stmt = $this->getPdo()->prepare($sql);
            $stmt->bindValue(':id', $taxRule->id, PDO::PARAM_INT);
        } else {
            $sql = "INSERT INTO {$table} (
                        `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
                        `target_tax_rate_id`, `is_active`, `owner`
                    ) VALUES (
                        :rule_name, :priority, :customer_type, :geo_zone, :item_type,
                        :target_tax_rate_id, :is_active, :owner
                    )";
            $stmt = $this->getPdo()->prepare($sql);
        }

        $stmt->bindValue(':rule_name', $taxRule->ruleName, PDO::PARAM_STR);
        $stmt->bindValue(':priority', $taxRule->priority, PDO::PARAM_INT);
        $stmt->bindValue(':customer_type', $taxRule->customerType, PDO::PARAM_STR);
        $stmt->bindValue(':geo_zone', $taxRule->geoZone, PDO::PARAM_STR);
        $stmt->bindValue(':item_type', $taxRule->itemType, PDO::PARAM_STR);
        $stmt->bindValue(':target_tax_rate_id', $taxRule->targetTaxRateId, PDO::PARAM_INT);
        $stmt->bindValue(':is_active', $taxRule->isActive ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $taxRule->owner, PDO::PARAM_INT);
        $stmt->execute();

        if ($taxRule->id === null || $taxRule->id <= 0) {
            $taxRule->id = (int) $this->getPdo()->lastInsertId();
        }

        return $taxRule;
    }

    /**
     * @inheritDoc
     */
    public function delete(int $id): bool
    {
        $table = $this->quotedTable();
        $sql = "UPDATE {$table} SET `special_access` = 3 WHERE `id` = :id";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        return $stmt->execute();
    }

    /**
     * Map database row to TaxRule domain model.
     *
     * @param array<string, mixed> $row
     */
    private function mapRowToEntity(array $row): TaxRule
    {
        $rate = $this->taxRateRepo->findById((int) $row['target_tax_rate_id']);

        return new TaxRule(
            id: (int) $row['id'],
            ruleName: (string) $row['rule_name'],
            priority: (int) $row['priority'],
            customerType: (string) $row['customer_type'],
            geoZone: (string) $row['geo_zone'],
            itemType: (string) $row['item_type'],
            targetTaxRateId: (int) $row['target_tax_rate_id'],
            isActive: (bool) $row['is_active'],
            targetTaxRate: $rate,
            owner: (int) ($row['owner'] ?? 1),
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        );
    }

    private function quotedTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tax_rules_records');
    }
}
