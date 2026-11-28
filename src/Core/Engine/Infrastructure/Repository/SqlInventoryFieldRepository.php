<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Repository\TenantAwareRepositoryTrait;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Domain\Repository\InventoryFieldRepositoryInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;
use PDOException;

final readonly class SqlInventoryFieldRepository implements InventoryFieldRepositoryInterface
{
    use TenantAwareRepositoryTrait;

    private const string PREFIX_PATTERN = '/^[phcs]_$/';
    private const array ALLOWED_COLUMNS = [
        'module_id',
        'field_key',
        'label',
        'uitype_id',
        'is_mandatory',
        'is_readonly',
        'is_system',
        'sort_order',
        'picklist_id',
        'status',
        'special_access',
        'created_by',
        'owner',
    ];

    private string $tablePrefix;

    public function __construct(
        protected PDO $pdo,
        ?string $tablePrefix = null,
        protected ?InstanceContextManagerInterface $instanceManager = null,
        protected ?PDO $userPdo = null
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Expected one of p_, h_, c_, s_.', $prefix)
            );
        }
        $this->tablePrefix = $prefix;
    }

    public function findByModule(int $moduleId): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_inventory_field_records');
        $sql = "SELECT `id`, `module_id`, `field_key`, `label`, `uitype_id`, `is_mandatory`,
                       `is_readonly`, `is_system`, `sort_order`, `picklist_id`, `status`,
                       `special_access`, `created_at`, `updated_at`, `created_by`, `owner`
                FROM {$table}
                WHERE `module_id` = :module_id AND `special_access` = :special_access
                ORDER BY `sort_order` ASC, `id` ASC";

        try {
            $stmt = $this->getPdo()->prepare($sql);
            $stmt->execute([
                'module_id'      => $moduleId,
                'special_access' => SpecialAccess::AVAILABLE,
            ]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('SqlInventoryFieldRepository::findByModule fallback: ' . $e->getMessage());

            return [];
        }
    }

    public function create(array $data): int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_inventory_field_records');
        $insertData = [];
        foreach (self::ALLOWED_COLUMNS as $col) {
            if (array_key_exists($col, $data)) {
                $insertData[$col] = $data[$col];
            }
        }

        if (!isset($insertData['created_by'])) {
            $insertData['created_by'] = 1;
        }
        if (!isset($insertData['owner'])) {
            $insertData['owner'] = $insertData['created_by'];
        }

        $fields = array_keys($insertData);
        $columnsSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $fields));
        $placeholders = ':' . implode(', :', $fields);

        $sql = "INSERT INTO {$table} ({$columnsSql}) VALUES ({$placeholders})";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute($insertData);

        return (int) $this->getPdo()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_inventory_field_records');
        $setParts = [];
        $params = ['id' => $id];

        foreach (self::ALLOWED_COLUMNS as $col) {
            if (array_key_exists($col, $data)) {
                $setParts[] = SqlIdentifierValidator::quote($col) . " = :{$col}";
                $params[$col] = $data[$col];
            }
        }

        if (empty($setParts)) {
            return;
        }

        $sql = "UPDATE {$table} SET " . implode(', ', $setParts) . ' WHERE `id` = :id';
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute($params);
    }

    public function delete(int $id): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_inventory_field_records');
        $sql = "DELETE FROM {$table} WHERE `id` = :id";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute(['id' => $id]);
    }
}
