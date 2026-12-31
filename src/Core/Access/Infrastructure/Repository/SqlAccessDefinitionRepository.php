<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessEntity;
use App\Core\Access\Domain\Model\ModuleAccessLevel;
use App\Core\Access\Domain\Repository\AccessDefinitionRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * SQL persistence implementation of AccessDefinitionRepositoryInterface.
 */
final readonly class SqlAccessDefinitionRepository implements AccessDefinitionRepositoryInterface
{
    private const string ACCESS_COLUMNS = '`id`, `name`, `code`, `description`, `status`, `special_access`, '
        . '`created_at`, `updated_at`, `created_by`, `owner`, `owner_type`';

    private int $tierId;
    private string $tableAccess;
    private string $rawTableCoOwners;
    private string $tableCoOwners;
    private string $tableModules;
    private string $tableRules;

    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    {
        $resolved = $tablePrefix ?? (new SystemLevelResolver())->resolvePrefix('');
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix: "%s".', $resolved));
        }
        $this->tierId = $tier->tierId();
        $prefix = $tier->prefix();
        $this->tableAccess = SqlIdentifierValidator::quote($prefix . 'mod_access_records');
        $this->rawTableCoOwners = $prefix . 'mod_access_records_co_owners';
        $this->tableCoOwners = SqlIdentifierValidator::quote($this->rawTableCoOwners);
        $this->tableModules = SqlIdentifierValidator::quote($prefix . 'core_access_modules');
        $this->tableRules = SqlIdentifierValidator::quote($prefix . 'core_access_rules');
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            'SELECT ' . self::ACCESS_COLUMNS
            . " FROM {$this->tableAccess} WHERE `special_access` = 1 ORDER BY `id` ASC"
        );
        if ($stmt === false) {
            return [];
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $coOwnerMap = $this->loadCoOwnersBatch(array_map(static fn(array $r): int => (int) $r['id'], $rows));
        $list = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $row['co_owners'] = $coOwnerMap[$id] ?? null;
            $list[] = $this->hydrateRow($row);
        }

        return $list;
    }

    public function findById(int $id): ?AccessEntity
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::ACCESS_COLUMNS
            . " FROM {$this->tableAccess} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $coOwnerMap = $this->loadCoOwnersBatch([(int) $row['id']]);
        $row['co_owners'] = $coOwnerMap[(int) $row['id']] ?? null;

        return $this->hydrateRow($row);
    }

    public function create(array $data, int $createdBy = 1): AccessEntity
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Access definition name cannot be empty.');
        }

        $code = array_key_exists('code', $data) ? $this->normalizeOptionalString($data['code']) : null;
        $description = array_key_exists('description', $data)
            ? $this->normalizeOptionalString($data['description'])
            : null;
        $status = isset($data['status']) ? trim((string) $data['status']) : 'active';
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new InvalidArgumentException("Invalid access definition status: {$status}");
        }

        $owner = $createdBy;
        $ownerType = 'user';
        $coOwners = null;

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->tableAccess} "
            . '(`name`, `code`, `description`, `status`, `special_access`, '
            . '`created_by`, `owner`, `owner_type`) '
            . 'VALUES (:name, :code, :description, :status, 1, :created_by, :owner, :owner_type)'
        );
        $stmt->execute([
            ':name'        => $name,
            ':code'        => $code,
            ':description' => $description,
            ':status'      => $status,
            ':created_by'  => $createdBy,
            ':owner'       => $owner,
            ':owner_type'  => $ownerType,
        ]);

        $newId = (int) $this->pdo->lastInsertId();

        return new AccessEntity(
            id: $newId, name: $name, code: $code, description: $description, status: $status,
            createdBy: $createdBy, owner: $owner, ownerType: $ownerType, coOwners: $coOwners,
        );
    }

    public function update(int $id, array $data): AccessEntity
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            throw new InvalidArgumentException("Access definition with ID {$id} not found.");
        }

        $name = array_key_exists('name', $data) ? trim((string) $data['name']) : $existing->name;
        if ($name === '') {
            throw new InvalidArgumentException('Access definition name cannot be empty.');
        }
        $code = $this->resolveNullableStringField($data, 'code', $existing->code);
        $description = $this->resolveNullableStringField($data, 'description', $existing->description);
        $status = array_key_exists('status', $data) ? trim((string) $data['status']) : $existing->status;
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new InvalidArgumentException("Invalid access definition status: {$status}");
        }

        $stmt = $this->pdo->prepare(
            "UPDATE {$this->tableAccess} SET "
            . '`name` = :name, `code` = :code, `description` = :description, '
            . '`status` = :status, `updated_at` = CURRENT_TIMESTAMP WHERE `id` = :id AND `special_access` = 1'
        );
        $stmt->execute([
            ':id'          => $id,
            ':name'        => $name,
            ':code'        => $code,
            ':description' => $description,
            ':status'      => $status,
        ]);

        return new AccessEntity(
            id: $id, name: $name, code: $code, description: $description, status: $status,
            specialAccess: $existing->specialAccess, createdAt: $existing->createdAt,
            createdBy: $existing->createdBy, owner: $existing->owner,
            ownerType: $existing->ownerType, coOwners: $existing->coOwners,
        );
    }

    public function delete(int $id): bool
    {
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $delAccess = $this->pdo->prepare("DELETE FROM {$this->tableAccess} WHERE `id` = :id");
            $delAccess->execute([':id' => $id]);
            $deleted = $delAccess->rowCount() > 0;
            if ($deleted) {
                $this->deleteChildRows($id);
            }
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $deleted;
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function getAccessModules(int $accessId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT `module_name`, `access_level` FROM {$this->tableModules} "
            . 'WHERE `access_id` = :aid AND `tier_id` = :tid'
        );
        $stmt->execute([':aid' => $accessId, ':tid' => $this->tierId]);

        $map = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $level = ModuleAccessLevel::tryFrom((string) $row['access_level']) ?? ModuleAccessLevel::PRIVATE;
            $map[(string) $row['module_name']] = $level;
        }

        return $map;
    }

    public function setAccessModuleLevel(
        int $accessId,
        string $moduleName,
        ModuleAccessLevel $level,
        ?int $updatedBy = null
    ): void {
        if ($moduleName === '') {
            return;
        }
        $this->setAccessModuleLevelsBatch($accessId, [$moduleName], $level, $updatedBy);
    }

    public function setAccessModuleLevelsBatch(
        int $accessId,
        array $moduleNames,
        ModuleAccessLevel $level,
        ?int $updatedBy = null
    ): void {
        $cleanModules = array_values(array_unique(array_filter(
            $moduleNames,
            static fn(string $m): bool => $m !== ''
        )));
        if ($cleanModules === []) {
            return;
        }

        $params = [];
        $tuples = [];
        foreach ($cleanModules as $idx => $mod) {
            $tuples[] = "(:a{$idx}, :t{$idx}, :m{$idx}, :l{$idx}, :u{$idx}, CURRENT_TIMESTAMP)";
            $params[':a' . $idx] = $accessId;
            $params[':t' . $idx] = $this->tierId;
            $params[':m' . $idx] = $mod;
            $params[':l' . $idx] = $level->value;
            $params[':u' . $idx] = $updatedBy;
        }

        $sql = $this->buildAccessModuleUpsertSql(implode(', ', $tuples));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function buildAccessModuleUpsertSql(string $valuesSql): string
    {
        $head = "INSERT INTO {$this->tableModules} "
            . '(`access_id`, `tier_id`, `module_name`, `access_level`, `updated_by`, `updated_at`) '
            . 'VALUES ' . $valuesSql . ' ';

        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return $head
                . 'ON CONFLICT(`access_id`, `tier_id`, `module_name`) DO UPDATE SET '
                . '`access_level` = excluded.`access_level`, `updated_by` = excluded.`updated_by`, '
                . '`updated_at` = CURRENT_TIMESTAMP';
        }

        return $head
            . 'ON DUPLICATE KEY UPDATE `access_level` = VALUES(`access_level`), '
            . '`updated_by` = VALUES(`updated_by`), `updated_at` = CURRENT_TIMESTAMP';
    }

    private function deleteChildRows(int $accessId): void
    {
        $delMods = $this->pdo->prepare("DELETE FROM {$this->tableModules} WHERE `access_id` = :aid");
        $delMods->execute([':aid' => $accessId]);

        $delRules = $this->pdo->prepare("DELETE FROM {$this->tableRules} WHERE `access_id` = :aid");
        $delRules->execute([':aid' => $accessId]);

        if (SqlTableSchemaHelper::tableExists($this->pdo, $this->rawTableCoOwners)) {
            $delCo = $this->pdo->prepare("DELETE FROM {$this->tableCoOwners} WHERE `record_id` = :aid");
            $delCo->execute([':aid' => $accessId]);
        }
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function loadCoOwnersBatch(array $ids): array
    {
        $cleanIds = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($cleanIds === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $this->rawTableCoOwners)) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `record_id`, `owner_type`, `user_id`, `structure_id` FROM {$this->tableCoOwners} "
            . "WHERE `record_id` IN ({$placeholders}) ORDER BY `id` ASC"
        );
        $stmt->execute($cleanIds);
        $grouped = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rid = (int) $row['record_id'];
            $tok = $this->formatCoOwnerRowToken($row);
            if ($tok !== '') {
                $grouped[$rid][] = $tok;
            }
        }
        $serialized = [];
        foreach ($grouped as $rid => $tokens) {
            $serialized[$rid] = implode(',', array_values(array_unique($tokens)));
        }

        return $serialized;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function formatCoOwnerRowToken(array $row): string
    {
        if (($row['owner_type'] ?? 'user') === 'structure' && isset($row['structure_id'])) {
            return 'struct_' . (int) $row['structure_id'];
        }

        return isset($row['user_id']) ? (string) (int) $row['user_id'] : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolveNullableStringField(array $data, string $key, ?string $fallback): ?string
    {
        if (!array_key_exists($key, $data)) {
            return $fallback;
        }

        return $this->normalizeOptionalString($data[$key]);
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /** @param array<string, mixed> $row */
    private function hydrateRow(array $row): AccessEntity
    {
        return new AccessEntity(
            id:                 (int) $row['id'],
            name:               (string) $row['name'],
            code:               isset($row['code']) ? (string) $row['code'] : null,
            description:        isset($row['description']) ? (string) $row['description'] : null,
            status:             (string) ($row['status'] ?? 'active'),
            specialAccess:      isset($row['special_access']) ? (int) $row['special_access'] : 1,
            createdAt:          isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt:          isset($row['updated_at']) ? (string) $row['updated_at'] : null,
            createdBy:          isset($row['created_by']) ? (int) $row['created_by'] : 1,
            owner:              isset($row['owner']) ? (int) $row['owner'] : 1,
            ownerType:          (string) ($row['owner_type'] ?? 'user'),
            coOwners:           isset($row['co_owners']) ? (string) $row['co_owners'] : null,
            assignedUsersCount: isset($row['assigned_users_count']) ? (int) $row['assigned_users_count'] : 0,
        );
    }
}
