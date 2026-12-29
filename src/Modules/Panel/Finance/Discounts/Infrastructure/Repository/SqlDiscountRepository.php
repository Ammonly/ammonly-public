<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Modules\Panel\Finance\Discounts\Domain\Model\DiscountRate;
use App\Modules\Panel\Finance\Discounts\Domain\Repository\DiscountRepositoryInterface;
use App\Modules\Panel\Finance\Discounts\Domain\ValueObject\DiscountType;
use App\Shared\Infrastructure\Repository\AbstractSqlRepository;
use PDO;

/**
 * Concrete SQL/PDO repository for managing DiscountRate aggregates.
 */
final readonly class SqlDiscountRepository extends AbstractSqlRepository implements DiscountRepositoryInterface
{
    private const string BASE_TABLE = 'mod_discounts_records';
    private const string SELECT_QUERY_HEAD =
        'SELECT `id`, `discount_code`, `discount_name`, `discount_type`, `discount_value`, '
        . '`is_default`, `is_active`, `owner`, `created_at`, `updated_at`';

    protected function getBaseTableName(): string
    {
        return self::BASE_TABLE;
    }

    protected function getSelectFields(): string
    {
        return '`id`, `discount_code`, `discount_name`, `discount_type`, `discount_value`, '
            . '`is_default`, `is_active`, `owner`, `created_at`, `updated_at`';
    }

    public function findById(int $id): ?DiscountRate
    {
        $table = $this->quotedTable();
        $fields = $this->getSelectFields();
        $sql = "SELECT {$fields} FROM {$table} WHERE `id` = :id AND `special_access` != 3 LIMIT 1";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->mapRowToEntity($row) : null;
    }

    public function findByCode(string $code): ?DiscountRate
    {
        $table = $this->quotedTable();
        $fields = $this->getSelectFields();
        $safeCodeCol = SqlIdentifierValidator::quote('discount_code');
        $sql = "SELECT {$fields} FROM {$table} WHERE {$safeCodeCol} = :code AND `special_access` != 3 LIMIT 1";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':code', $code, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->mapRowToEntity($row) : null;
    }

    public function findDefault(): ?DiscountRate
    {
        $table = $this->quotedTable();
        $fields = $this->getSelectFields();
        $sql = "SELECT {$fields} FROM {$table} "
            . "WHERE `is_default` = 1 AND `is_active` = 1 AND `special_access` = 1 "
            . 'ORDER BY `id` ASC LIMIT 1';
        $stmt = $this->getPdo()->query($sql);
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        return is_array($row) ? $this->mapRowToEntity($row) : null;
    }

    public function findAll(array $filters = []): array
    {
        $table = $this->quotedTable();
        $where = [!empty($filters['is_active']) ? '`special_access` = 1' : '`special_access` != 3'];
        $params = [];

        if (isset($filters['is_active'])) {
            $where[] = '`is_active` = :is_active';
            $params[':is_active'] = (int) (bool) $filters['is_active'];
        }

        if (!empty($filters['discount_type'])) {
            $where[] = '`discount_type` = :discount_type';
            $params[':discount_type'] = (string) $filters['discount_type'];
        }

        $whereClause = implode(' AND ', $where);
        $sql = self::SELECT_QUERY_HEAD . "
                FROM {$table}
                WHERE {$whereClause}
                ORDER BY `is_default` DESC, `id` ASC";

        $stmt = $this->getPdo()->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $result = [];
        foreach ($rows as $row) {
            $result[] = $this->mapRowToEntity($row);
        }

        return $result;
    }

    public function save(DiscountRate $discount): DiscountRate
    {
        $table = $this->quotedTable();
        $pdo = $this->getPdo();
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        try {
            if ($discount->isDefault) {
                $clearDefaultSql = "UPDATE {$table} SET `is_default` = 0 WHERE `is_default` = 1";
                if ($discount->id !== null) {
                    $stmtClr = $pdo->prepare($clearDefaultSql . ' AND `id` != :id');
                    $stmtClr->bindValue(':id', $discount->id, PDO::PARAM_INT);
                    $stmtClr->execute();
                } else {
                    $pdo->exec($clearDefaultSql);
                }
            }

            $saved = $this->persistDiscountRecord($pdo, $table, $discount);
            if ($startedTx) {
                $pdo->commit();
            }

            return $saved;
        } catch (\Exception $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function persistDiscountRecord(PDO $pdo, string $table, DiscountRate $discount): DiscountRate
    {
        $nowSql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'CURRENT_TIMESTAMP' : 'CURRENT_TIMESTAMP(6)';
        if ($discount->id === null) {
            $sql = "INSERT INTO {$table} (
                        `discount_code`, `discount_name`, `discount_type`, `discount_value`,
                        `is_default`, `is_active`, `owner`, `created_by`, `created_at`, `updated_at`
                    ) VALUES (
                        :discount_code, :discount_name, :discount_type, :discount_value,
                        :is_default, :is_active, :owner, :created_by, {$nowSql}, {$nowSql}
                    )";

            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(':discount_code', $discount->discountCode);
            $stmt->bindValue(':discount_name', $discount->discountName);
            $stmt->bindValue(':discount_type', $discount->discountType->value);
            $stmt->bindValue(':discount_value', $discount->discountValue);
            $stmt->bindValue(':is_default', $discount->isDefault ? 1 : 0, PDO::PARAM_INT);
            $stmt->bindValue(':is_active', $discount->isActive ? 1 : 0, PDO::PARAM_INT);
            $stmt->bindValue(':owner', $discount->owner, PDO::PARAM_INT);
            $stmt->bindValue(':created_by', $discount->owner, PDO::PARAM_INT);
            $stmt->execute();

            $newId = (int) $pdo->lastInsertId();
            return $this->findById($newId) ?? $discount;
        }

        $sql = "UPDATE {$table} SET
                    `discount_code` = :discount_code,
                    `discount_name` = :discount_name,
                    `discount_type` = :discount_type,
                    `discount_value` = :discount_value,
                    `is_default` = :is_default,
                    `is_active` = :is_active,
                    `updated_at` = {$nowSql}
                WHERE `id` = :id";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':discount_code', $discount->discountCode);
        $stmt->bindValue(':discount_name', $discount->discountName);
        $stmt->bindValue(':discount_type', $discount->discountType->value);
        $stmt->bindValue(':discount_value', $discount->discountValue);
        $stmt->bindValue(':is_default', $discount->isDefault ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':is_active', $discount->isActive ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':id', $discount->id, PDO::PARAM_INT);
        $stmt->execute();

        return $this->findById($discount->id) ?? $discount;
    }

    public function delete(int $id): bool
    {
        $table = $this->quotedTable();
        $sql = "UPDATE {$table} SET `special_access` = 3, `is_active` = 0 WHERE `id` = :id";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        return $stmt->execute() && $stmt->rowCount() > 0;
    }

    /**
     * Maps database row array to domain DiscountRate aggregate.
     *
     * @param array<string, mixed> $row
     */
    private function mapRowToEntity(array $row): DiscountRate
    {
        return new DiscountRate(
            id: (int) $row['id'],
            discountCode: (string) $row['discount_code'],
            discountName: (string) $row['discount_name'],
            discountType: DiscountType::from((string) $row['discount_type']),
            discountValue: (float) $row['discount_value'],
            isDefault: (bool) (int) $row['is_default'],
            isActive: (bool) (int) $row['is_active'],
            owner: (int) ($row['owner'] ?? 1),
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        );
    }

    private function quotedTable(): string
    {
        return SqlIdentifierValidator::quote($this->getFullTableName());
    }
}
