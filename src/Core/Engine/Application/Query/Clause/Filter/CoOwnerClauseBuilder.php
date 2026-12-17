<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableResolver;
use App\Core\Engine\Infrastructure\Repository\RecordCompanionTableResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Sharing\Domain\Model\SharingFieldPolicy;
use App\Core\Sharing\Infrastructure\Repository\SqlSharingFieldPolicyRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Dedicated builder for co-owner table resolution and EXISTS subquery generation.
 */
final class CoOwnerClauseBuilder implements ResettableCacheInterface
{
    /** @var array<int, array<string, bool>> */
    private static array $ownerTypeColumnCache = [];

    /** @var array<int, array<string, bool>> */
    private static array $probeRowExistsCache = [];

    public function __construct(
        private readonly ?PDO $pdo = null,
    ) {
    }

    public function getPdo(): ?PDO
    {
        return $this->pdo;
    }

    public function hasModuleColumn(ModuleMetadata $module, string $column): bool
    {
        if ($this->pdo === null || $module->tableName === '' || !SqlIdentifierValidator::isValid($module->tableName)) {
            return true;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $module->tableName);

        return $cols === [] || isset($cols[$column]);
    }

    public static function clearTableCache(): void
    {
        CoOwnerTableResolver::clearTableCache();
        self::$ownerTypeColumnCache = [];
        self::$probeRowExistsCache = [];
    }

    /** @param list<int|string> $bindings */
    public function hasMatchingRowsOnMysql(string $table, string $whereSql, array $bindings = []): bool
    {
        if ($this->pdo === null || $this->isSqliteDriver() || !SqlIdentifierValidator::isValid($table)) {
            return true;
        }
        $pdoKey = spl_object_id($this->pdo);
        $cacheKey = $table . '|' . $whereSql . '|' . implode(',', array_map('strval', $bindings));
        if (isset(self::$probeRowExistsCache[$pdoKey][$cacheKey])) {
            return self::$probeRowExistsCache[$pdoKey][$cacheKey];
        }
        if (count(self::$probeRowExistsCache[$pdoKey] ?? []) >= 128) {
            self::$probeRowExistsCache[$pdoKey] = [];
        }
        $exists = $this->runExistsProbe($this->pdo, $table, $whereSql, $bindings);
        if ($exists !== null) {
            self::$probeRowExistsCache[$pdoKey][$cacheKey] = $exists;
            RuntimeMemoryRegistry::register(self::class);
        }

        // The probe only lets callers skip a clause. On error keep every clause (deny rules included), uncached.
        return $exists ?? true;
    }

    /**
     * @param list<int|string> $bindings
     * @return bool|null Null when the probe query failed.
     */
    private function runExistsProbe(PDO $pdo, string $table, string $whereSql, array $bindings): ?bool
    {
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE {$whereSql} LIMIT 1");
            if ($stmt === false || !$stmt->execute($bindings)) {
                return false;
            }
            $exists = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            return $exists;
        } catch (\PDOException $e) {
            error_log('[CoOwnerClauseBuilder::runExistsProbe] ' . $e->getMessage());

            return null;
        }
    }

    public static function resetMemoryState(): void
    {
        self::clearTableCache();
    }

    /**
     * Resolves the target co-owners relational table name for a module.
     *
     * @param ModuleMetadata $module Module metadata.
     * @return string
     */
    public function resolveTable(ModuleMetadata $module): string
    {
        if ($this->pdo === null) {
            return $module->tableName . '_co_owners';
        }
        $prefix = TierRegistry::extractTablePrefix($module->tableName)
            ?? (new TierPrefixResolver())->resolvePrefix($module->name);
        $target = (new CoOwnerTableResolver($this->pdo, $prefix, $module->tableName))
            ->resolveTarget($module->name, $prefix, $module->tableName);

        return $target['table'] ?? ($prefix . 'core_record_co_owners');
    }

    /**
     * Resolves the access user owners relational table name strictly within the module's tier.
     */
    public function resolveUserOwnersTable(ModuleMetadata $module): string
    {
        $prefix = TierRegistry::extractTablePrefix($module->tableName)
            ?? (new TierPrefixResolver())->resolvePrefix($module->name);

        return $prefix . 'core_access_user_owners';
    }

    public function isSqliteDriver(): bool
    {
        return $this->pdo !== null && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    /**
     * Checks whether the module's primary records table physically has an `owner_type` discriminator column.
     */
    public function hasOwnerTypeColumn(ModuleMetadata $module): bool
    {
        $tableName = $module->tableName;
        if ($this->pdo === null) {
            return $module->isStructureModule() || $module->isAccessModule();
        }
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        $pdoKey = spl_object_id($this->pdo);
        if (!isset(self::$ownerTypeColumnCache[$pdoKey][$tableName])) {
            if (count(self::$ownerTypeColumnCache) >= 16 && !isset(self::$ownerTypeColumnCache[$pdoKey])) {
                array_shift(self::$ownerTypeColumnCache);
            }
            self::$ownerTypeColumnCache[$pdoKey][$tableName] = $this->probeOwnerTypeColumn($tableName);
            RuntimeMemoryRegistry::register(self::class);
        }

        return self::$ownerTypeColumnCache[$pdoKey][$tableName];
    }

    private function probeOwnerTypeColumn(string $tableName): bool
    {
        $hasColumn = false;
        try {
            $stmt = $this->pdo?->query(sprintf('SELECT `owner_type` FROM `%s` LIMIT 0', $tableName));
            if ($stmt !== false && $stmt !== null) {
                $stmt->closeCursor();
                $hasColumn = true;
            }
        } catch (\PDOException) {
            $hasColumn = false;
        }

        return $hasColumn;
    }

    /**
     * Builds EXISTS subquery for co-ownership checks.
     *
     * @param string      $coTable           Co-owners table name.
     * @param string      $parentAlias       Parent table alias.
     * @param string      $subAlias          Subquery table alias.
     * @param string      $userIdPlaceholder Bound parameter for actor user ID.
     * @param string|null $modPlaceholder    Bound parameter for module name (central table only).
     * @param string|null $structIn          Comma-separated list of structure ID placeholders.
     * @return string Subquery SQL expression.
     */
    public function buildSubquery(
        string $coTable,
        string $parentAlias,
        string $subAlias,
        string $userIdPlaceholder,
        ?string $modPlaceholder = null,
        ?string $structIn = null,
    ): string {
        $modCondition = $modPlaceholder !== null ? "`{$subAlias}`.`module_name` = {$modPlaceholder} AND " : '';
        $recCondition = "`{$subAlias}`.`record_id` = `{$parentAlias}`.`id`";
        $hasOwnerType = $this->hasCoTableColumn($coTable, 'owner_type');
        $hasStructureId = $this->hasCoTableColumn($coTable, 'structure_id');

        if (!$hasOwnerType) {
            return sprintf(
                'EXISTS (SELECT 1 FROM `%s` AS `%s` WHERE %s%s AND `%s`.`user_id` = %s)',
                $coTable,
                $subAlias,
                $modCondition,
                $recCondition,
                $subAlias,
                $userIdPlaceholder
            );
        }

        if ($structIn !== null && $structIn !== '' && $hasStructureId) {
            return sprintf(
                'EXISTS (SELECT 1 FROM `%s` AS `%s` WHERE %s%s AND ('
                . "(`%s`.`owner_type` = 'user' AND `%s`.`user_id` = %s) "
                . "OR (`%s`.`owner_type` = 'structure' AND `%s`.`structure_id` IN (%s))))",
                $coTable,
                $subAlias,
                $modCondition,
                $recCondition,
                $subAlias,
                $subAlias,
                $userIdPlaceholder,
                $subAlias,
                $subAlias,
                $structIn
            );
        }

        return sprintf(
            'EXISTS (SELECT 1 FROM `%s` AS `%s` WHERE %s%s AND '
            . "(`%s`.`owner_type` = 'user' OR `%s`.`owner_type` IS NULL) "
            . 'AND `%s`.`user_id` = %s)',
            $coTable,
            $subAlias,
            $modCondition,
            $recCondition,
            $subAlias,
            $subAlias,
            $subAlias,
            $userIdPlaceholder
        );
    }

    /**
     * Co-owner predicate for callers that cannot run the full security filter. Reads the co-owner table, never
     * the JSON column; returns null when the module has no co-owner table (then nobody is a co-owner).
     *
     * @param array<string, mixed> $params
     */
    public function buildTablePredicate(
        ModuleMetadata $module,
        string $parentAlias,
        string $paramKey,
        int $userId,
        array &$params,
    ): ?string {
        $coTable = $this->resolveTable($module);
        if (
            $this->pdo === null
            || !SqlIdentifierValidator::isValid($coTable)
            || !SqlTableSchemaHelper::tableExists($this->pdo, $coTable)
        ) {
            return null;
        }
        $modPlaceholder = null;
        if (str_ends_with($coTable, 'core_record_co_owners')) {
            $modPlaceholder = ':' . $paramKey . '_mod';
            $params[$modPlaceholder] = $module->name;
        }
        $userPlaceholder = ':' . $paramKey . '_uid';
        $params[$userPlaceholder] = $userId;

        return $this->buildSubquery($coTable, $parentAlias, '_co_' . $paramKey, $userPlaceholder, $modPlaceholder);
    }

    /**
     * Resolves the dedicated `{records_table}_shared` table (or legacy fallback in minimal test DBs).
     */
    public function resolveSharedEmailsTable(ModuleMetadata $module): string
    {
        $prefix = TierRegistry::extractTablePrefix($module->tableName)
            ?? (new TierPrefixResolver())->resolvePrefix($module->name);
        if ($this->pdo === null) {
            return $module->tableName !== ''
                ? ($module->tableName . '_shared')
                : ($prefix . 'core_record_shared_emails');
        }
        $target = RecordCompanionTableResolver::resolveSharedEmailsTarget(
            $this->pdo,
            $prefix,
            $module->name,
            $module->tableName,
            false
        );

        return $target['table'] ?? '';
    }

    /**
     * Builds ESR-indexed EXISTS subquery against dedicated `{table}_shared` or legacy shared-emails table.
     */
    public function buildSharedEmailsSubquery(
        string $sharedTable,
        string $parentAlias,
        string $subAlias,
        string $emailPlaceholder,
        ?string $modPlaceholder = null
    ): string {
        if ($modPlaceholder === null || str_ends_with($sharedTable, '_shared')) {
            return sprintf(
                'EXISTS (SELECT 1 FROM `%s` AS `%s` WHERE `%s`.`email` = %s AND `%s`.`record_id` = `%s`.`id`)',
                $sharedTable,
                $subAlias,
                $subAlias,
                $emailPlaceholder,
                $subAlias,
                $parentAlias
            );
        }

        return sprintf(
            'EXISTS (SELECT 1 FROM `%s` AS `%s` WHERE `%s`.`email` = %s '
            . 'AND `%s`.`module_name` = %s AND `%s`.`record_id` = `%s`.`id`)',
            $sharedTable,
            $subAlias,
            $subAlias,
            $emailPlaceholder,
            $subAlias,
            $modPlaceholder,
            $subAlias,
            $parentAlias
        );
    }

    /**
     * Resolves effective per-tier sharing field policy (`owner`, `co_owners`, `shared_with`) for `$module`.
     */
    public function resolveSharingPolicy(ModuleMetadata $module, int $fallbackTierId = 1): SharingFieldPolicy
    {
        $prefix = TierRegistry::extractTablePrefix($module->tableName);
        $tableTier = $prefix !== null ? AppTier::tryFromPrefix($prefix) : null;
        $tierId = $tableTier?->tierId() ?? (AppTier::tryFromTierId($fallbackTierId)?->tierId() ?? 1);
        if ($this->pdo === null) {
            return SharingFieldPolicy::allEnabled($tierId, $module->name);
        }
        $repo = new SqlSharingFieldPolicyRepository($this->pdo);

        return $repo->findPolicy($tierId, $module->name)
            ?? SharingFieldPolicy::allEnabled($tierId, $module->name);
    }

    private function hasCoTableColumn(string $coTable, string $column): bool
    {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($coTable)) {
            return true;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $coTable);

        return $cols === [] || isset($cols[$column]);
    }
}
