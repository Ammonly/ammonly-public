<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Resolves faceted filter options, relation options, picklists, and user reference choices from database
 * with strict row ceilings, cursor closure, CBAC checks, Helpdesk tenant isolation, and `special_access = 1`.
 */
final readonly class SqlFacetedOptionsResolver
{
    private const int DEFAULT_SAFETY_CEILING = 5000;
    private const string TIER_PREFIX_PATTERN = '/^[phcs]_$/';

    private string $tablePrefix;
    private SqlFacetedRelationQueryHelper $relationHelper;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $guard = null,
        ?SqlFacetedRelationQueryHelper $relationHelper = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = self::assertValidTierPrefix($resolvedPrefix);
        $this->relationHelper = $relationHelper ?? new SqlFacetedRelationQueryHelper(
            $pdo,
            $this->tablePrefix,
            $guard
        );
    }

    /**
     * @return array<int, array{id: int, name: string, label: string}>
     */
    public function findAllModuleOptions(): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $sql = "SELECT `id`, `name`, `label` FROM {$table} WHERE `is_active` = 1 ORDER BY `label` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        /** @var array<int, array{id: int, name: string, label: string}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * @param array<FieldMetadata> $fields
     * @return array<string, array<int, array{id: int|string, label: string, is_active?: int}>>
     */
    public function findFacetedFilterOptions(
        array $fields,
        ?ModuleMetadata $module = null,
        ?PermissionContext $context = null,
    ): array {
        if ($context === null || !$context->isAuthenticated()) {
            return [];
        }

        $result = [];
        foreach ($fields as $field) {
            if (!$field->isFilterable) {
                continue;
            }
            if (
                $module !== null
                && $this->guard !== null
                && !$this->guard->canField($context, $module->name, $field->fieldKey, 'read')
            ) {
                continue;
            }
            $opts = $this->resolveFieldFacetedOptions($field, $module, $context);
            if ($opts !== null) {
                $result[$field->fieldKey] = $opts;
            }
        }

        return $result;
    }

    /**
     * @return array<int, array{id: int|string, label: string, is_active?: int}>|null
     */
    private function resolveFieldFacetedOptions(
        FieldMetadata $field,
        ?ModuleMetadata $module,
        PermissionContext $context
    ): ?array {
        if ($field->relationTable !== null && $field->relationKey !== null && $field->relationLabel !== null) {
            return $this->resolveRelationOptions($field, $module, $context);
        }
        if ($field->filterOptions === []) {
            return null;
        }

        $options = [];
        foreach ($field->filterOptions as $val => $label) {
            $options[] = [
                'id'    => (string) $val,
                'label' => (string) $label,
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{id: int, label: string, is_active?: int}>
     */
    public function resolveRelationOptions(
        FieldMetadata $field,
        ?ModuleMetadata $module = null,
        ?PermissionContext $context = null
    ): array {
        if (
            $field->relationTable === null
            || $field->relationKey === null
            || $context === null
            || !$context->isAuthenticated()
        ) {
            return [];
        }

        return $this->relationHelper->resolveRelationOptions($field, $module, $context);
    }

    /** @return array<int, array{id: int, label: string, is_active: int, is_superuser?: int}> */
    public function findAllUserOptions(
        ?string $tablePrefix = null,
        int $maxRows = 0,
        ?PermissionContext $context = null
    ): array {
        $effectivePrefix = self::assertValidTierPrefix($tablePrefix ?? $this->tablePrefix);
        $tier = AppTier::tryFromPrefix($effectivePrefix);
        $table = $tier !== null ? $tier->usersTable() : $effectivePrefix . 'mod_users_records';
        [$whereSql, $params, $allowed] = $this->relationHelper->buildDirectoryScopeClause(
            $table,
            $effectivePrefix,
            'users',
            $context,
            true
        );
        if (!$allowed) {
            return [];
        }
        $limit = $this->resolveUserOptionsLimit($maxRows);

        return $this->queryUserOptions($table, $effectivePrefix, $whereSql, $params, $limit);
    }

    /**
     * @param array<string, int> $params
     * @return array<int, array{id: int, label: string, is_active: int, is_superuser?: int}>
     */
    private function queryUserOptions(
        string $table,
        string $effectivePrefix,
        string $whereSql,
        array $params,
        int $limit
    ): array {
        try {
            $safeTable = SqlIdentifierValidator::quote($table);
            $whereClause = $whereSql !== '' ? " WHERE {$whereSql}" : '';
            $sql = 'SELECT `id`, `username` AS `label`, '
                . '(CASE WHEN `status` = \'active\' AND `special_access` = 1 THEN 1 ELSE 0 END) AS `is_active`, '
                . "`is_superuser` FROM {$safeTable}{$whereClause} "
                . "ORDER BY `is_active` DESC, `username` ASC LIMIT {$limit}";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var array<int, array{id: int, label: string, is_active: int, is_superuser?: int}> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $result = is_array($rows) ? $rows : [];
            if ($effectivePrefix === AppTier::PREFIX_PANEL) {
                $this->mergeSyncActors($result, $limit);
            }

            return $result;
        } catch (Exception $e) {
            error_log('User options query failed: ' . $e->getMessage());
            return [];
        }
    }

    private function resolveUserOptionsLimit(int $explicitLimit): int
    {
        if ($explicitLimit > 0) {
            return $explicitLimit;
        }
        $envLimit = (int) ($_ENV['AMMONLY_MAX_FACET_USERS'] ?? (getenv('AMMONLY_MAX_FACET_USERS') ?: 0));

        return $envLimit > 0 ? $envLimit : self::DEFAULT_SAFETY_CEILING;
    }

    /**
     * Merges Panel actor registry entries in O(U + S) using a hash-set lookup.
     *
     * @param array<int, array{id: int, label: string, is_active: int, is_superuser?: int}> $result
     */
    private function mergeSyncActors(array &$result, int $limit): void
    {
        $remaining = $limit - count($result);
        if ($remaining <= 0) {
            return;
        }

        try {
            $syncSql = 'SELECT `entity_id` AS `id`, `full_name` AS `label`, 1 AS `is_active`, '
                . "0 AS `is_superuser` FROM `p_core_sync_actors` ORDER BY `full_name` ASC LIMIT {$remaining}";
            $syncStmt = $this->pdo->query($syncSql);
            if ($syncStmt === false) {
                return;
            }

            $existingIdSet = [];
            foreach ($result as $r) {
                $existingIdSet[(int) ($r['id'] ?? 0)] = true;
            }

            while ($sRow = $syncStmt->fetch(PDO::FETCH_ASSOC)) {
                $sId = (int) ($sRow['id'] ?? 0);
                if ($sId > 0 && !isset($existingIdSet[$sId])) {
                    $result[] = [
                        'id' => $sId,
                        'label' => (string) ($sRow['label'] ?? ''),
                        'is_active' => 1,
                        'is_superuser' => 0,
                    ];
                    $existingIdSet[$sId] = true;
                }
            }
            $syncStmt->closeCursor();
        } catch (Exception) {
            $syncStmt = null;
        }
    }

    /**
     * @return array<int, array{id: int, label: string, is_active: int}>
     */
    public function findAllStructureOptions(?string $tablePrefix = null, ?PermissionContext $context = null): array
    {
        $prefix = self::assertValidTierPrefix($tablePrefix ?? $this->tablePrefix);
        $table = $prefix . 'mod_structure_records';
        [$whereSql, $params, $allowed] = $this->relationHelper->buildDirectoryScopeClause(
            $table,
            $prefix,
            'structure',
            $context
        );
        if (!$allowed) {
            return [];
        }

        try {
            $safeTable = SqlIdentifierValidator::quote($table);
            $whereClause = $whereSql !== '' ? " WHERE {$whereSql}" : '';
            $sql = 'SELECT `id`, `name` AS `label`, '
                . '(CASE WHEN `status` = \'active\' AND `special_access` = 1 THEN 1 ELSE 0 END) AS `is_active` '
                . "FROM {$safeTable}{$whereClause} ORDER BY `is_active` DESC, `sort_order` ASC, `name` ASC LIMIT 500";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var array<int, array{id: int, label: string, is_active: int}> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        } catch (Exception $e) {
            error_log('Structure options query failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findAllPicklistOptions(?int $moduleId = null): array
    {
        $pklTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_records');
        $modTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_value_records');
        $whereSql = $moduleId !== null ? 'WHERE p.`module_id` = :module_id' : '';
        $sql = 'SELECT p.`id`, p.`module_id`, p.`name`, p.`label`, p.`is_active`, '
            . 'm.`name` AS `module_name`, m.`label` AS `module_label`, '
            . 'COUNT(v.`id`) AS `values_count` '
            . "FROM {$pklTable} p "
            . "JOIN {$modTable} m ON m.`id` = p.`module_id` "
            . "LEFT JOIN {$valTable} v ON v.`picklist_id` = p.`id` "
            . $whereSql . ' '
            . 'GROUP BY p.`id`, p.`module_id`, p.`name`, p.`label`, p.`is_active`, m.`name`, m.`label` '
            . 'ORDER BY p.`is_active` DESC, p.`label` ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($moduleId !== null ? [':module_id' => $moduleId] : []);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findPicklistValues(int $picklistId): array
    {
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_value_records');
        $sql = 'SELECT `id`, `value`, `label`, `color`, `icon_class`, `is_default`, `sort_order` '
            . "FROM {$valTable} "
            . 'WHERE `picklist_id` = :picklist_id AND `is_active` = 1 '
            . 'ORDER BY `sort_order` ASC, `label` ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':picklist_id' => $picklistId]);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findAllUitypeOptions(): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_uitype_records');
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `name`, `label`, `category`, `db_type`, `icon_class`, '
                . '`description`, `is_searchable_type`, `supports_placeholder` '
                . "FROM {$table} ORDER BY `label` ASC"
            );
            $stmt->execute();
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        } catch (Exception) {
            $stmt = $this->pdo->prepare("SELECT `id`, `name`, `label` FROM {$table} ORDER BY `label` ASC");
            $stmt->execute();
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        }
    }

    private static function assertValidTierPrefix(string $prefix): string
    {
        if (preg_match(self::TIER_PREFIX_PATTERN, $prefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix "%s".', $prefix));
        }

        return $prefix;
    }
}
