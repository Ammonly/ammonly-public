<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * SQL repository reading and persisting module-level default view configurations
 * (`{prefix}core_module_records.view_defaults_json`, `cards_config_json`, `default_view`)
 * and resetting personal user view overrides (`core_user_preference_records`, `core_filter_user_columns`).
 *
 * @package App\Core\RecordView\Infrastructure\Repository
 */
final readonly class SqlModuleViewDefaultsRepository
{
    /**
     * Loads and indexes all non-empty `view_defaults_json` rows for `$safePrefix`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fetchTierDefaultsMap(?PDO $pdo, string $safePrefix, AppTier $tier): array
    {
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return [];
        }
        $table = $safePrefix . 'core_module_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['view_defaults_json'], $cols['name'])) {
            return [];
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $sysCol = isset($cols['system_key']) ? ', `system_key`' : '';
        $tierCol = isset($cols['tier_id']) ? ', `tier_id`' : '';
        $sql = "SELECT `name`{$sysCol}{$tierCol}, `view_defaults_json` FROM {$quotedTable} "
            . 'WHERE `view_defaults_json` IS NOT NULL AND `view_defaults_json` != \'\'';

        $rows = [];
        try {
            $stmt = $pdo->query($sql);
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[SqlModuleViewDefaultsRepository::fetchTierDefaultsMap] ' . $e->getMessage());
        }

        return $this->indexRowsByModuleKeys($rows, $tier);
    }

    /**
     * Finds the target module row in `{$prefix}core_module_records` matching `$moduleName` and optional `$targetTier`.
     *
     * @return array<string, mixed>|null
     */
    public function findModuleCatalogRow(
        PDO $pdo,
        string $prefix,
        string $moduleName,
        ?AppTier $targetTier = null,
    ): ?array {
        $safePrefix = $this->normalizePrefix($prefix);
        $table = $safePrefix . 'core_module_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['id'], $cols['name'])) {
            return null;
        }
        $cleanMod = strtolower(trim($moduleName));
        $shortMod = str_contains($cleanMod, '.')
            ? substr($cleanMod, (int) strpos($cleanMod, '.') + 1)
            : $cleanMod;
        $scopedKey = $targetTier !== null ? ($targetTier->value . '.' . $shortMod) : $cleanMod;
        $selectCols = ['`id`', '`name`', '`label`', '`default_view`', '`has_cards`'];
        foreach (['tier', 'tier_id', 'system_key', 'cards_config_json', 'view_defaults_json'] as $opt) {
            if (isset($cols[$opt])) {
                $selectCols[] = SqlIdentifierValidator::quote($opt);
            }
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $whereSys = isset($cols['system_key']) ? ' OR `system_key` IN (:k1, :k2)' : '';
        $sql = 'SELECT ' . implode(', ', $selectCols) . " FROM {$quotedTable} "
            . "WHERE (`name` IN (:m1, :m2){$whereSys}) ORDER BY `id` ASC";
        $params = [':m1' => $cleanMod, ':m2' => $shortMod];
        if ($whereSys !== '') {
            $params[':k1'] = $cleanMod;
            $params[':k2'] = $scopedKey;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->pickBestTierRow($rows, $targetTier);
    }

    /**
     * Persists `view_defaults_json` (and optional `cards_config_json` / `default_view`) on `$prefix`.
     *
     * @param array<string, mixed>      $viewDefaults
     * @param array<string, mixed>|null $cardsSync
     */
    public function updateModuleViewDefaults(
        PDO $pdo,
        string $prefix,
        int $moduleId,
        array $viewDefaults,
        ?array $cardsSync = null,
        ?string $defaultViewSync = null,
    ): bool {
        $safePrefix = $this->normalizePrefix($prefix);
        $table = $safePrefix . 'core_module_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if ($moduleId <= 0 || !isset($cols['view_defaults_json'])) {
            return false;
        }
        $sets = ['`view_defaults_json` = :vd'];
        $encoded = $viewDefaults !== []
            ? (string) json_encode($viewDefaults, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        $params = [':vd' => $encoded, ':id' => $moduleId];
        if ($cardsSync !== null && isset($cols['cards_config_json'])) {
            $sets[] = '`cards_config_json` = :cc';
            $params[':cc'] = $cardsSync !== []
                ? (string) json_encode($cardsSync, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null;
            if ($cardsSync !== [] && isset($cols['has_cards'])) {
                $sets[] = '`has_cards` = 1';
            }
        }
        if ($defaultViewSync !== null && $defaultViewSync !== '' && isset($cols['default_view'])) {
            $sets[] = '`default_view` = :dv';
            $params[':dv'] = $defaultViewSync;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $stmt = $pdo->prepare("UPDATE {$quotedTable} SET " . implode(', ', $sets) . ' WHERE `id` = :id');

        return $stmt->execute($params);
    }

    /**
     * Deletes personal user view overrides for `$moduleName` on `$prefix` across requested scopes.
     */
    public function clearUserViewOverrides(
        PDO $pdo,
        string $prefix,
        int $moduleId,
        string $moduleName,
        string $scope = 'all',
        ?string $viewSlug = null,
    ): int {
        $safePrefix = $this->normalizePrefix($prefix);
        $normScope = strtolower(trim($scope));
        $deleted = 0;

        if (in_array($normScope, ['all', 'surface', 'fields', 'relations'], true)) {
            $deleted += $this->deleteRecordViewPreferences($pdo, $safePrefix, $moduleName, $viewSlug);
        }
        if ($moduleId > 0 && in_array($normScope, ['all', 'datagrid', 'cards', 'collection'], true)) {
            $deleted += $this->deleteFilterUserColumnOverrides($pdo, $safePrefix, $moduleId);
        }

        return $deleted;
    }

    private function deleteRecordViewPreferences(
        PDO $pdo,
        string $safePrefix,
        string $moduleName,
        ?string $viewSlug,
    ): int {
        $prefTable = $safePrefix . 'core_user_preference_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $prefTable) === []) {
            return 0;
        }
        $cleanMod = strtolower(trim($moduleName));
        $shortMod = str_contains($cleanMod, '.')
            ? substr($cleanMod, (int) strpos($cleanMod, '.') + 1)
            : $cleanMod;
        $quoted = SqlIdentifierValidator::quote($prefTable);
        $keyPrefix = SqlRecordViewBlockPreferenceRepository::PREF_KEY_PREFIX;
        if ($viewSlug !== null && trim($viewSlug) !== '') {
            $stmt = $pdo->prepare(
                "DELETE FROM {$quoted} WHERE `module_name` IN (:m1, :m2) AND `preference_key` = :pk"
            );
            $stmt->execute([':m1' => $cleanMod, ':m2' => $shortMod, ':pk' => $keyPrefix . trim($viewSlug)]);

            return $stmt->rowCount();
        }
        $escapeSql = SqlParameterSanitizer::likeEscapeClause($pdo);
        $stmt = $pdo->prepare(
            "DELETE FROM {$quoted} WHERE `module_name` IN (:m1, :m2) AND `preference_key` LIKE :pfx{$escapeSql}"
        );
        $escapedPrefix = SqlParameterSanitizer::escapeLikeWildcards($keyPrefix);
        $stmt->execute([':m1' => $cleanMod, ':m2' => $shortMod, ':pfx' => $escapedPrefix . '%']);

        return $stmt->rowCount();
    }

    private function deleteFilterUserColumnOverrides(PDO $pdo, string $safePrefix, int $moduleId): int
    {
        $usrColsTable = $safePrefix . 'core_filter_user_columns';
        $fltTable = $safePrefix . 'core_filter_records';
        if (
            SqlTableSchemaHelper::getTableColumns($pdo, $usrColsTable) === []
            || SqlTableSchemaHelper::getTableColumns($pdo, $fltTable) === []
        ) {
            return 0;
        }
        $qUsr = SqlIdentifierValidator::quote($usrColsTable);
        $qFlt = SqlIdentifierValidator::quote($fltTable);
        $stmt = $pdo->prepare(
            "DELETE FROM {$qUsr} WHERE `filter_id` IN (SELECT `id` FROM {$qFlt} WHERE `module_id` = :mid)"
        );
        $stmt->execute([':mid' => $moduleId]);

        return $stmt->rowCount();
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    private function pickBestTierRow(array $rows, ?AppTier $targetTier): ?array
    {
        if ($rows === [] || $targetTier === null) {
            return $rows[0] ?? null;
        }
        foreach ($rows as $row) {
            $rowTierId = isset($row['tier_id']) && is_numeric($row['tier_id']) ? (int) $row['tier_id'] : 0;
            $rowTier = strtolower(trim((string) ($row['tier'] ?? '')));
            if ($rowTierId === $targetTier->tierId() || $rowTier === $targetTier->value) {
                return $row;
            }
        }

        return $rows[0];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private function indexRowsByModuleKeys(array $rows, AppTier $tier): array
    {
        $indexed = [];
        $tierId = $tier->tierId();
        foreach ($rows as $row) {
            $rawJson = (string) ($row['view_defaults_json'] ?? '');
            $decoded = $rawJson !== '' ? json_decode($rawJson, true) : null;
            if (!is_array($decoded) || $decoded === []) {
                continue;
            }
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            $sysKey = strtolower(trim((string) ($row['system_key'] ?? '')));
            $rowTierId = isset($row['tier_id']) && is_numeric($row['tier_id']) ? (int) $row['tier_id'] : $tierId;
            if ($sysKey !== '') {
                $indexed[$sysKey] = $decoded;
            }
            if ($name !== '' && (!isset($indexed[$name]) || $rowTierId === $tierId)) {
                $indexed[$name] = $decoded;
            }
        }

        return $indexed;
    }

    private function normalizePrefix(string $prefix): string
    {
        $trimmed = strtolower(trim($prefix));
        $candidate = $trimmed !== '' ? rtrim($trimmed, '_') . '_' : AppTier::panel()->prefix();

        return TierRegistry::isValidPrefix($candidate) ? $candidate : AppTier::panel()->prefix();
    }
}
