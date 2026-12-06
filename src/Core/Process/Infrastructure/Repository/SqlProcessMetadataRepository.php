<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Process\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Process\Domain\Model\ModuleProcessConfig;
use App\Core\Process\Domain\Model\StageOptionMetadata;
use App\Core\Process\Domain\Repository\ProcessMetadataRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * SQL repository resolving declarative module process configurations, stage option metadata,
 * reason dictionaries, and Checklist weighted completion percentages.
 *
 * @package App\Core\Process\Infrastructure\Repository
 */
final class SqlProcessMetadataRepository implements ProcessMetadataRepositoryInterface, ResettableCacheInterface
{
    /** @var array<string, ModuleProcessConfig|null> */
    private static array $configCache = [];

    /** @var array<string, array<string, StageOptionMetadata>> */
    private static array $stageCache = [];

    private readonly string $defaultPrefix;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?string $defaultPrefix = null,
    ) {
        $this->defaultPrefix = $defaultPrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public static function resetMemoryState(): void
    {
        self::$configCache = [];
        self::$stageCache = [];
    }

    public static function clearMemoryCache(): void
    {
        self::resetMemoryState();
    }

    /** {@inheritdoc} */
    public function findModuleProcessConfig(string $moduleName, ?string $tablePrefix = null): ?ModuleProcessConfig
    {
        $mod = strtolower(trim($moduleName));
        if (!$this->hasActiveDriver() || $mod === '') {
            return null;
        }

        $prefix = $this->sanitizePrefix($tablePrefix ?? $this->defaultPrefix);
        $cacheKey = $prefix . $mod;
        $isSqlite = $this->isSqliteDriver();
        if (!$isSqlite && array_key_exists($cacheKey, self::$configCache)) {
            return self::$configCache[$cacheKey];
        }

        $config = $this->queryModuleProcessConfig($prefix, $mod);
        if (!$isSqlite) {
            self::$configCache[$cacheKey] = $config;
            RuntimeMemoryRegistry::register(self::class);
        }

        return $config;
    }

    /** {@inheritdoc} */
    public function findStageOptions(string $moduleName, string $stageField, ?string $tablePrefix = null): array
    {
        $mod = strtolower(trim($moduleName));
        $field = trim($stageField);
        if (!$this->hasActiveDriver() || $mod === '' || $field === '') {
            return [];
        }

        $prefix = $this->sanitizePrefix($tablePrefix ?? $this->defaultPrefix);
        $cacheKey = $prefix . $mod . ':' . $field;
        $isSqlite = $this->isSqliteDriver();
        if (!$isSqlite && isset(self::$stageCache[$cacheKey])) {
            return self::$stageCache[$cacheKey];
        }

        $options = $this->queryStageOptionsFromDatabase($prefix, $mod, $field);
        if (!$isSqlite) {
            self::$stageCache[$cacheKey] = $options;
            RuntimeMemoryRegistry::register(self::class);
        }

        return $options;
    }

    /** {@inheritdoc} */
    public function findPicklistOptionsById(int $picklistId, ?string $tablePrefix = null): array
    {
        if ($this->pdo === null || $picklistId <= 0) {
            return [];
        }

        $prefix = $this->sanitizePrefix($tablePrefix ?? $this->defaultPrefix);
        $valTable = SqlIdentifierValidator::assertIdentifier($prefix . 'core_picklist_value_records', 'picklist_vals');
        $sql = 'SELECT `value`, `label` '
             . "FROM `{$valTable}` "
             . 'WHERE `picklist_id` = :pid AND `is_active` = 1 '
             . 'ORDER BY `sort_order` ASC, `id` ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':pid' => $picklistId]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlProcessMetadataRepository::findPicklistOptionsById] ' . $e->getMessage());

            return [];
        }

        return array_values(array_map(static fn(array $r): array => [
            'value' => (string) ($r['value'] ?? ''),
            'label' => (string) ($r['label'] ?? ''),
        ], $rows));
    }

    /** {@inheritdoc} */
    public function computeChecklistWeightedCompletion(
        string $moduleName,
        int $recordId,
        ?string $tablePrefix = null,
    ): ?int {
        $mod = strtolower(trim($moduleName));
        if ($this->pdo === null || $mod === '') {
            return null;
        }

        $prefix = $this->sanitizePrefix($tablePrefix ?? $this->defaultPrefix);
        $itemsTable = SqlIdentifierValidator::assertIdentifier($prefix . 'mod_checklist_records', 'checklist_items');
        $relTable = SqlIdentifierValidator::assertIdentifier($prefix . 'rel_checklist_records', 'checklist_rels');
        $sql = 'SELECT SUM(GREATEST(i.`weight`, 1)) AS `total_weight`, '
             . 'SUM(CASE WHEN r.`is_completed` = 1 THEN GREATEST(i.`weight`, 1) ELSE 0 END) AS `done_weight` '
             . "FROM `{$itemsTable}` i "
             . "LEFT JOIN `{$relTable}` r ON r.`checklist_id` = i.`id` "
             . 'AND r.`target_module` = i.`target_module` AND r.`target_record_id` = :rid '
             . 'WHERE i.`target_module` = :mod AND i.`special_access` = 1 AND i.`is_active` = 1';
        if ($this->isSqliteDriver()) {
            $sql = str_replace('GREATEST(i.`weight`, 1)', 'MAX(i.`weight`, 1)', $sql);
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':rid' => max(0, $recordId), ':mod' => $mod]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlProcessMetadataRepository::computeChecklistWeightedCompletion] ' . $e->getMessage());

            return null;
        }

        $totalWeight = is_array($row) ? (int) ($row['total_weight'] ?? 0) : 0;
        $doneWeight = is_array($row) ? (int) ($row['done_weight'] ?? 0) : 0;

        return $totalWeight > 0 ? (int) round(($doneWeight / $totalWeight) * 100.0) : null;
    }

    private function queryModuleProcessConfig(string $prefix, string $moduleName): ?ModuleProcessConfig
    {
        $table = SqlIdentifierValidator::assertIdentifier($prefix . 'core_module_records', 'module_table');
        $sql = "SELECT `process_config_json` FROM `{$table}` WHERE `name` = :mod AND `special_access` = 1 LIMIT 1";

        try {
            $stmt = $this->pdo?->prepare($sql);
            if ($stmt === null) {
                return null;
            }
            $stmt->execute([':mod' => $moduleName]);
            $raw = $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[SqlProcessMetadataRepository::queryModuleProcessConfig] ' . $e->getMessage());

            return null;
        }

        return ModuleProcessConfig::fromRawJson($moduleName, $raw);
    }

    /**
     * @return array<string, StageOptionMetadata>
     */
    private function queryStageOptionsFromDatabase(string $prefix, string $mod, string $field): array
    {
        $modTable = SqlIdentifierValidator::assertIdentifier($prefix . 'core_module_records', 'module_table');
        $fldTable = SqlIdentifierValidator::assertIdentifier($prefix . 'core_field_records', 'field_table');
        $valTable = SqlIdentifierValidator::assertIdentifier($prefix . 'core_picklist_value_records', 'picklist_vals');
        $sql = 'SELECT pv.`value`, pv.`label`, pv.`sort_order`, pv.`color`, pv.`icon_class`, '
             . 'pv.`stage_category`, pv.`default_probability`, pv.`sla_max_hours`, '
             . 'pv.`requires_reason_picklist_id`, pv.`followup_preset_json`, pv.`stage_hint` '
             . "FROM `{$valTable}` pv "
             . "INNER JOIN `{$fldTable}` f ON f.`picklist_id` = pv.`picklist_id` "
             . "INNER JOIN `{$modTable}` m ON m.`id` = f.`module_id` "
             . 'WHERE m.`name` = :mod AND f.`field_key` = :fld AND pv.`is_active` = 1 '
             . 'ORDER BY pv.`sort_order` ASC, pv.`id` ASC';

        try {
            $stmt = $this->pdo?->prepare($sql);
            if ($stmt === null) {
                return [];
            }
            $stmt->execute([':mod' => $mod, ':fld' => $field]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlProcessMetadataRepository::queryStageOptionsFromDatabase] ' . $e->getMessage());

            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            $meta = StageOptionMetadata::fromRow($row);
            if ($meta->value !== '') {
                $map[$meta->value] = $meta;
            }
        }

        return $map;
    }

    private function hasActiveDriver(): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return is_string($driver) && in_array($driver, ['mysql', 'sqlite', 'pgsql'], true);
    }

    private function isSqliteDriver(): bool
    {
        return $this->pdo !== null && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private function sanitizePrefix(?string $prefix): string
    {
        $trimmed = $prefix !== null ? trim($prefix) : '';
        if (TierRegistry::isValidPrefix((string) ($trimmed))) {
            return $trimmed;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }
}
