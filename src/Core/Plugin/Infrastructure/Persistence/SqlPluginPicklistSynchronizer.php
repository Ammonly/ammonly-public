<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Infrastructure\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Plugin\Application\Service\PluginManifestLoader;
use App\Core\Plugin\Domain\Model\PluginManifest;
use Exception;
use PDO;

/**
 * Declaratively registers missing plugin `widget_type` values into picklist `1308` (`layout_widget_type`)
 * using natural-key matching `(picklist_id, value)` and explicit `origin` ownership (zero numeric ID floors).
 */
final readonly class SqlPluginPicklistSynchronizer
{
    public const int PICKLIST_ID_WIDGET_TYPE = 1308;

    public function __construct(
        private PDO $pdo,
        private ?PluginManifestLoader $loader = null,
    ) {
    }

    /**
     * Synchronizes discovered plugin manifests for `$profile` into `{prefix}core_picklist_value_records`.
     *
     * @param array<string, bool>|null $existingTables Optional pre-fetched map of exact table names.
     */
    public function synchronizeForTier(
        string $projectRoot,
        string $tablePrefix,
        ?string $profile = null,
        ?array $existingTables = null,
    ): int {
        $valuesTable = $tablePrefix . 'core_picklist_value_records';
        $picklistsTable = $tablePrefix . 'core_picklist_records';
        $tablesMissing = $existingTables !== null
            && (!isset($existingTables[$valuesTable]) || !isset($existingTables[$picklistsTable]));
        $manifests = $tablesMissing
            ? []
            : ($this->loader ?? new PluginManifestLoader())->discoverForProfile($projectRoot, $profile);
        if ($manifests === []) {
            return 0;
        }

        $upserted = 0;
        try {
            if ($this->picklistExists($picklistsTable)) {
                $upserted = $this->applyManifestPicklistEntries($valuesTable, $manifests);
            }
        } catch (Exception $e) {
            error_log('[SqlPluginPicklistSynchronizer] Sync skipped: ' . $e->getMessage());
        }

        return $upserted;
    }

    /**
     * @param array<string, PluginManifest> $manifests
     */
    private function applyManifestPicklistEntries(string $valuesTable, array $manifests): int
    {
        $hasOriginCol = $this->tableHasOriginColumn($valuesTable);
        $existing = $this->fetchExistingValues($valuesTable, $hasOriginCol);
        $sortCursor = $existing['max_sort'] + 1;
        $upserted = 0;

        foreach ($manifests as $manifest) {
            $existingOrigin = $existing['rows'][$manifest->key] ?? null;
            if ($existingOrigin === null) {
                $this->insertPicklistValue($valuesTable, $manifest, $sortCursor++, $hasOriginCol);
                ++$upserted;
            } elseif ($this->mayUpdateExistingRow($existingOrigin, $manifest)) {
                $this->updatePicklistValue($valuesTable, $manifest, $hasOriginCol);
                ++$upserted;
            }
        }

        return $upserted;
    }

    private function picklistExists(string $picklistsTable): bool
    {
        $quoted = SqlIdentifierValidator::quote($picklistsTable);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quoted} WHERE `id` = :pid LIMIT 1");
        $stmt->execute([':pid' => self::PICKLIST_ID_WIDGET_TYPE]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array{rows: array<string, string>, max_sort: int}
     */
    private function fetchExistingValues(string $valuesTable, bool $hasOrigin): array
    {
        $quoted = SqlIdentifierValidator::quote($valuesTable);
        $cols = $hasOrigin ? '`value`, `origin`, `sort_order`' : '`value`, `sort_order`';
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$quoted} WHERE `picklist_id` = :pid");
        $stmt->execute([':pid' => self::PICKLIST_ID_WIDGET_TYPE]);

        $rows = [];
        $maxSort = 70;
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $val = strtolower(trim((string) ($row['value'] ?? '')));
            if ($val !== '') {
                $rows[$val] = strtolower(trim((string) ($row['origin'] ?? PluginManifest::ORIGIN_CORE)));
            }
            $sort = isset($row['sort_order']) ? (int) $row['sort_order'] : 0;
            if ($sort > $maxSort) {
                $maxSort = $sort;
            }
        }

        return ['rows' => $rows, 'max_sort' => $maxSort];
    }

    private function tableHasOriginColumn(string $valuesTable): bool
    {
        $quoted = SqlIdentifierValidator::quote($valuesTable);
        try {
            $stmt = $this->pdo->query("SELECT `origin` FROM {$quoted} LIMIT 1");

            return $stmt !== false;
        } catch (Exception $e) {
            error_log('[SqlPluginPicklistSynchronizer] Origin column probe notice: ' . $e->getMessage());

            return false;
        }
    }

    private function mayUpdateExistingRow(string $existingOrigin, PluginManifest $manifest): bool
    {
        if ($existingOrigin === PluginManifest::ORIGIN_CUSTOM) {
            return $manifest->origin === PluginManifest::ORIGIN_CUSTOM;
        }
        if ($existingOrigin === PluginManifest::ORIGIN_EXTENSION) {
            return $manifest->origin !== PluginManifest::ORIGIN_CORE;
        }

        return false;
    }

    private function insertPicklistValue(
        string $valuesTable,
        PluginManifest $manifest,
        int $sortOrder,
        bool $hasOriginCol,
    ): void {
        $quoted = SqlIdentifierValidator::quote($valuesTable);
        $shortCode = strtoupper(substr(preg_replace('/[^a-z0-9]/i', '_', $manifest->key) ?? $manifest->key, 0, 12));
        if ($hasOriginCol) {
            $sql = "INSERT INTO {$quoted} "
                . '(`picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`, '
                . '`is_default`, `is_editable`, `is_active`, `origin`, `special_access`, `created_by`, `owner`) '
                . 'VALUES (:pid, :val, :sc, :lbl, :sort, :color, :icon, 0, 1, 1, :origin, 1, 1, 1)';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':pid'    => self::PICKLIST_ID_WIDGET_TYPE,
                ':val'    => $manifest->key,
                ':sc'     => $shortCode,
                ':lbl'    => $manifest->label,
                ':sort'   => $sortOrder,
                ':color'  => $this->resolveToneColor($manifest),
                ':icon'   => $manifest->icon,
                ':origin' => $manifest->origin,
            ]);
            return;
        }

        $sql = "INSERT INTO {$quoted} "
            . '(`picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`, '
            . '`is_default`, `is_editable`, `is_active`, `created_by`, `owner`) '
            . 'VALUES (:pid, :val, :sc, :lbl, :sort, :color, :icon, 0, 1, 1, 1, 1)';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':pid'   => self::PICKLIST_ID_WIDGET_TYPE,
            ':val'   => $manifest->key,
            ':sc'    => $shortCode,
            ':lbl'   => $manifest->label,
            ':sort'  => $sortOrder,
            ':color' => $this->resolveToneColor($manifest),
            ':icon'  => $manifest->icon,
        ]);
    }

    private function updatePicklistValue(string $valuesTable, PluginManifest $manifest, bool $hasOriginCol): void
    {
        $quoted = SqlIdentifierValidator::quote($valuesTable);
        $originSet = $hasOriginCol ? ', `origin` = :origin' : '';
        $sql = "UPDATE {$quoted} SET `label` = :lbl, `icon_class` = :icon{$originSet} "
            . 'WHERE `picklist_id` = :pid AND `value` = :val';
        $params = [
            ':lbl'  => $manifest->label,
            ':icon' => $manifest->icon,
            ':pid'  => self::PICKLIST_ID_WIDGET_TYPE,
            ':val'  => $manifest->key,
        ];
        if ($hasOriginCol) {
            $params[':origin'] = $manifest->origin;
        }
        $this->pdo->prepare($sql)->execute($params);
    }

    private function resolveToneColor(PluginManifest $manifest): string
    {
        return match ($manifest->pluginType) {
            'commerce'       => 'teal',
            'auth'           => 'orange',
            'navigation'     => 'blue',
            'seo'            => 'purple',
            'ui_shell'       => 'indigo',
            'content_plugin' => 'cyan',
            default          => 'green',
        };
    }
}
