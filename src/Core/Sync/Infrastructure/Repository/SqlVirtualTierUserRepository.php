<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Service\DefaultUserRoleAssignmentResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\VirtualTierUserRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;

/**
 * PDO/SQL implementation of VirtualTierUserRepositoryInterface restricted strictly
 * to Shop (`s_mod_users_records`) and Helpdesk (`h_mod_users_records`) user tables.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlVirtualTierUserRepository implements VirtualTierUserRepositoryInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    public function getUserTableColumns(string $table): array
    {
        $this->assertAllowedTable($table);

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
    }

    public function findUserByEmail(string $table, array $columns, string $email): ?array
    {
        $this->assertAllowedTable($table);
        $select = ['`id`'];
        foreach (['status', 'first_name', 'last_name', 'phone', 'company_id', 'contact_id'] as $col) {
            if (isset($columns[$col])) {
                $select[] = "`{$col}`";
            }
        }
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $select) . " FROM `{$table}` WHERE LOWER(`email`) = :email LIMIT 1"
        );
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    public function updateUserFields(string $table, int $userId, array $fields): void
    {
        $this->assertAllowedTable($table);
        if ($userId <= 0 || $fields === []) {
            return;
        }
        $sets = [];
        $params = [':id' => $userId];
        foreach ($fields as $col => $value) {
            SqlIdentifierValidator::assertIdentifier($col, 'column');
            $sets[] = "`{$col}` = :{$col}";
            $params[":{$col}"] = $value;
        }
        $stmt = $this->pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE `id` = :id');
        $stmt->execute($params);
    }

    public function isUsernameTaken(string $table, string $username): bool
    {
        $this->assertAllowedTable($table);
        $stmt = $this->pdo->prepare("SELECT 1 FROM `{$table}` WHERE `username` = :u LIMIT 1");
        $stmt->execute([':u' => $username]);
        $taken = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $taken;
    }

    public function insertUser(string $table, array $insertCols): int
    {
        $this->assertAllowedTable($table);
        $prefix = TierRegistry::extractTablePrefix($table) ?? AppTier::cms()->prefix();
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $defaults = DefaultUserRoleAssignmentResolver::resolve($this->pdo, $prefix);
        foreach (['profile_id', 'access_id', 'structure_id'] as $roleCol) {
            if (!isset($insertCols[$roleCol]) && isset($tableCols[$roleCol]) && $defaults[$roleCol] !== null) {
                $insertCols[$roleCol] = $defaults[$roleCol];
            }
        }
        $colNames = [];
        $placeholders = [];
        $params = [];
        foreach ($insertCols as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col, 'column');
            $colNames[] = "`{$col}`";
            $placeholders[] = ":{$col}";
            $params[":{$col}"] = $val;
        }
        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $table,
            implode(', ', $colNames),
            implode(', ', $placeholders)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    private function assertAllowedTable(string $table): void
    {
        $allowed = [];
        foreach (AppTier::cases() as $tier) {
            if (
                $tier->hasCapability('cms')
                || $tier->descriptor()->exposesGuestPlane()
                || $tier->hasCapability('company_isolation')
            ) {
                $allowed[] = $tier->usersTable();
            }
        }
        if (!in_array($table, $allowed, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported virtual user table "%s".', $table));
        }
    }
}
