<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMetadataQueryRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of ProfileMetadataQueryRepositoryInterface.
 *
 * @package App\Modules\Panel\Identity\Profiles\Infrastructure\Repository
 * @phpstan-import-type BatchFieldItem from ProfileMetadataQueryRepositoryInterface
 */
final readonly class SqlProfileMetadataQueryRepository implements ProfileMetadataQueryRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function cacheIdentityKey(): string
    {
        $pdoId = $this->pdo !== null ? (string) spl_object_id($this->pdo) : 'nopdo';
        $driver = $this->pdo !== null ? (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) : 'none';

        return $pdoId . ':' . $driver . ':' . $this->tablePrefix;
    }

    /** @return array<string, mixed>|null */
    public function findUserSummaryById(int $userId): ?array
    {
        if ($this->pdo === null || $userId <= 0) {
            return null;
        }

        $tier = AppTier::tryFromPrefix($this->tablePrefix) ?? (new TierPrefixResolver())->resolveTier();
        $quotedTable = SqlIdentifierValidator::quote($tier->usersTable());
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `username`, `first_name`, `last_name`, `is_superuser`, `profile_id` '
                . "FROM {$quotedTable} WHERE `id` = :uid LIMIT 1"
            );
            $stmt->execute([':uid' => $userId]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($userData) ? $userData : null;
        } catch (Exception $e) {
            error_log('[SqlProfileMetadataQueryRepository::findUserSummaryById] ' . $e->getMessage());

            return null;
        }
    }

    /** @return array<int, list<BatchFieldItem>> */
    public function fetchAllFieldsGroupedByModule(): array
    {
        $rows = $this->executeFieldMetadataQuery();
        if ($rows === []) {
            return [];
        }

        $grouped = [];
        foreach ($rows as $row) {
            $modId = (int) ($row['module_id'] ?? 0);
            $grouped[$modId][] = [
                'id'          => (int) ($row['id'] ?? 0),
                'field_key'   => (string) ($row['field_key'] ?? ''),
                'label'       => (string) ($row['label'] ?? ''),
                'uitype_name' => (string) ($row['uitype_name'] ?? 'Text'),
                'is_system'   => (bool) ($row['is_system'] ?? 0),
            ];
        }

        return $grouped;
    }

    /** @return array<string, list<array<string, mixed>>> */
    public function fetchRegisteredActions(): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $rows = $this->queryActionTable($this->tablePrefix . 'core_action_records');
        $byPrefix = $rows !== [] ? [$this->tablePrefix => $rows] : [];
        $byPrefix['default'] = $rows;

        return $byPrefix;
    }

    /** @return list<array<string, mixed>> */
    private function executeFieldMetadataQuery(): array
    {
        if ($this->pdo === null) {
            return [];
        }

        try {
            $fTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
            $uTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_uitype_records');
            $stmt = $this->pdo->prepare(
                'SELECT `f`.`id`, `f`.`module_id`, `f`.`field_key`, `f`.`label`, `f`.`is_system`, '
                . '`u`.`name` AS `uitype_name` '
                . "FROM {$fTable} `f` "
                . "JOIN {$uTable} `u` ON `u`.`id` = `f`.`uitype_id` "
                . 'ORDER BY `f`.`sort_order` ASC, `f`.`id` ASC'
            );
            $stmt->execute();

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlProfileMetadataQueryRepository::executeFieldMetadataQuery] ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    private function queryActionTable(string $table): array
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $primarySql = 'SELECT `id`, `module_id`, `target_module_ids`, `name`, `label`, `category`, '
            . "`target_type`, `icon_class` FROM {$quotedTable} "
            . 'WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC';
        $fallbackSql = 'SELECT `id`, `module_id`, `name`, `label`, `category`, `target_type`, `icon_class` '
            . "FROM {$quotedTable} WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC";

        return $this->fetchActionRows($primarySql) ?? $this->fetchActionRows($fallbackSql) ?? [];
    }

    /** @return list<array<string, mixed>>|null */
    private function fetchActionRows(string $sql): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute();

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlProfileMetadataQueryRepository::fetchActionRows] ' . $e->getMessage());

            return null;
        }
    }
}
