<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use Generator;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Infrastructure\Repository\AccessRuleEntityHydrator;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Compiles access rules into materialized ownership lookup tables using bounded streaming chunks,
 * transactional per-module swaps (zero HTTP 403 blackout), and O(1) incremental per-user recompilation.
 */
final readonly class AccessRuleCompiler
{
    private const string SQL_FROM = ' FROM ';
    private const string SQL_INSERT_INTO = 'INSERT INTO ';
    private const int INSERT_CHUNK_SIZE = 64;

    private string $tablePrefix;
    private AccessScopeResolver $scopeResolver;
    private AccessRuleRowBuilder $rowBuilder;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?AccessScopeResolver $scopeResolver = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix: "%s".', $resolved));
        }
        $this->tablePrefix = $tier->prefix();
        $this->scopeResolver = $scopeResolver ?? new AccessScopeResolver($this->pdo);
        $this->rowBuilder = new AccessRuleRowBuilder($this->scopeResolver);
    }

    /** @param list<AccessRule>|null $rules */
    public function recompileModule(string $moduleName, ?array $rules = null, ?callable $rulesResolver = null): void
    {
        $this->recompileModules([$moduleName], $rules !== null ? [$moduleName => $rules] : null, $rulesResolver);
    }

    /**
     * @param list<string>                         $moduleNames
     * @param array<string, list<AccessRule>>|null $rulesByModule
     */
    public function recompileModules(
        array $moduleNames,
        ?array $rulesByModule = null,
        ?callable $rulesResolver = null
    ): void {
        $cleanModules = array_values(array_unique(array_filter(
            $moduleNames,
            static fn(string $m): bool => $m !== ''
        )));
        if ($cleanModules === []) {
            return;
        }
        $tableOwners = $this->resolveTable('core_access_user_owners');
        $modulesByUserTable = $this->groupModulesByUserTable($cleanModules);
        $resolvedRulesMap = $this->resolveRulesMap($cleanModules, $rulesByModule, $rulesResolver);

        try {
            foreach ($modulesByUserTable as $tableUsers => $groupModules) {
                $relStructureTable = $this->resolveStructureRelationTable($tableUsers);
                $this->scopeResolver->loadHierarchy($tableUsers, $relStructureTable);
                $userIds = $this->scopeResolver->getActiveUserIds();
                foreach ($groupModules as $modName) {
                    $modRules = $resolvedRulesMap[$modName] ?? [];
                    $this->replaceModuleOwnersAtomically($tableOwners, $modName, $userIds, $modRules);
                }
            }
        } finally {
            unset($resolvedRulesMap, $modulesByUserTable);
            $this->scopeResolver->clear();
        }
    }

    public function recompileAll(?callable $rulesResolver = null): void
    {
        $modules = $this->fetchActiveModuleNames();
        if ($modules !== []) {
            $this->recompileModules($modules, null, $rulesResolver);
        }
    }

    /** Incrementally recomputes materialized ownership rows solely for the specified user ID. */
    public function recompileUser(int $userId, ?callable $rulesResolver = null): void
    {
        $modules = $userId > 0 ? $this->fetchActiveModuleNames() : [];
        if ($modules === []) {
            return;
        }
        $tableOwners = $this->resolveTable('core_access_user_owners');
        $quotedOwners = SqlIdentifierValidator::quote($tableOwners);
        $modulesByUserTable = $this->groupModulesByUserTable($modules);
        $resolvedRulesMap = $this->resolveRulesMap($modules, null, $rulesResolver);
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();

        try {
            $delStmt = $this->pdo->prepare("DELETE FROM {$quotedOwners} WHERE `user_id` = :uid");
            $delStmt->execute([':uid' => $userId]);
            $delStmt->closeCursor();

            foreach ($modulesByUserTable as $tableUsers => $groupModules) {
                $relStructureTable = $this->resolveStructureRelationTable($tableUsers);
                $this->scopeResolver->loadHierarchy($tableUsers, $relStructureTable);
                if ($this->scopeResolver->hasActiveUser($userId)) {
                    $this->flushOwnerRowStream(
                        $this->streamUserModules($userId, $groupModules, $resolvedRulesMap),
                        $tableOwners
                    );
                }
            }
            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            unset($resolvedRulesMap, $modulesByUserTable, $modules);
            $this->scopeResolver->clear();
        }
    }

    /**
     * @param list<int>        $userIds
     * @param list<AccessRule> $modRules
     */
    private function replaceModuleOwnersAtomically(
        string $tableOwners,
        string $modName,
        array $userIds,
        array $modRules
    ): void {
        $quotedOwners = SqlIdentifierValidator::quote($tableOwners);
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $delStmt = $this->pdo->prepare("DELETE FROM {$quotedOwners} WHERE `module_name` = :mod");
            $delStmt->execute([':mod' => $modName]);
            $delStmt->closeCursor();
            if ($userIds !== []) {
                $this->flushOwnerRowStream(
                    $this->rowBuilder->streamRowsForModule($modName, $userIds, $modRules),
                    $tableOwners
                );
            }
            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param list<string>                    $groupModules
     * @param array<string, list<AccessRule>> $resolvedRulesMap
     * @return Generator<int, array<string, int|string>>
     */
    private function streamUserModules(int $userId, array $groupModules, array $resolvedRulesMap): Generator
    {
        foreach ($groupModules as $modName) {
            yield from $this->rowBuilder->streamRowsForModule($modName, [$userId], $resolvedRulesMap[$modName] ?? []);
        }
    }

    /** @return list<string> */
    private function fetchActiveModuleNames(): array
    {
        $rawTable = $this->resolveTable('core_module_records');
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $activeCol = (!isset($cols['special_access']) && isset($cols['is_active'])) ? 'is_active' : 'special_access';
        $stmt = $this->pdo->query("SELECT `name` FROM {$quotedTable} WHERE `{$activeCol}` = 1");
        if ($stmt === false) {
            return [];
        }

        $modules = [];
        while ($modName = $stmt->fetchColumn()) {
            if (is_string($modName)) {
                $modules[] = $modName;
            }
        }
        $stmt->closeCursor();

        return $modules;
    }

    /** @param list<string> $moduleNames @return array<string, list<string>> */
    private function groupModulesByUserTable(array $moduleNames): array
    {
        $defaultUserTable = $this->resolveAdminUserTable();
        $moduleTables = [];
        try {
            $quotedTable = SqlIdentifierValidator::quote($this->resolveTable('core_module_records'));
            [$inClause, $params] = $this->buildInClause($moduleNames, 'mod_');
            $stmt = $this->pdo->prepare(
                "SELECT `name`, `table_name` FROM {$quotedTable} WHERE `name` IN ({$inClause})"
            );
            $stmt->execute($params);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $moduleTables[(string) $row['name']] = (string) ($row['table_name'] ?? '');
            }
            $stmt->closeCursor();
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
        $grouped = [];
        foreach ($moduleNames as $modName) {
            $modTable = $moduleTables[$modName] ?? '';
            $modPrefix = TierRegistry::extractTablePrefix($modTable);
            $modTier = $modPrefix !== null ? AppTier::tryFromPrefix($modPrefix) : null;
            $usersTable = ($modTier !== null && str_starts_with($modTable, $modTier->prefix()))
                ? $modTier->usersTable()
                : $defaultUserTable;
            $grouped[$usersTable][] = $modName;
        }
        unset($moduleTables);

        return $grouped;
    }

    private function resolveAdminUserTable(): string
    {
        return AppTier::requireFromPrefix($this->tablePrefix)->usersTable();
    }

    private function resolveStructureRelationTable(string $tableUsers): string
    {
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($tableUsers)))
            ?? $this->tablePrefix;

        return $prefix . 'rel_users_structure';
    }

    /**
     * @param list<string>                         $moduleNames
     * @param array<string, list<AccessRule>>|null $rulesByModule
     * @return array<string, list<AccessRule>>
     */
    private function resolveRulesMap(array $moduleNames, ?array $rulesByModule, ?callable $rulesResolver): array
    {
        if ($rulesByModule !== null) {
            return $rulesByModule;
        }
        if ($rulesResolver !== null) {
            $resolved = [];
            foreach ($moduleNames as $modName) {
                /** @var list<AccessRule> $list */
                $list = $rulesResolver($modName);
                $resolved[$modName] = $list;
            }
            return $resolved;
        }

        return $this->loadRulesForModules($moduleNames);
    }

    /** @param list<string> $moduleNames @return array<string, list<AccessRule>> */
    private function loadRulesForModules(array $moduleNames): array
    {
        $quotedRules = SqlIdentifierValidator::quote($this->resolveTable('core_access_rules'));
        [$inClause, $params] = $this->buildInClause($moduleNames, 'rmod_');
        $sql = 'SELECT `id`, `access_id`, `scope_type`, `target_structure_id`, `target_user_id`, '
            . '`module_name`, `rule_type`, `subject_type`, `subject_id`, `target_type`, `target_id`, '
            . '`can_create`, `can_read`, `can_edit`, `can_delete`, `is_deny`, `description`, '
            . '`created_at`, `updated_at`, `created_by`'
            . self::SQL_FROM . $quotedRules . " WHERE `module_name` IN ({$inClause}) ORDER BY `id` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $grouped = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rule = AccessRuleEntityHydrator::hydrate($row);
            $grouped[$rule->moduleName][] = $rule;
        }
        $stmt->closeCursor();

        return $grouped;
    }

    /** @param Generator<int, array<string, int|string>> $stream */
    private function flushOwnerRowStream(Generator $stream, string $tableOwners): void
    {
        $chunk = [];
        $fullStmt = null;
        foreach ($stream as $row) {
            $chunk[] = $row;
            if (count($chunk) >= self::INSERT_CHUNK_SIZE) {
                $fullStmt ??= $this->pdo->prepare($this->buildInsertSql(self::INSERT_CHUNK_SIZE, $tableOwners));
                $this->executeOwnerChunk($fullStmt, $chunk);
                $chunk = [];
            }
        }
        if ($chunk !== []) {
            $tailStmt = $this->pdo->prepare($this->buildInsertSql(count($chunk), $tableOwners));
            $this->executeOwnerChunk($tailStmt, $chunk);
            unset($tailStmt, $chunk);
        }
        unset($fullStmt);
    }

    /** @param list<array<string, int|string>> $chunk */
    private function executeOwnerChunk(PDOStatement $stmt, array $chunk): void
    {
        $params = [];
        $map = [
            ':u' => 'user_id', ':m' => 'module_name', ':ot' => 'owner_type', ':oi' => 'owner_id',
            ':cr' => 'can_read', ':ce' => 'can_edit', ':cd' => 'can_delete', ':dn' => 'is_deny',
        ];
        foreach ($chunk as $idx => $row) {
            foreach ($map as $prefix => $key) {
                $params[$prefix . $idx] = $row[$key];
            }
        }
        $stmt->execute($params);
        $stmt->closeCursor();
    }

    private function buildInsertSql(int $rowCount = 1, string $tableOwners = ''): string
    {
        $target = SqlIdentifierValidator::quote(
            $tableOwners !== '' ? $tableOwners : $this->resolveTable('core_access_user_owners')
        );
        $tuples = [];
        for ($i = 0, $n = max(1, $rowCount); $i < $n; $i++) {
            $tuples[] = "(:u{$i}, :m{$i}, :ot{$i}, :oi{$i}, :cr{$i}, :ce{$i}, :cd{$i}, :dn{$i})";
        }
        $head = self::SQL_INSERT_INTO . $target . ' (`user_id`, `module_name`, `owner_type`, '
            . '`owner_id`, `can_read`, `can_edit`, `can_delete`, `is_deny`) VALUES ' . implode(', ', $tuples) . ' ';

        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $valRef = static fn(string $col): string => $isSqlite ? "excluded.`{$col}`" : "VALUES(`{$col}`)";
        $maxFn = $isSqlite ? 'MAX' : 'GREATEST';
        $denyCond = $valRef('is_deny') . ' = 1 OR `is_deny` = 1';
        $clause = $isSqlite
            ? 'ON CONFLICT(`user_id`, `module_name`, `owner_type`, `owner_id`) DO UPDATE SET '
            : 'ON DUPLICATE KEY UPDATE ';
        $sets = array_map(
            static fn(string $c): string => "`{$c}` = CASE WHEN {$denyCond} THEN 0 "
                . "ELSE {$maxFn}(`{$c}`, " . $valRef($c) . ') END',
            ['can_read', 'can_edit', 'can_delete']
        );
        $sets[] = "`is_deny` = {$maxFn}(`is_deny`, " . $valRef('is_deny') . ')';

        return $head . $clause . implode(', ', $sets);
    }

    /** @param list<string> $values @return array{0: string, 1: array<string, string>} */
    private function buildInClause(array $values, string $prefix): array
    {
        $placeholders = [];
        $params = [];
        foreach (array_values($values) as $idx => $val) {
            $key = ':' . $prefix . $idx;
            $placeholders[] = $key;
            $params[$key] = $val;
        }

        return [implode(', ', $placeholders), $params];
    }

    private function resolveTable(string $suffix): string
    {
        return $this->tablePrefix . $suffix;
    }
}
