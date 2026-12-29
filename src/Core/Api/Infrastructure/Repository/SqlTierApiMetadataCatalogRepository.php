<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Repository\TierApiMetadataCatalogRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;
use PDOStatement;

/**
 * SQL implementation of {@see TierApiMetadataCatalogRepositoryInterface}.
 *
 * @package App\Core\Api\Infrastructure\Repository
 */
final readonly class SqlTierApiMetadataCatalogRepository implements TierApiMetadataCatalogRepositoryInterface
{
    /** @var list<string> Explicit column whitelist for `{prefix}core_module_records`. */
    private const array MODULE_SELECT_COLUMNS = [
        'id', 'name', 'type', 'tier_id', 'tier', 'is_panel_managed', 'is_control_plane_only', 'is_configuration',
        'route_url', 'api_endpoint', 'has_list', 'has_grid', 'has_tree', 'has_kanban',
        'has_calendar', 'has_gantt', 'has_line_items', 'has_nested_set', 'is_active', 'special_access',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    public function queryModuleRows(string $table, AppTier $tier, bool $filterTierSql): array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);

        try {
            $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable));
            $selected = array_values(array_intersect(self::MODULE_SELECT_COLUMNS, $cols));
            if ($selected === []) {
                $selected = ['id', 'name', 'type', 'tier_id', 'is_panel_managed', 'is_active'];
                $cols = $selected;
            }
            $colSql = '`' . implode('`, `', $selected) . '`';
            $useTierFilter = $filterTierSql && in_array('tier_id', $cols, true);
            $sql = $useTierFilter
                ? "SELECT {$colSql} FROM `{$safeTable}` WHERE (`tier_id` = :tid OR :is_panel = 1)"
                : "SELECT {$colSql} FROM `{$safeTable}`";
            $stmt = $this->pdo->prepare($sql);
            $params = [];
            if ($useTierFilter) {
                $params = [':tid' => $tier->tierId(), ':is_panel' => $tier->isControlPlane() ? 1 : 0];
            }
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        } catch (PDOException $e) {
            error_log('[SqlTierApiMetadataCatalogRepo] Module query on ' . $safeTable . ': ' . $e->getMessage());

            return [];
        }
    }

    public function queryActiveActionRows(string $prefix): array
    {
        $table = SqlIdentifierValidator::assertIdentifier($prefix . 'core_action_records');

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `module_id`, `target_module_ids`, `name`, `category`, `target_type` "
                . "FROM `{$table}` WHERE `is_active` = 1 AND `special_access` = 1"
            );
            $stmt->execute([]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        } catch (PDOException $e) {
            error_log('[SqlTierApiMetadataCatalogRepo] Action query on ' . $table . ': ' . $e->getMessage());

            return [];
        }
    }

    public function queryActiveFieldRows(string $prefix): array
    {
        $table = SqlIdentifierValidator::assertIdentifier($prefix . 'core_field_records');

        try {
            $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
            $where = $this->resolveFieldFilterClause($cols);
            $stmt = $this->pdo->prepare(
                "SELECT `module_id`, `field_key` FROM `{$table}` WHERE {$where} "
                . 'ORDER BY `module_id` ASC, `field_key` ASC'
            );
            $stmt->execute([]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        } catch (PDOException $e) {
            error_log('[SqlTierApiMetadataCatalogRepo] Field query on ' . $table . ': ' . $e->getMessage());

            return [];
        }
    }

    /** @var int Batch chunk size staying under SQLite 999 bind parameter limit (50 * 15 = 750). */
    private const int METHODS_BATCH_SIZE = 50;

    /** @var int Batch chunk size for tier binding upserts (200 * 3 = 600). */
    private const int TIER_BINDINGS_BATCH_SIZE = 200;

    public function persistTierMethods(AppTier $tier, array $methodsByCode): void
    {
        $prefix = $tier->prefix();
        $methodsTable = SqlIdentifierValidator::assertIdentifier($prefix . 'core_api_methods');
        $tierMethodsTable = SqlIdentifierValidator::assertIdentifier($prefix . 'core_tier_api_methods');
        $startedTx = false;

        try {
            $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
            if (!$tier->isControlPlane()) {
                $this->pdo->prepare("DELETE FROM `{$tierMethodsTable}` WHERE `tier_id` != :tid")
                    ->execute([':tid' => $tier->tierId()]);
            }
            $disableSql = "UPDATE `{$tierMethodsTable}` "
                . 'SET `is_enabled` = 0, `special_access` = 0 WHERE `tier_id` = :tid';
            $this->pdo->prepare($disableSql)->execute([':tid' => $tier->tierId()]);

            if ($methodsByCode !== []) {
                $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
                $defs = array_values($methodsByCode);
                $this->batchUpsertMethods($methodsTable, $defs, $isSqlite);
                $idMap = $this->loadMethodIdMap($methodsTable);
                $this->batchUpsertTierBindings($tierMethodsTable, $tier, $defs, $idMap, $isSqlite);
            }

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (PDOException $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[SqlTierApiMetadataCatalogRepository] SQL catalog persistence notice: ' . $e->getMessage());
        }
    }

    /** @param list<string> $cols */
    private function resolveFieldFilterClause(array $cols): string
    {
        if (in_array('special_access', $cols, true)) {
            return in_array('status', $cols, true)
                ? "`status` = 'active' AND `special_access` IN (0, 1)"
                : '`special_access` IN (0, 1)';
        }

        return '`is_active` = 1';
    }

    /** @param list<ApiMethodDefinition> $defs */
    private function batchUpsertMethods(string $methodsTable, array $defs, bool $isSqlite): void
    {
        $existingByCode = $this->loadExistingMethodRows($methodsTable);
        $toInsert = [];
        $toUpdate = [];
        foreach ($defs as $def) {
            $existing = $existingByCode[$def->methodCode] ?? null;
            if ($existing === null) {
                $toInsert[] = $def;
            } elseif ($this->methodDefinitionDiffers($def, $existing)) {
                $toUpdate[] = $def;
            }
        }

        $this->updateChangedMethods($methodsTable, $toUpdate);
        if ($toInsert !== []) {
            $this->insertNewMethods($methodsTable, $toInsert, $isSqlite);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function loadExistingMethodRows(string $methodsTable): array
    {
        $stmt = $this->pdo->query(
            "SELECT `method_code`, `api_plane`, `module_name`, `http_method`, `route_pattern`, `required_scope`, "
            . "`access_level`, `capability_type`, `capability_key`, `fields_read_json`, `fields_write_json`, "
            . "`requires_idempotency`, `requires_step_up_sudo`, `is_module_scoped`, `is_panel_only`, "
            . "`special_access` FROM `{$methodsTable}`"
        );
        if (!$stmt instanceof PDOStatement) {
            return [];
        }
        $rows = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $code = (string) ($row['method_code'] ?? '');
            if ($code !== '') {
                $rows[$code] = $row;
            }
        }
        $stmt->closeCursor();

        return $rows;
    }

    /** @param array<string, mixed> $existing */
    private function methodDefinitionDiffers(ApiMethodDefinition $def, array $existing): bool
    {
        $current = [
            (string) ($existing['api_plane'] ?? ''),
            (string) ($existing['module_name'] ?? ''),
            (string) ($existing['http_method'] ?? ''),
            (string) ($existing['route_pattern'] ?? ''),
            (string) ($existing['required_scope'] ?? ''),
            (string) ($existing['access_level'] ?? ''),
            (string) ($existing['capability_type'] ?? ''),
            (string) ($existing['capability_key'] ?? ''),
            $existing['fields_read_json'] !== null ? (string) $existing['fields_read_json'] : null,
            $existing['fields_write_json'] !== null ? (string) $existing['fields_write_json'] : null,
            (int) ($existing['requires_idempotency'] ?? 0),
            (int) ($existing['requires_step_up_sudo'] ?? 0),
            (int) ($existing['is_module_scoped'] ?? 0),
            (int) ($existing['is_panel_only'] ?? 0),
            (int) ($existing['special_access'] ?? 0),
        ];
        $desired = array_slice($this->flattenMethodParams($def), 1);
        $desired[] = 1;

        return $current !== $desired;
    }

    /** @param list<ApiMethodDefinition> $defs */
    private function updateChangedMethods(string $methodsTable, array $defs): void
    {
        if ($defs === []) {
            return;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$methodsTable}` SET "
            . '`api_plane` = ?, `module_name` = ?, `http_method` = ?, `route_pattern` = ?, `required_scope` = ?, '
            . '`access_level` = ?, `capability_type` = ?, `capability_key` = ?, `fields_read_json` = ?, '
            . '`fields_write_json` = ?, `requires_idempotency` = ?, `requires_step_up_sudo` = ?, '
            . '`is_module_scoped` = ?, `is_panel_only` = ?, `special_access` = 1 WHERE `method_code` = ?'
        );
        foreach ($defs as $def) {
            $params = array_slice($this->flattenMethodParams($def), 1);
            $params[] = $def->methodCode;
            $stmt->execute($params);
            $stmt->closeCursor();
        }
    }

    /** @param list<ApiMethodDefinition> $defs */
    private function insertNewMethods(string $methodsTable, array $defs, bool $isSqlite): void
    {
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        $dupUpdate = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE '
                . '`api_plane` = VALUES(`api_plane`), `module_name` = VALUES(`module_name`), '
                . '`http_method` = VALUES(`http_method`), `route_pattern` = VALUES(`route_pattern`), '
                . '`required_scope` = VALUES(`required_scope`), `access_level` = VALUES(`access_level`), '
                . '`capability_type` = VALUES(`capability_type`), `capability_key` = VALUES(`capability_key`), '
                . '`fields_read_json` = VALUES(`fields_read_json`), `fields_write_json` = VALUES(`fields_write_json`), '
                . '`requires_idempotency` = VALUES(`requires_idempotency`), '
                . '`requires_step_up_sudo` = VALUES(`requires_step_up_sudo`), '
                . '`is_module_scoped` = VALUES(`is_module_scoped`), `is_panel_only` = VALUES(`is_panel_only`), '
                . '`special_access` = 1';
        $cols = '(`method_code`, `api_plane`, `module_name`, `http_method`, `route_pattern`, `required_scope`, '
            . '`access_level`, `capability_type`, `capability_key`, `fields_read_json`, `fields_write_json`, '
            . '`requires_idempotency`, `requires_step_up_sudo`, `is_module_scoped`, `is_panel_only`, '
            . '`special_access`)';
        $rowPlaceholder = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)';

        foreach (array_chunk($defs, self::METHODS_BATCH_SIZE) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), $rowPlaceholder));
            $params = [];
            foreach ($chunk as $def) {
                array_push($params, ...$this->flattenMethodParams($def));
            }
            $stmt = $this->pdo->prepare("{$verb} `{$methodsTable}` {$cols} VALUES {$placeholders}{$dupUpdate}");
            $stmt->execute($params);
            $stmt->closeCursor();
        }
    }

    /** @return list<int|string|null> */
    private function flattenMethodParams(ApiMethodDefinition $def): array
    {
        return [
            $def->methodCode,
            $def->apiPlane->value,
            $def->moduleName,
            $def->httpMethod,
            $def->routePattern,
            $def->requiredScope,
            $def->accessLevel->value,
            $def->capabilityType,
            $def->capabilityKey,
            $this->encodeNullableJson($def->fieldsRead),
            $this->encodeNullableJson($def->fieldsWrite),
            $def->requiresIdempotency ? 1 : 0,
            $def->requiresStepUpSudo ? 1 : 0,
            $def->isModuleScoped ? 1 : 0,
            $def->isPanelOnly ? 1 : 0,
        ];
    }

    /** @param list<string>|null $fields */
    private function encodeNullableJson(?array $fields): ?string
    {
        if ($fields === null) {
            return null;
        }
        $encoded = json_encode($fields);

        return is_string($encoded) ? $encoded : null;
    }

    /** @return array<string, int> */
    private function loadMethodIdMap(string $methodsTable): array
    {
        $stmt = $this->pdo->query("SELECT `id`, `method_code` FROM `{$methodsTable}`");
        if (!$stmt instanceof PDOStatement) {
            return [];
        }
        $map = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $code = (string) ($row['method_code'] ?? '');
            if ($code !== '') {
                $map[$code] = (int) $row['id'];
            }
        }
        $stmt->closeCursor();

        return $map;
    }

    /**
     * @param list<ApiMethodDefinition> $defs
     * @param array<string, int>        $idMap
     */
    private function batchUpsertTierBindings(
        string $tierMethodsTable, AppTier $tier, array $defs, array $idMap, bool $isSqlite,
    ): void {
        $rows = [];
        foreach ($defs as $def) {
            $methodId = $idMap[$def->methodCode] ?? null;
            if ($methodId === null) {
                continue;
            }
            $authTypes = match ($def->apiPlane) {
                ApiPlane::System => 'ed25519_panel,internal',
                ApiPlane::User   => 'session,api_key,internal',
                ApiPlane::Guest  => 'guest,api_key',
            };
            $rows[] = [$tier->tierId(), $methodId, $authTypes];
        }
        if ($rows === []) {
            return;
        }
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        $dupUpdate = $isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `is_enabled` = 1, '
            . '`allowed_auth_types` = VALUES(`allowed_auth_types`), `special_access` = 1';
        $cols = '(`tier_id`, `api_method_id`, `is_enabled`, `allowed_auth_types`, `special_access`)';
        foreach (array_chunk($rows, self::TIER_BINDINGS_BATCH_SIZE) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '(?, ?, 1, ?, 1)'));
            $params = [];
            foreach ($chunk as [$tierId, $methodId, $authTypes]) {
                array_push($params, $tierId, $methodId, $authTypes);
            }
            $stmt = $this->pdo->prepare("{$verb} `{$tierMethodsTable}` {$cols} VALUES {$placeholders}{$dupUpdate}");
            $stmt->execute($params);
            $stmt->closeCursor();
        }
    }
}
