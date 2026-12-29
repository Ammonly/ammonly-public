<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Repository\CompanyScopedRepositoryTrait;
use App\Core\Engine\Domain\Repository\DataMappingRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

final readonly class SqlDataMappingRepository implements DataMappingRepositoryInterface
{
    use CompanyScopedRepositoryTrait;

    private const string LEGACY_SELECT_COLS =
        '`id`, `source_module_id`, `target_module_id`, `mapping_name`, `mapping_rules`, '
        . '`is_active`, `created_at`, `updated_at`, `created_by`, `owner`';

    private string $tablePrefix;

    public function __construct(
        protected PDO $pdo,
        ?string $tablePrefix = null,
        protected ?InstanceContextManagerInterface $instanceManager = null,
        protected ?PDO $userPdo = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function findMapping(int $sourceModuleId, int $targetModuleId): ?array
    {
        $table = $this->tablePrefix . 'core_data_mapping_records';
        $pdo = $this->getPdo();
        $cols = $this->resolveSelectColumnsSql($table);
        $schemaCols = SqlModuleCatalogReader::isRealDriver($pdo)
            ? SqlTableSchemaHelper::getTableColumns($pdo, $table)
            : [];
        $activeFilter = ($schemaCols === [] || isset($schemaCols['is_active'])) ? ' AND `is_active` = 1' : '';
        $accessFilter = ($schemaCols === [] || isset($schemaCols['special_access'])) ? ' AND `special_access` = 1' : '';
        $sql = "SELECT {$cols} FROM `{$table}` WHERE `source_module_id` = :source "
            . "AND `target_module_id` = :target{$activeFilter}{$accessFilter} LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            'source' => $sourceModuleId,
            'target' => $targetModuleId,
        ]);

        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($result) ? $this->decodeRowJsonColumns($result) : null;
    }

    public function findAll(): array
    {
        $table = $this->tablePrefix . 'core_data_mapping_records';
        $cols = $this->resolveSelectColumnsSql($table);
        $sql = "SELECT {$cols} FROM `{$table}` ORDER BY `mapping_name` ASC";

        $stmt = $this->getPdo()->query($sql);
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return array_map($this->decodeRowJsonColumns(...), $rows);
    }

    public function save(array $data): int
    {
        $table = $this->tablePrefix . 'core_data_mapping_records';
        $pdo = $this->getPdo();
        $schemaCols = SqlModuleCatalogReader::isRealDriver($pdo)
            ? SqlTableSchemaHelper::getTableColumns($pdo, $table)
            : [];

        [$sql, $params] = $this->buildUpsertStatement($table, $data, $schemaCols, $pdo);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $lastId = (int) $pdo->lastInsertId();
        if ($lastId > 0) {
            return $lastId;
        }

        $existing = $this->findMapping((int) $data['source_module_id'], (int) $data['target_module_id']);

        return (int) ($existing['id'] ?? 0);
    }

    private function resolveSelectColumnsSql(string $table): string
    {
        $pdo = $this->getPdo();
        if (!SqlModuleCatalogReader::isRealDriver($pdo)) {
            return self::LEGACY_SELECT_COLS;
        }
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table));

        return $cols !== []
            ? implode(', ', array_map(static fn(string $c): string => "`{$c}`", $cols))
            : self::LEGACY_SELECT_COLS;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeRowJsonColumns(array $row): array
    {
        if (isset($row['mapping_rules']) && is_string($row['mapping_rules'])) {
            $row['mapping_rules'] = json_decode($row['mapping_rules'], true);
        }
        if (isset($row['default_target_values_json']) && is_string($row['default_target_values_json'])) {
            $decodedDefaults = json_decode($row['default_target_values_json'], true);
            $row['default_target_values'] = is_array($decodedDefaults) ? $decodedDefaults : [];
        }
        if (isset($row['source_post_update_json']) && is_string($row['source_post_update_json'])) {
            $decodedPost = json_decode($row['source_post_update_json'], true);
            $row['source_post_update'] = is_array($decodedPost) ? $decodedPost : [];
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $schemaCols
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildUpsertStatement(string $table, array $data, array $schemaCols, PDO $pdo): array
    {
        $creator = (int) ($data['created_by'] ?? 1);
        $owner = (int) ($data['owner'] ?? $creator);
        $rules = is_array($data['mapping_rules'] ?? null)
            ? (string) json_encode($data['mapping_rules'])
            : (string) ($data['mapping_rules'] ?? '[]');

        $columns = ['source_module_id', 'target_module_id', 'mapping_name', 'mapping_rules', 'created_by', 'owner'];
        $params = [
            'source_module_id' => (int) $data['source_module_id'],
            'target_module_id' => (int) $data['target_module_id'],
            'mapping_name'     => (string) ($data['mapping_name'] ?? 'Default Mapping'),
            'mapping_rules'    => $rules,
            'created_by'       => $creator,
            'owner'            => $owner,
        ];

        $rawDefaults = $data['default_target_values'] ?? ($data['default_target_values_json'] ?? null);
        $rawPost = $data['source_post_update'] ?? ($data['source_post_update_json'] ?? null);
        $rawCopy = $data['copy_line_items'] ?? ($data['copy_inventory_items'] ?? null);
        $copyFlag = $rawCopy !== null ? (int) (bool) $rawCopy : null;
        $optional = [
            'source_module_name'         => $data['source_module_name'] ?? null,
            'target_module_name'         => $data['target_module_name'] ?? null,
            'action_code'                => $data['action_code'] ?? null,
            'duplicate_guard_field'      => $data['duplicate_guard_field'] ?? null,
            'copy_line_items'            => $copyFlag,
            'copy_inventory_items'       => $copyFlag,
            'default_target_values_json' => $this->encodeOptionalJson($rawDefaults),
            'source_post_update_json'    => $this->encodeOptionalJson($rawPost),
        ];

        foreach ($optional as $col => $val) {
            if ($val !== null && isset($schemaCols[$col])) {
                $columns[] = $col;
                $params[$col] = $val;
            }
        }

        $colList = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
        $valList = implode(', ', array_map(static fn(string $c): string => ":{$c}", $columns));
        $isSqlite = SqlModuleCatalogReader::isRealDriver($pdo)
            && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        if ($isSqlite) {
            return ["INSERT OR REPLACE INTO `{$table}` ({$colList}) VALUES ({$valList})", $params];
        }

        $immutableCols = ['source_module_id', 'target_module_id', 'created_by', 'owner'];
        $updates = array_values(array_filter(
            $columns,
            static fn(string $c): bool => !in_array($c, $immutableCols, true)
        ));
        $updSql = implode(', ', array_map(static fn(string $c): string => "`{$c}` = VALUES(`{$c}`)", $updates));

        return [
            "INSERT INTO `{$table}` ({$colList}) VALUES ({$valList}) "
            . "ON DUPLICATE KEY UPDATE {$updSql}, `updated_at` = CURRENT_TIMESTAMP(6)",
            $params,
        ];
    }

    private function encodeOptionalJson(mixed $value): ?string
    {
        if (is_array($value)) {
            return (string) json_encode($value);
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
