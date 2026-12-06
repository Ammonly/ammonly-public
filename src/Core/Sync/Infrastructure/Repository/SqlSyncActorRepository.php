<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\DTO\SyncActorPayloadDto;
use App\Core\Sync\Domain\Repository\SyncActorRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * SQL Implementation of SyncActorRepositoryInterface.
 *
 * Persists and resolves intermediate sync actors in p_core_sync_actors.
 */
final readonly class SqlSyncActorRepository implements SyncActorRepositoryInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    /** {@inheritdoc} */
    public function upsertActor(SyncActorPayloadDto $dto): void
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_actors', $dto->tier);
        if ($table === null) {
            return;
        }
        $actorKey = sprintf('%s:%s:%d', $dto->tier, $dto->entityType, $dto->entityId);

        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $sql = "INSERT INTO `{$table}` (" .
                '`actor_key`, `tier`, `entity_type`, `entity_id`, `first_name`, `last_name`, ' .
                '`full_name`, `email`, `avatar_url`, `related_contact_id`, `related_company_id`, `updated_at`' .
                ') VALUES (' .
                ':actor_key, :tier, :entity_type, :entity_id, :first_name, :last_name, ' .
                ':full_name, :email, :avatar_url, :related_contact_id, :related_company_id, datetime(\'now\')' .
                ') ON CONFLICT(`actor_key`) DO UPDATE SET ' .
                '`first_name` = excluded.`first_name`, ' .
                '`last_name` = excluded.`last_name`, ' .
                '`full_name` = excluded.`full_name`, ' .
                '`email` = excluded.`email`, ' .
                '`avatar_url` = excluded.`avatar_url`, ' .
                "`related_contact_id` = COALESCE(excluded.`related_contact_id`, `{$table}`.`related_contact_id`), " .
                "`related_company_id` = COALESCE(excluded.`related_company_id`, `{$table}`.`related_company_id`), " .
                '`updated_at` = datetime(\'now\')';
        } else {
            $sql = "INSERT INTO `{$table}` (" .
                '`actor_key`, `tier`, `entity_type`, `entity_id`, `first_name`, `last_name`, ' .
                '`full_name`, `email`, `avatar_url`, `related_contact_id`, `related_company_id`, `updated_at`' .
                ') VALUES (' .
                ':actor_key, :tier, :entity_type, :entity_id, :first_name, :last_name, ' .
                ':full_name, :email, :avatar_url, :related_contact_id, :related_company_id, NOW(6)' .
                ') ON DUPLICATE KEY UPDATE ' .
                '`first_name` = VALUES(`first_name`), ' .
                '`last_name` = VALUES(`last_name`), ' .
                '`full_name` = VALUES(`full_name`), ' .
                '`email` = VALUES(`email`), ' .
                '`avatar_url` = VALUES(`avatar_url`), ' .
                '`related_contact_id` = COALESCE(VALUES(`related_contact_id`), `related_contact_id`), ' .
                '`related_company_id` = COALESCE(VALUES(`related_company_id`), `related_company_id`), ' .
                '`updated_at` = NOW(6)';
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':actor_key'          => $actorKey,
                ':tier'               => $dto->tier,
                ':entity_type'        => $dto->entityType,
                ':entity_id'          => $dto->entityId,
                ':first_name'         => $dto->firstName,
                ':last_name'          => $dto->lastName,
                ':full_name'          => trim($dto->fullName),
                ':email'              => $dto->email,
                ':avatar_url'         => $dto->avatarUrl,
                ':related_contact_id' => $dto->relatedContactId,
                ':related_company_id' => $dto->relatedCompanyId,
            ]);
        } catch (\PDOException $e) {
            error_log(sprintf('[SqlSyncActorRepository] Failed to upsert actor %s: %s', $actorKey, $e->getMessage()));
        }
    }

    /** {@inheritdoc} */
    public function findByActorKey(string $actorKey): ?array
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_actors');
        if ($table === null) {
            return null;
        }

        $sql = 'SELECT `id`, `actor_key`, `tier`, `entity_type`, `entity_id`, `first_name`, `last_name`, '
            . '`full_name`, `email`, `avatar_url`, `related_contact_id`, `related_company_id`, '
            . "`created_at`, `updated_at` FROM `{$table}` WHERE `actor_key` = :actor_key LIMIT 1";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':actor_key' => $actorKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            error_log('[SqlSyncActorRepository] findByActorKey failed: ' . $e->getMessage());
            return null;
        }
    }

    /** {@inheritdoc} */
    public function findByEntity(string $tier, string $entityType, int $entityId): ?array
    {
        $actorKey = sprintf('%s:%s:%d', $tier, $entityType, $entityId);
        return $this->findByActorKey($actorKey);
    }

    /** {@inheritdoc} */
    public function resolveActorName(int $entityId, string $sourceTier): ?string
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_actors', $sourceTier);
        if ($table === null) {
            return null;
        }

        $sql = "SELECT `full_name` FROM `{$table}` " .
            'WHERE `tier` = :tier AND `entity_id` = :entity_id LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':tier'      => $sourceTier,
                ':entity_id' => $entityId,
            ]);
            $val = $stmt->fetchColumn();

            return is_string($val) && $val !== '' ? $val : null;
        } catch (\PDOException $e) {
            error_log('[SqlSyncActorRepository] resolveActorName failed: ' . $e->getMessage());
            return null;
        }
    }

    /** {@inheritdoc} */
    public function findActorOptionsForTier(string $targetTier): array
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_actors', $targetTier);
        if ($table === null) {
            return [];
        }

        // For Helpdesk, we want engineers from CRM
        // For CRM, we want contacts from Helpdesk
        $sourceTier = ($targetTier === 'helpdesk') ? 'crm' : 'helpdesk';
        $sql = 'SELECT `entity_id` AS `id`, `full_name` AS `label`, 1 AS `is_active`, ' .
            ':group_name AS `group` ' .
            "FROM `{$table}` " .
            'WHERE `tier` = :source_tier ORDER BY `full_name` ASC';

        $groupName = ($targetTier === 'helpdesk') ? 'Ticket Agents (CRM)' : 'Customers (Helpdesk)';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':source_tier' => $sourceTier,
                ':group_name'  => $groupName,
            ]);
            /** @var list<array{id: int, label: string, is_active: int, group: string}> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return is_array($rows) ? $rows : [];
        } catch (Exception $e) {
            error_log('[SqlSyncActorRepository] findActorOptionsForTier failed: ' . $e->getMessage());
            return [];
        }
    }

    /** {@inheritdoc} */
    public function fetchSeedRowsIfTableExists(string $table, array $columns): array
    {
        $crmUsersTable = AppTier::crm()->moduleTable('users');
        $helpdeskUsersTable = AppTier::helpdesk()->moduleTable('users');
        $shopUsersTable = AppTier::shop()->moduleTable('users');
        if (!in_array($table, [$crmUsersTable, $helpdeskUsersTable, $shopUsersTable], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported actor seed table: %s', $table));
        }

        $safeCols = $this->resolveSafeSeedColumns($table, $columns);
        if ($safeCols === []) {
            return [];
        }

        try {
            $stmt = $this->pdo->query('SELECT ' . implode(', ', $safeCols) . " FROM `{$table}`");

            /** @var list<array<string, mixed>> */
            return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Exception $e) {
            error_log(sprintf('[SqlSyncActorRepository] Seed query on %s failed: %s', $table, $e->getMessage()));
            return [];
        }
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private function resolveSafeSeedColumns(string $table, array $columns): array
    {
        $existingColumns = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
        if ($existingColumns === []) {
            return [];
        }

        $safeCols = [];
        foreach ($columns as $col) {
            if (preg_match('/^[a-zA-Z_]\w*$/', $col) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid column identifier: %s', $col));
            }
            if (in_array($col, $existingColumns, true)) {
                $safeCols[] = "`{$col}`";
            }
        }

        return $safeCols;
    }
}
