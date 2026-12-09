<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Queue\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\BulkActionSqlExecutor;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;

/** Executes background batch updates in safe chunks with heartbeats and progress reporting. */
final class BulkActionJobHandler implements JobHandlerInterface
{
    public const string JOB_TYPE = 'bulk_action';

    /** @var array<string, array<string, bool>> In-memory cache of column existence per table. */
    private static array $columnsCache = [];

    /** Clears in-memory columns cache (primarily for tests). */
    public static function clearColumnsCache(): void
    {
        self::$columnsCache = [];
    }

    private readonly string $tablePrefix;
    private readonly ?PermissionGuard $permissionGuard;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
        ?PermissionGuard $permissionGuard = null
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->permissionGuard = $permissionGuard;
    }

    /** {@inheritdoc} */
    public function supports(): string
    {
        return self::JOB_TYPE;
    }

    /** {@inheritdoc} */
    public function handle(QueueJob $job, QueueRepositoryInterface $queueRepository): string
    {
        $payload    = $job->payload;
        $moduleName = (string) ($payload['module_name'] ?? '');
        $actionType = (string) ($payload['action'] ?? 'bulk_edit');
        $recordIds  = (array) ($payload['record_ids'] ?? []);

        if ($moduleName === '' || $recordIds === []) {
            return 'No records or invalid module provided for bulk processing.';
        }
        $ctx = $this->resolveAuthorizedContext($job, $payload, $moduleName, $actionType);
        $tableName = $ctx !== null ? $this->resolveModuleTable($moduleName) : null;
        if ($ctx === null || $tableName === null) {
            return $ctx === null
                ? 'Access denied for bulk action.'
                : sprintf('Module table for "%s" could not be resolved.', $moduleName);
        }

        return $this->executeBatchChunks($job, $queueRepository, $tableName, $ctx);
    }

    private function executeBatchChunks(
        QueueJob $job, QueueRepositoryInterface $queueRepository, string $tableName, PermissionContext $ctx
    ): string {
        $payload = $job->payload;
        $moduleName = (string) ($payload['module_name'] ?? '');
        $actionType = (string) ($payload['action'] ?? 'bulk_edit');
        $recordIds = (array) ($payload['record_ids'] ?? []);
        $updates = (array) ($payload['updates'] ?? []);
        $totalRecords = count($recordIds);
        $processedRecords = 0;
        $queueRepository->updateProgress($job->id, 0, $totalRecords, new DateTimeImmutable());
        foreach (array_chunk($recordIds, 100) as $chunk) {
            $processedRecords += $this->processChunk($tableName, $chunk, $actionType, $updates, $ctx, $moduleName);
            $queueRepository->updateProgress($job->id, $processedRecords, $totalRecords, new DateTimeImmutable());
        }

        return sprintf(
            'Successfully executed mass action "%s" on %d/%d records in module "%s".',
            $actionType, $processedRecords, $totalRecords, $moduleName
        );
    }

    /** @param array<string, mixed> $payload */
    private function resolveAuthorizedContext(
        QueueJob $job, array $payload, string $moduleName, string $actionType
    ): ?PermissionContext {
        if ($this->permissionGuard === null) {
            return null;
        }
        $hasExplicitActor = array_key_exists('actor_user_id', $payload) || array_key_exists('user_id', $payload);
        $actorId = (int) ($payload['actor_user_id'] ?? $payload['user_id'] ?? $job->createdBy);
        $ctx = $payload['permission_context'] ?? null;
        if ($hasExplicitActor && $actorId <= 0) {
            $ctx = null;
        } elseif (!$ctx instanceof PermissionContext) {
            $ctx = $actorId > 0 ? $this->resolveActorPermissionContext($actorId) : null;
        }
        $requiredAction = $actionType === 'bulk_delete' ? 'delete' : 'edit';

        return ($ctx instanceof PermissionContext
            && $this->permissionGuard->canView($ctx, $moduleName)
            && $this->permissionGuard->canAction($ctx, $requiredAction, $moduleName)) ? $ctx : null;
    }

    private function resolveActorPermissionContext(int $actorId): PermissionContext
    {
        $profileId = null;
        $companyId = null;
        try {
            $rawUserTable = $this->tablePrefix . 'mod_users_records';
            $userTable = SqlIdentifierValidator::quote($rawUserTable);
            $hasCompany = $this->hasColumn($rawUserTable, 'company_id');
            $cols = $hasCompany ? '`profile_id`, `company_id`' : '`profile_id`';
            $stmt = $this->pdo->prepare(
                "SELECT {$cols} FROM {$userTable} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
            );
            $stmt->execute([':id' => $actorId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $profileId = is_array($row) && isset($row['profile_id']) ? (int) $row['profile_id'] : null;
            $companyId = is_array($row) && isset($row['company_id']) && (int) $row['company_id'] > 0
                ? (int) $row['company_id']
                : null;
        } catch (Exception $e) {
            error_log('[BulkActionJobHandler] Actor lookup notice: ' . $e->getMessage());
        }
        $tierId = \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($this->tablePrefix)?->tierId() ?? 1;

        return new PermissionContext(
            $actorId, '127.0.0.1', false, true,
            actorProfileId: $profileId, actorTierId: $tierId, actorCompanyId: $companyId
        );
    }

    private function resolveModuleTable(string $moduleName): ?string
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

        return $this->tableExists($guessed) ? $guessed : null;
    }

    private function tableExists(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }
        try {
            $stmt = $this->pdo->prepare('SHOW TABLES LIKE :tableName');
            $stmt->execute([':tableName' => $tableName]);

            return (bool) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[BulkActionJobHandler] tableExists notice: ' . $e->getMessage());

            return false;
        }
    }

    private function hasColumn(string $tableName, string $columnName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName) || !SqlIdentifierValidator::isValid($columnName)) {
            return false;
        }
        $normalizedCol = strtolower($columnName);
        if (isset(self::$columnsCache[$tableName][$normalizedCol])) {
            return self::$columnsCache[$tableName][$normalizedCol];
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $exists = false;
        try {
            if (((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite') {
                $stmt = $this->pdo->prepare(sprintf('PRAGMA table_info(%s)', $quotedTable));
                $stmt->execute();
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
                    self::$columnsCache[$tableName][strtolower((string) ($col['name'] ?? ''))] = true;
                }
                $exists = self::$columnsCache[$tableName][$normalizedCol] ?? false;
            } else {
                $stmt = $this->pdo->prepare(sprintf('SHOW COLUMNS FROM %s LIKE ?', $quotedTable));
                $stmt->execute([$columnName]);
                $exists = (bool) $stmt->fetchColumn();
                self::$columnsCache[$tableName][$normalizedCol] = $exists;
            }
        } catch (Exception $e) {
            error_log('[BulkActionJobHandler] hasColumn notice: ' . $e->getMessage());
        }

        return $exists;
    }

    /**
     * @param array<int, int|string> $chunk
     * @param array<string, mixed>   $updates
     */
    private function processChunk(
        string $tableName, array $chunk, string $actionType, array $updates,
        ?PermissionContext $ctx = null, string $moduleName = ''
    ): int {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        [$setClauses, $params] = $this->resolveActionClauses($tableName, $actionType, $updates, $ctx, $moduleName);
        if ($chunk === [] || $setClauses === []) {
            return 0;
        }
        $authorizedIds = $ctx !== null
            ? $this->filterAuthorizedIds($tableName, $quotedTable, $moduleName, $chunk, $ctx, $actionType, $updates)
            : $chunk;
        if ($authorizedIds === []) {
            return 0;
        }

        return $setClauses === null
            ? $this->executeHardDelete($tableName, $quotedTable, $authorizedIds)
            : $this->executeBulkUpdate($tableName, $quotedTable, $authorizedIds, $setClauses, $params);
    }

    /**
     * @param array<int, int|string> $chunk
     * @param array<string, mixed>   $updates
     * @return list<int|string>
     */
    private function filterAuthorizedIds(
        string $tableName, string $quotedTable, string $moduleName,
        array $chunk, PermissionContext $ctx, string $actionType, array $updates = []
    ): array {
        unset($quotedTable);
        $extraCols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName));
        $rows = (new RecordSecurityRowReader())->fetchBatch($this->pdo, $tableName, $chunk, $extraCols);
        $lockGuard = new BusinessRecordStateLockGuard($this->pdo, $this->tablePrefix);
        $op = $actionType === 'bulk_delete' ? 'delete' : 'write';
        $lockOp = match ($actionType) {
            'bulk_delete' => 'delete',
            'bulk_archive', 'bulk_restore' => 'edit_state',
            default => 'edit',
        };
        $authorized = [];
        foreach ($rows as $id => $row) {
            $canRec = $this->permissionGuard?->canRecord($ctx, $row + ['module_name' => $moduleName], $op) === true;
            $lockReason = $lockGuard->detectMutationBlockReason(
                $moduleName, $row, $lockOp, $updates, [], $ctx, $this->permissionGuard
            );
            if ($canRec && $lockReason === null) {
                $authorized[] = $id;
            }
        }

        return $authorized;
    }

    /**
     * @param array<int, int|string> $chunk
     * @param array<int, string>     $setClauses
     * @param array<int, mixed>      $params
     */
    private function executeBulkUpdate(
        string $tableName, string $quotedTable, array $chunk, array $setClauses, array $params
    ): int {
        if ($this->hasColumn($tableName, 'updated_at')) {
            $setClauses[] = '`updated_at` = ?';
            $params[] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        }
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $extraWhere = $this->hasColumn($tableName, 'is_system') ? ' AND (`is_system` IS NULL OR `is_system` != 1)' : '';
        $stmt = $this->pdo->prepare(sprintf(
            'UPDATE %s SET %s WHERE `id` IN (%s)%s',
            $quotedTable, implode(', ', $setClauses), $placeholders, $extraWhere
        ));
        $stmt->execute([...$params, ...$chunk]);

        return $stmt->rowCount();
    }

    /**
     * @param array<string, mixed> $updates
     * @return array{0: array<int, string>|null, 1: array<int, mixed>}
     */
    private function resolveActionClauses(
        string $tableName, string $actionType, array $updates, ?PermissionContext $ctx, string $moduleName
    ): array {
        $accessCol = $this->resolveAccessColumn($tableName);

        return match ($actionType) {
            'bulk_archive' => $this->resolveStatusClauses($tableName, $accessCol, SpecialAccess::ARCHIVED),
            'bulk_restore' => $this->resolveStatusClauses($tableName, $accessCol, SpecialAccess::AVAILABLE),
            'bulk_delete'  => $accessCol === null
                ? [null, []]
                : [[SqlIdentifierValidator::quote($accessCol) . ' = ?'], [SpecialAccess::DELETED]],
            'bulk_edit'    => $this->resolveEditClauses($tableName, $updates, $ctx, $moduleName),
            default        => throw new InvalidArgumentException(
                sprintf('Unsupported bulk action type "%s"', $actionType)
            ),
        };
    }

    private function resolveAccessColumn(string $tableName): ?string
    {
        if ($this->hasColumn($tableName, 'special_access')) {
            return 'special_access';
        }

        return $this->hasColumn($tableName, 'record_status') ? 'record_status' : null;
    }

    /** @return array{0: array<int, string>, 1: array<int, mixed>} */
    private function resolveStatusClauses(string $tableName, ?string $accessCol, int $targetStatus): array
    {
        if ($accessCol === null) {
            throw new InvalidArgumentException(sprintf(
                'Table "%s" does not support record statuses (missing special_access column).',
                $tableName
            ));
        }

        return [[SqlIdentifierValidator::quote($accessCol) . ' = ?'], [$targetStatus]];
    }

    /**
     * @param array<string, mixed> $updates
     * @return array{0: array<int, string>, 1: array<int, mixed>}
     */
    private function resolveEditClauses(
        string $tableName, array $updates, ?PermissionContext $ctx, string $moduleName
    ): array {
        $clauses = [];
        $params = [];
        foreach ($updates as $column => $value) {
            $colName = (string) $column;
            if (in_array(strtolower($colName), BulkActionSqlExecutor::PROTECTED_BULK_COLUMNS, true)) {
                continue;
            }
            if (
                $ctx !== null
                && $this->permissionGuard !== null
                && !$this->permissionGuard->canField($ctx, $moduleName, $colName, 'write')
            ) {
                continue;
            }
            if (SqlIdentifierValidator::isValid($colName) && $this->hasColumn($tableName, $colName)) {
                $clauses[] = SqlIdentifierValidator::quote($colName) . ' = ?';
                $params[] = $value;
            }
        }

        return [$clauses, $params];
    }

    /** @param array<int, int|string> $chunk */
    private function executeHardDelete(string $tableName, string $quotedTable, array $chunk): int
    {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $extraWhere = $this->hasColumn($tableName, 'is_system') ? ' AND (`is_system` IS NULL OR `is_system` != 1)' : '';
        $stmt = $this->pdo->prepare(
            sprintf('DELETE FROM %s WHERE `id` IN (%s)%s', $quotedTable, $placeholders, $extraWhere)
        );
        $stmt->execute($chunk);

        return $stmt->rowCount();
    }
}
