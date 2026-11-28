<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use Exception;
use PDO;
use PDOException;

/**
 * Enforces exclusive default flag invariants on CRUD modules declaring
 * `exclusive_default_by_type` (`view_templates`), `exclusive_default_global` (`system_languages`),
 * or `exclusive_storefront_default` (`system_structure`, allowing zero marked rows)
 * using row-level `FOR UPDATE` locking within the active tier's isolated physical table.
 *
 * @package App\Core\Engine\Application\Persistence
 */
final readonly class ExclusiveDefaultRecordSynchronizer
{
    private const string CAP_BY_TYPE = 'exclusive_default_by_type';
    private const string CAP_GLOBAL = 'exclusive_default_global';
    private const string CAP_STOREFRONT = 'exclusive_storefront_default';
    private const string COL_IS_DEFAULT = 'is_default';
    private const string COL_STOREFRONT_DEFAULT = 'is_storefront_default';

    /** @var list<string> Master shell `view_type` values sharing a single exclusive `is_default = 1` per tier. */
    public const array MASTER_SHELL_TYPES = ['tier_shell', 'storefront_theme'];

    /**
     * Checks whether a no-op update payload still requires exclusive-default reconciliation.
     *
     * @param array<string, mixed> $data
     */
    public function requiresNoOpSync(ModuleMetadata $module, array $data): bool
    {
        $isDefaultSet = array_key_exists(self::COL_IS_DEFAULT, $data)
            && ((int) $data[self::COL_IS_DEFAULT]) === 1;
        $isStorefrontSet = $module->hasModuleCapability(self::CAP_STOREFRONT)
            && array_key_exists(self::COL_STOREFRONT_DEFAULT, $data)
            && ((int) $data[self::COL_STOREFRONT_DEFAULT]) === 1;

        return $isDefaultSet || $isStorefrontSet;
    }

    /**
     * Prevents unsetting `is_default = 0` or `is_active = 0` on the sole active default record.
     *
     * Modules with `exclusive_storefront_default` intentionally allow zero marked rows.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function guardUpdatePayload(
        PDO $pdo,
        ModuleMetadata $module,
        int $id,
        array $snapshot,
        array $data,
    ): array {
        $byType = $module->hasModuleCapability(self::CAP_BY_TYPE);
        $global = $module->hasModuleCapability(self::CAP_GLOBAL);
        if ((!$byType && !$global) || ((int) ($snapshot[self::COL_IS_DEFAULT] ?? 0)) !== 1) {
            return $data;
        }
        $unsetsDefault = array_key_exists(self::COL_IS_DEFAULT, $data)
            && ((int) $data[self::COL_IS_DEFAULT]) === 0;
        $deactivates = array_key_exists('is_active', $data) && ((int) $data['is_active']) === 0;
        if (!$unsetsDefault && !$deactivates) {
            return $data;
        }

        $viewType = trim((string) ($data['view_type'] ?? ($snapshot['view_type'] ?? '')));
        $otherCount = 0;
        $this->runInTransaction(
            $pdo,
            function () use ($pdo, $module, $id, $byType, $viewType, &$otherCount): void {
                $otherCount = $this->countOtherDefaults($pdo, $module, $id, $byType ? $viewType : null);
            }
        );
        if ($otherCount === 0) {
            if ($unsetsDefault) {
                $data[self::COL_IS_DEFAULT] = 1;
            }
            if ($deactivates) {
                $data['is_active'] = 1;
            }
        }

        return $data;
    }

    /**
     * Clears competing exclusive-default records atomically after INSERT/UPDATE.
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    public function synchronizeAfterPersist(
        PDO $pdo,
        ModuleMetadata $module,
        int $recordId,
        array $data,
        ?array $snapshot = null,
    ): void {
        if ($recordId <= 0 || $module->tableName === '') {
            return;
        }
        if ($module->hasModuleCapability(self::CAP_STOREFRONT)) {
            $this->synchronizeStorefrontDefault($pdo, $module, $recordId, $data);
            return;
        }
        if ($module->hasModuleCapability(self::CAP_GLOBAL)) {
            $this->synchronizeGlobalDefault($pdo, $module, $recordId, $data);
            return;
        }
        if ($module->hasModuleCapability(self::CAP_BY_TYPE)) {
            $this->synchronizeTypedDefault($pdo, $module, $recordId, $data, $snapshot);
        }
    }

    /**
     * Promotes a replacement default atomically when archiving, blocking, or deleting the active default record.
     *
     * @param array<string, mixed> $snapshot
     */
    public function synchronizeLifecycleChange(
        PDO $pdo,
        ModuleMetadata $module,
        array $snapshot,
        ?int $newStatus = null,
    ): void {
        $byType = $module->hasModuleCapability(self::CAP_BY_TYPE);
        $global = $module->hasModuleCapability(self::CAP_GLOBAL);
        if ((!$byType && !$global) || $module->tableName === '') {
            return;
        }
        if ($byType) {
            ViewTemplateResolverService::resetMemoryState();
        }
        if (((int) ($snapshot[self::COL_IS_DEFAULT] ?? 0)) === 1 && ($newStatus === null || $newStatus !== 1)) {
            $viewType = $byType ? trim((string) ($snapshot['view_type'] ?? '')) : null;
            $this->promoteReplacementDefault($pdo, $module->tableName, $module->primaryKey, $viewType);
        }
    }

    /** @param array<string, mixed> $data */
    private function synchronizeStorefrontDefault(
        PDO $pdo,
        ModuleMetadata $module,
        int $recordId,
        array $data,
    ): void {
        if (
            !array_key_exists(self::COL_STOREFRONT_DEFAULT, $data)
            || ((int) $data[self::COL_STOREFRONT_DEFAULT]) !== 1
        ) {
            return;
        }
        $this->runInTransaction(
            $pdo,
            fn() => $this->clearOtherFlagValues(
                $pdo,
                $module->tableName,
                $module->primaryKey,
                $recordId,
                self::COL_STOREFRONT_DEFAULT,
                null
            )
        );
    }

    /** @param array<string, mixed> $data */
    private function synchronizeGlobalDefault(
        PDO $pdo,
        ModuleMetadata $module,
        int $recordId,
        array $data,
    ): void {
        if (!array_key_exists(self::COL_IS_DEFAULT, $data) || ((int) $data[self::COL_IS_DEFAULT]) !== 1) {
            return;
        }
        $this->runInTransaction(
            $pdo,
            fn() => $this->clearOtherFlagValues(
                $pdo,
                $module->tableName,
                $module->primaryKey,
                $recordId,
                self::COL_IS_DEFAULT,
                null
            )
        );
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    private function synchronizeTypedDefault(
        PDO $pdo,
        ModuleMetadata $module,
        int $recordId,
        array $data,
        ?array $snapshot,
    ): void {
        ViewTemplateResolverService::resetMemoryState();
        $isDefault = array_key_exists(self::COL_IS_DEFAULT, $data)
            ? (int) $data[self::COL_IS_DEFAULT]
            : (int) ($snapshot[self::COL_IS_DEFAULT] ?? 0);
        $viewType = trim((string) ($data['view_type'] ?? ($snapshot['view_type'] ?? '')));
        if ($isDefault === 1 && $viewType !== '') {
            $this->runInTransaction(
                $pdo,
                fn() => $this->clearOtherFlagValues(
                    $pdo,
                    $module->tableName,
                    $module->primaryKey,
                    $recordId,
                    self::COL_IS_DEFAULT,
                    $viewType
                )
            );
        }
    }

    private function countOtherDefaults(PDO $pdo, ModuleMetadata $module, int $id, ?string $viewType): int
    {
        if ($viewType !== null && $viewType === '') {
            return 1;
        }
        $table = SqlIdentifierValidator::quote($module->tableName);
        $pk = SqlIdentifierValidator::quote($module->primaryKey);
        $activeClause = $this->buildActiveFilterClause($pdo, $module->tableName);
        $lock = $this->resolveForUpdateSuffix($pdo);
        [$typeCondition, $typeParams] = $this->buildViewTypeCondition($viewType);
        $sql = $typeCondition !== ''
            ? "SELECT COUNT(*) FROM {$table} WHERE {$typeCondition} "
                . "AND `is_default` = 1{$activeClause} AND {$pk} != :id{$lock}"
            : "SELECT COUNT(*) FROM {$table} WHERE `is_default` = 1{$activeClause} AND {$pk} != :id{$lock}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($typeParams + [':id' => $id]);

        return (int) $stmt->fetchColumn();
    }

    private function buildActiveFilterClause(PDO $pdo, string $rawTable): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $rawTable);
        $parts = [];
        if (isset($cols['is_active'])) {
            $parts[] = ' AND `is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $parts[] = ' AND `special_access` = 1';
        }

        return implode('', $parts);
    }

    private function clearOtherFlagValues(
        PDO $pdo,
        string $rawTable,
        string $rawPk,
        int $keepId,
        string $rawFlagColumn,
        ?string $viewType,
    ): void {
        $table = SqlIdentifierValidator::quote($rawTable);
        $pk = SqlIdentifierValidator::quote($rawPk);
        $flagCol = SqlIdentifierValidator::quote($rawFlagColumn);
        $lock = $this->resolveForUpdateSuffix($pdo);
        [$typeCondition, $typeParams] = $this->buildViewTypeCondition($viewType);
        if ($lock !== '') {
            $lockSql = $typeCondition !== ''
                ? "SELECT {$pk} FROM {$table} WHERE {$typeCondition}{$lock}"
                : "SELECT {$pk} FROM {$table}{$lock}";
            $pdo->prepare($lockSql)->execute($typeParams);
        }
        $sql = $typeCondition !== ''
            ? "UPDATE {$table} SET {$flagCol} = 0 WHERE {$typeCondition} AND {$pk} != :id AND {$flagCol} != 0"
            : "UPDATE {$table} SET {$flagCol} = 0 WHERE {$pk} != :id AND {$flagCol} != 0";
        $pdo->prepare($sql)->execute($typeParams + [':id' => $keepId]);
    }

    private function promoteReplacementDefault(PDO $pdo, string $rawTable, string $rawPk, ?string $viewType): void
    {
        if ($viewType !== null && $viewType === '') {
            return;
        }
        $table = SqlIdentifierValidator::quote($rawTable);
        $pk = SqlIdentifierValidator::quote($rawPk);
        $activeClause = $this->buildActiveFilterClause($pdo, $rawTable);
        [$typeCondition, $params] = $this->buildViewTypeCondition($viewType);
        $where = $typeCondition !== '' ? 'WHERE ' . $typeCondition : 'WHERE 1 = 1';
        $lock = $this->resolveForUpdateSuffix($pdo);

        try {
            $this->runInTransaction($pdo, function () use ($pdo, $table, $pk, $where, $activeClause, $params, $lock) {
                $stmt = $pdo->prepare(
                    "SELECT {$pk} AS `cid`, `is_default` FROM {$table} {$where}{$activeClause} "
                    . "ORDER BY `is_default` DESC, {$pk} ASC LIMIT 1{$lock}"
                );
                $stmt->execute($params);
                /** @var array<string, mixed>|false $candidate */
                $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
                $stmt->closeCursor();
                if (!is_array($candidate) || (int) ($candidate['is_default'] ?? 0) === 1) {
                    return;
                }
                $nextId = (int) ($candidate['cid'] ?? 0);
                if ($nextId > 0) {
                    $pdo->prepare("UPDATE {$table} SET `is_default` = 1 WHERE {$pk} = :id")
                        ->execute([':id' => $nextId]);
                }
            });
        } catch (PDOException $e) {
            error_log('[ExclusiveDefaultRecordSynchronizer] promote error: ' . $e->getMessage());
        }
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private function buildViewTypeCondition(?string $viewType): array
    {
        if ($viewType === null) {
            return ['', []];
        }
        if (in_array($viewType, self::MASTER_SHELL_TYPES, true)) {
            return ["`view_type` IN ('tier_shell', 'storefront_theme')", []];
        }

        return ['`view_type` = :vt', [':vt' => $viewType]];
    }

    /**
     * @param callable(): void $callback
     */
    private function runInTransaction(PDO $pdo, callable $callback): void
    {
        $started = !$pdo->inTransaction() && $pdo->beginTransaction();
        try {
            $callback();
            if ($started && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (Exception $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function resolveForUpdateSuffix(PDO $pdo): string
    {
        try {
            return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        } catch (PDOException) {
            return '';
        }
    }
}
