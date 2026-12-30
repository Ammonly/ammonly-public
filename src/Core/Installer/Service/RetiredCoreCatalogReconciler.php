<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Generic declarative reconciler for retired built-in core modules (`origin = 'core'`) and system picklists.
 */
final readonly class RetiredCoreCatalogReconciler
{
    private const array REVOKE_HOSTS = ['%', 'localhost', '127.0.0.1'];
    private const array MODULE_CHILD_SUFFIXES = [
        'core_section_records', 'core_field_records', 'core_filter_records', 'core_line_item_field_records',
    ];

    private CanonicalCoreCatalogDiscovery $discovery;

    public function __construct(private PDO $pdo, private string $projectRoot)
    {
        $this->discovery = new CanonicalCoreCatalogDiscovery($projectRoot);
    }

    /**
     * @param array<string, bool> $existingTables  Lower-cased live tables map (updated in-place on drops).
     * @param list<string>        $preservedTables Accumulator for non-empty retired physical tables.
     */
    public function reconcileRetiredModules(
        string $prefix, string $driver, array &$existingTables, array &$preservedTables,
    ): int {
        $modTable = $prefix . 'core_module_records';
        $canonicalModules = (!isset($existingTables[$modTable]) || $this->pdo->inTransaction())
            ? [] : $this->discovery->discoverModuleNames();
        if ($canonicalModules === []) {
            return 0;
        }
        $liveModules = $this->fetchLiveModuleRows($modTable);
        $retiredRows = array_values(array_filter(
            $liveModules,
            static fn(array $r): bool => $r['id'] > 0
                && $r['origin'] === 'core'
                && !isset($canonicalModules[$r['name']])
        ));

        return $retiredRows === [] ? 0 : $this->processRetiredModuleRows(
            $prefix, $driver, $retiredRows, $liveModules, $canonicalModules, $existingTables, $preservedTables
        );
    }

    /** @param array<string, bool> $existingTables */
    public function reconcileRetiredSystemPicklists(string $prefix, array $existingTables): int
    {
        $pkTable = $prefix . 'core_picklist_records';
        $canonicalIds = isset($existingTables[$pkTable]) ? $this->discovery->discoverSystemPicklistIds() : [];
        if (count($canonicalIds) < 5) {
            return 0;
        }
        $hasOrigin = SqlTableSchemaHelper::hasColumn($this->pdo, $pkTable, 'origin');
        $liveIds = $this->fetchLiveSystemPicklistIds($pkTable, $hasOrigin);
        $referencedIds = $this->fetchReferencedFieldPicklistIds($prefix, $existingTables);
        $retiredIds = array_values(array_filter(
            $liveIds,
            static fn(int $id): bool => $id > 0 && !isset($canonicalIds[$id]) && !isset($referencedIds[$id])
        ));
        if ($retiredIds === []) {
            return 0;
        }
        $inSql = implode(', ', $retiredIds);
        $repairs = 0;
        if (isset($existingTables[$prefix . 'core_picklist_value_records'])) {
            $qVal = SqlIdentifierValidator::quote($prefix . 'core_picklist_value_records');
            $repairs += $this->execAffected("DELETE FROM {$qVal} WHERE `picklist_id` IN ({$inSql})");
        }
        $qPk = SqlIdentifierValidator::quote($pkTable);
        $originClause = $hasOrigin ? " AND (`origin` = 'core' OR `origin` IS NULL)" : '';

        return $repairs + $this->execAffected(
            "DELETE FROM {$qPk} WHERE `id` IN ({$inSql}) AND `is_system` = 1{$originClause}"
        );
    }

    /**
     * @param list<array{id: int, name: string, table_name: string, origin: string}> $retiredRows
     * @param list<array{id: int, name: string, table_name: string, origin: string}> $liveModules
     * @param array<string, true>                                                    $canonicalModules
     * @param array<string, bool>                                                    $existingTables
     * @param list<string>                                                           $preservedTables
     */
    private function processRetiredModuleRows(
        string $prefix, string $driver, array $retiredRows, array $liveModules,
        array $canonicalModules, array &$existingTables, array &$preservedTables,
    ): int {
        $protected = $this->discovery->collectProtectedPhysicalTables($this->pdo, $liveModules, $canonicalModules);
        $dbName = $driver === 'mysql' ? $this->resolveCurrentMysqlDatabase() : null;
        $tierUsers = $dbName !== null ? $this->resolveTierUsernames() : [];
        $repairs = 0;
        foreach ($retiredRows as $mod) {
            [$ownEmpty, $populated] = $this->inspectRetiredModuleTables(
                $prefix, $mod['table_name'], $existingTables, $protected
            );
            if ($populated !== []) {
                $preservedTables = array_values(array_unique([...$preservedTables, ...$populated]));
                continue;
            }
            $repairs += $this->dropVerifiedEmptyModuleTables($ownEmpty, $dbName, $tierUsers, $existingTables);
            $repairs += $this->deleteRetiredModuleCatalogRows($prefix, $mod['id'], $mod['name'], $existingTables);
        }

        return $repairs;
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function inspectRetiredModuleTables(
        string $prefix, string $rawTable, array $existingTables, array $protectedTables,
    ): array {
        if ($rawTable === '') { return [[], []]; }
        [$ownEmpty, $populated] = [[], []];
        foreach ($this->resolveCandidatePrefixes($prefix, $rawTable) as $candPfx) {
            foreach ($this->findMatchingRetiredTables($candPfx, $rawTable, $existingTables, $protectedTables) as $tbl) {
                if (!$this->isTableVerifiedEmpty($tbl)) {
                    $populated[] = $tbl;
                } elseif ($candPfx === $prefix) {
                    $ownEmpty[] = $tbl;
                }
            }
        }

        return [array_values(array_unique($ownEmpty)), array_values(array_unique($populated))];
    }

    /** @return list<string> */
    private function resolveCandidatePrefixes(string $prefix, string $rawTable): array
    {
        $origPfx = TierRegistry::extractTablePrefix($rawTable, $this->projectRoot);
        $includeOrig = $prefix === AppTier::controlPlane()->prefix() && $origPfx !== null && $origPfx !== $prefix;

        return $includeOrig ? [$prefix, $origPfx] : [$prefix];
    }

    /** @param array<string, bool> $existingTables @param array<string, true> $protectedTables @return list<string> */
    private function findMatchingRetiredTables(
        string $candPfx, string $rawTable, array $existingTables, array $protectedTables,
    ): array {
        $tierTable = strtolower(TierRegistry::replaceTablePrefix($rawTable, $candPfx, $this->projectRoot));
        $stem = (string) preg_replace('/_records$/', '', $tierTable) . '_';
        $matches = [];
        foreach (array_keys($existingTables) as $liveTbl) {
            $isMod = str_starts_with($liveTbl, $candPfx . 'mod_') && !isset($protectedTables[$liveTbl]);
            if ($isMod && ($liveTbl === $tierTable || str_starts_with($liveTbl, $stem))) {
                $matches[] = $liveTbl;
            }
        }

        return $matches;
    }

    /**
     * @param list<string>        $emptyTables
     * @param list<string>        $tierUsers
     * @param array<string, bool> $existingTables
     */
    private function dropVerifiedEmptyModuleTables(
        array $emptyTables, ?string $dbName, array $tierUsers, array &$existingTables,
    ): int {
        [$pending, $dropped] = [$emptyTables, 0];
        while ($pending !== []) {
            [$nextPending, $droppedInPass] = [[], 0];
            foreach ($pending as $tbl) {
                if ($dbName !== null) {
                    $this->revokeTableGrants($dbName, $tbl, $tierUsers);
                }
                if ($this->tryDropTable($tbl)) {
                    unset($existingTables[$tbl]);
                    [$dropped, $droppedInPass] = [$dropped + 1, $droppedInPass + 1];
                } else {
                    $nextPending[] = $tbl;
                }
            }
            if ($droppedInPass === 0) { break; }
            $pending = $nextPending;
        }

        return $dropped;
    }

    private function tryDropTable(string $tbl): bool
    {
        try {
            $this->pdo->exec('DROP TABLE IF EXISTS ' . SqlIdentifierValidator::quote($tbl));
            return true;
        } catch (PDOException $e) {
            error_log('[RetiredCoreCatalogReconciler] Deferred drop for ' . $tbl . ': ' . $e->getMessage());
            return false;
        }
    }

    /** @param list<string> $tierUsers */
    private function revokeTableGrants(string $dbName, string $table, array $tierUsers): void
    {
        [$qDb, $qTbl] = [SqlIdentifierValidator::quote($dbName), SqlIdentifierValidator::quote($table)];
        $privs = TierDatabasePrivilegeProvisioner::CONTROL_PLANE_PRIVILEGES;
        foreach ($tierUsers as $user) {
            foreach (self::REVOKE_HOSTS as $host) {
                try {
                    $this->pdo->exec("REVOKE {$privs} ON {$qDb}.{$qTbl} FROM '{$user}'@'{$host}'");
                } catch (PDOException $e) {
                    if (!str_contains($e->getMessage(), '1141') && !str_contains($e->getMessage(), 'no such grant')) {
                        error_log('[RetiredCoreCatalogReconciler] Grant revoke notice: ' . $e->getMessage());
                    }
                }
            }
        }
    }

    /** @param array<string, bool> $existingTables */
    private function deleteRetiredModuleCatalogRows(
        string $prefix, int $modId, string $modName, array $existingTables,
    ): int {
        $repairs = 0;
        foreach (self::MODULE_CHILD_SUFFIXES as $sfx) {
            if (isset($existingTables[$prefix . $sfx])) {
                $qChild = SqlIdentifierValidator::quote($prefix . $sfx);
                $repairs += $this->execBound(
                    "DELETE FROM {$qChild} WHERE `module_id` = :child_mid",
                    [':child_mid' => $modId]
                );
            }
        }
        $menuTable = $prefix . 'core_menu_records';
        if (isset($existingTables[$menuTable])) {
            $qMenu = SqlIdentifierValidator::quote($menuTable);
            $hasMenuOrigin = SqlTableSchemaHelper::hasColumn($this->pdo, $menuTable, 'origin');
            $menuWhere = $hasMenuOrigin
                ? "(`origin` = 'core' OR `origin` IS NULL) AND `module_name` = :mname"
                : '`module_name` = :mname';
            $repairs += $this->execBound("DELETE FROM {$qMenu} WHERE {$menuWhere}", [':mname' => $modName]);
        }
        $qMod = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $delSql = "DELETE FROM {$qMod} WHERE `id` = :retired_id";

        return $repairs + $this->execBound($delSql, [':retired_id' => $modId]);
    }

    /** @return list<int> */
    private function fetchLiveSystemPicklistIds(string $pkTable, bool $hasOrigin): array
    {
        $qPk = SqlIdentifierValidator::quote($pkTable);
        $originSql = $hasOrigin ? " AND (`origin` = 'core' OR `origin` IS NULL)" : '';
        try {
            $stmt = $this->pdo->query("SELECT `id` FROM {$qPk} WHERE `is_system` = 1{$originSql}");
            return $stmt !== false ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
        } catch (PDOException $e) {
            error_log('[RetiredCoreCatalogReconciler] Picklist lookup skipped: ' . $e->getMessage());
            return [];
        }
    }

    /** @return list<array{id: int, name: string, table_name: string, origin: string}> */
    private function fetchLiveModuleRows(string $modTable): array
    {
        $qMod = SqlIdentifierValidator::quote($modTable);
        $cols = SqlTableSchemaHelper::hasColumn($this->pdo, $modTable, 'origin')
            ? '`id`, `name`, `table_name`, `origin`' : '`id`, `name`, `table_name`';
        try {
            $stmt = $this->pdo->query("SELECT {$cols} FROM {$qMod}");
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[RetiredCoreCatalogReconciler] Module lookup skipped: ' . $e->getMessage());
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $name = strtolower(trim((string) ($r['name'] ?? '')));
            if ($name !== '') {
                $rawOrigin = strtolower(trim((string) ($r['origin'] ?? 'core')));
                $out[] = [
                    'id' => (int) ($r['id'] ?? 0), 'name' => $name,
                    'table_name' => strtolower(trim((string) ($r['table_name'] ?? ''))),
                    'origin' => $rawOrigin !== '' ? $rawOrigin : 'core',
                ];
            }
        }
        return $out;
    }

    /** @param array<string, bool> $existingTables @return array<int, true> */
    private function fetchReferencedFieldPicklistIds(string $prefix, array $existingTables): array
    {
        if (!isset($existingTables[$prefix . 'core_field_records'])) { return []; }
        $qFld = SqlIdentifierValidator::quote($prefix . 'core_field_records');
        try {
            $stmt = $this->pdo->query("SELECT DISTINCT `picklist_id` FROM {$qFld} WHERE `picklist_id` IS NOT NULL");
            $ids = $stmt !== false ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];

            return array_fill_keys(array_filter($ids, static fn(int $id): bool => $id > 0), true);
        } catch (PDOException $e) {
            error_log('[RetiredCoreCatalogReconciler] Field picklist lookup skipped: ' . $e->getMessage());

            return [];
        }
    }

    private function isTableVerifiedEmpty(string $table): bool
    {
        $qTable = SqlIdentifierValidator::quote($table);
        try {
            $stmt = $this->pdo->query("SELECT 1 FROM {$qTable} LIMIT 1");

            return $stmt !== false && $stmt->fetchColumn() === false;
        } catch (PDOException $e) {
            error_log('[RetiredCoreCatalogReconciler] Preserving table ' . $table . ': ' . $e->getMessage());

            return false;
        }
    }

    private function resolveCurrentMysqlDatabase(): ?string
    {
        try {
            $stmt = $this->pdo->query('SELECT DATABASE()');
            $raw = $stmt !== false ? $stmt->fetchColumn() : false;
            $name = is_string($raw) ? trim($raw) : '';

            return $name !== '' && SqlIdentifierValidator::isValid($name) ? $name : null;
        } catch (PDOException $e) {
            error_log('[RetiredCoreCatalogReconciler] Database lookup skipped: ' . $e->getMessage());

            return null;
        }
    }

    /** @return list<string> */
    private function resolveTierUsernames(): array
    {
        $resolver = new TierDatabaseCredentialConfigResolver($this->projectRoot);
        $configs = $resolver->resolveTierConfigs([], $resolver->loadExistingDatabaseConfig());
        $users = [];
        foreach (TierRegistry::names($this->projectRoot) as $tierName) {
            $candidate = 'usr_' . str_replace('-', '_', $tierName);
            if (SqlIdentifierValidator::isValid($candidate)) {
                $users[] = $candidate;
            }
        }
        foreach ($configs as $cfg) {
            if (SqlIdentifierValidator::isValid($cfg['user'])) {
                $users[] = $cfg['user'];
            }
        }

        return array_values(array_unique($users));
    }

    /** @param array<string, int|string> $params */
    private function execBound(string $sql, array $params): int
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (PDOException $e) {
            error_log('[RetiredCoreCatalogReconciler] Bound SQL skipped: ' . $e->getMessage());
            return 0;
        }
    }

    private function execAffected(string $sql): int
    {
        try { return (int) ($this->pdo->exec($sql) ?: 0); } catch (PDOException $e) {
            error_log('[RetiredCoreCatalogReconciler] SQL skipped: ' . $e->getMessage());
            return 0;
        }
    }
}
