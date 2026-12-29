<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueBulkMutationRepositoryInterface;
use DateTimeImmutable;
use Exception;
use PDO;

/**
 * PDO-backed repository executing chunked background bulk mutations and actor/module schema lookups.
 *
 * @package App\Modules\Panel\Automation\Queue\Infrastructure\Repository
 */
final readonly class SqlQueueBulkMutationRepository implements QueueBulkMutationRepositoryInterface
{
    private string $tablePrefix;
    private RecordSecurityRowReader $securityReader;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?RecordSecurityRowReader $securityReader = null,
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->securityReader = $securityReader ?? new RecordSecurityRowReader();
    }

    /** {@inheritdoc} */
    public function hasTable(string $tableName): bool
    {
        return SqlIdentifierValidator::isValid($tableName)
            && SqlTableSchemaHelper::tableExists($this->pdo, $tableName);
    }

    /** {@inheritdoc} */
    public function hasColumn(string $tableName, string $columnName): bool
    {
        return SqlIdentifierValidator::isValid($tableName)
            && SqlIdentifierValidator::isValid($columnName)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $columnName);
    }

    /** {@inheritdoc} */
    public function findActiveActorScope(int $actorId): ?array
    {
        if ($actorId <= 0) {
            return null;
        }
        $scope = null;
        try {
            $rawUserTable = $this->tablePrefix . 'mod_users_records';
            $userTable = SqlIdentifierValidator::quote($rawUserTable);
            $cols = $this->hasColumn($rawUserTable, 'company_id') ? '`profile_id`, `company_id`' : '`profile_id`';
            $stmt = $this->pdo->prepare(
                "SELECT {$cols} FROM {$userTable} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
            );
            $stmt->execute([':id' => $actorId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $profileId = isset($row['profile_id']) ? (int) $row['profile_id'] : null;
                $companyId = isset($row['company_id']) && (int) $row['company_id'] > 0
                    ? (int) $row['company_id']
                    : null;
                $scope = ['profile_id' => $profileId, 'company_id' => $companyId];
            }
        } catch (Exception $e) {
            error_log('[SqlQueueBulkMutationRepository] Actor lookup notice: ' . $e->getMessage());
        }

        return $scope;
    }

    /** {@inheritdoc} */
    public function resolveModuleTableName(string $moduleName): ?string
    {
        if (!SqlIdentifierValidator::isValid($moduleName)) {
            return null;
        }
        $modTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $stmt = $this->pdo->prepare(
            "SELECT `table_name` FROM {$modTable} WHERE `name` = :name AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':name' => $moduleName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && !empty($row['table_name'])) {
            $candidate = (string) $row['table_name'];

            return (str_starts_with($candidate, $this->tablePrefix) && SqlIdentifierValidator::isValid($candidate))
                ? $candidate
                : null;
        }
        $guessed = $this->tablePrefix . 'mod_' . $moduleName . '_records';

        return $this->hasTable($guessed) ? $guessed : null;
    }

    /** {@inheritdoc} */
    public function fetchRecordSnapshotsForAuthorization(string $tableName, array $recordIds): array
    {
        if ($recordIds === [] || !SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }
        $extraCols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName));

        return $this->securityReader->fetchBatch($this->pdo, $tableName, $recordIds, $extraCols);
    }

    /** {@inheritdoc} */
    public function applyBulkColumnUpdate(string $tableName, array $authorizedIds, array $columnValues): int
    {
        if ($authorizedIds === [] || $columnValues === [] || !SqlIdentifierValidator::isValid($tableName)) {
            return 0;
        }
        $setClauses = [];
        $params = [];
        foreach ($columnValues as $colName => $val) {
            if (SqlIdentifierValidator::isValid($colName)) {
                $setClauses[] = SqlIdentifierValidator::quote($colName) . ' = ?';
                $params[] = $val;
            }
        }
        if ($setClauses === []) {
            return 0;
        }
        if ($this->hasColumn($tableName, 'updated_at') && !array_key_exists('updated_at', $columnValues)) {
            $setClauses[] = '`updated_at` = ?';
            $params[] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $placeholders = implode(',', array_fill(0, count($authorizedIds), '?'));
        $extraWhere = $this->hasColumn($tableName, 'is_system') ? ' AND (`is_system` IS NULL OR `is_system` != 1)' : '';
        $stmt = $this->pdo->prepare(sprintf(
            'UPDATE %s SET %s WHERE `id` IN (%s)%s',
            $quotedTable,
            implode(', ', $setClauses),
            $placeholders,
            $extraWhere
        ));
        $stmt->execute([...$params, ...$authorizedIds]);

        return $stmt->rowCount();
    }

    /** {@inheritdoc} */
    public function hardDeleteNonSystemRecords(string $tableName, array $authorizedIds): int
    {
        if ($authorizedIds === [] || !SqlIdentifierValidator::isValid($tableName)) {
            return 0;
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $placeholders = implode(',', array_fill(0, count($authorizedIds), '?'));
        $extraWhere = $this->hasColumn($tableName, 'is_system') ? ' AND (`is_system` IS NULL OR `is_system` != 1)' : '';
        $stmt = $this->pdo->prepare(
            sprintf('DELETE FROM %s WHERE `id` IN (%s)%s', $quotedTable, $placeholders, $extraWhere)
        );
        $stmt->execute($authorizedIds);

        return $stmt->rowCount();
    }
}
