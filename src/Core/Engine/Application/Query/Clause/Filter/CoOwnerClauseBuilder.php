<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Sharing\Domain\Model\SharingFieldPolicy;
use App\Core\Sharing\Infrastructure\Repository\SqlSharingFieldPolicyRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Dedicated builder for co-owner table resolution and EXISTS subquery generation.
 */
final class CoOwnerClauseBuilder implements ResettableCacheInterface
{
    private const string TIER_PREFIX_PATTERN = '/^([phcs])_/';

    /** @var array<int, array<string, bool>> */
    private static array $tableExistsCache = [];

    /** @var array<int, array<string, bool>> */
    private static array $ownerTypeColumnCache = [];

    public function __construct(
        private readonly ?PDO $pdo = null,
    ) {
    }

    public static function clearTableCache(): void
    {
        self::$tableExistsCache = [];
        self::$ownerTypeColumnCache = [];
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
        $prefix = preg_match(self::TIER_PREFIX_PATTERN, $module->tableName, $m)
            ? $m[1] . '_'
            : (new TierPrefixResolver())->resolvePrefix($module->name);
        $centralTable = $prefix . 'core_record_co_owners';

        $dedicatedTable = $module->tableName . '_co_owners';
        if ($this->pdo === null || $this->isTablePresent($dedicatedTable)) {
            return $dedicatedTable;
        }

        return $this->resolveFallbackTable($module, $centralTable, $prefix);
    }

    /**
     * Resolves the access user owners relational table name strictly within the module's tier.
     */
    public function resolveUserOwnersTable(ModuleMetadata $module): string
    {
        $prefix = preg_match(self::TIER_PREFIX_PATTERN, $module->tableName, $m)
            ? $m[1] . '_'
            : (new TierPrefixResolver())->resolvePrefix($module->name);

        return $prefix . 'core_access_user_owners';
    }

    public function hasCoOwnersColumn(ModuleMetadata $module): bool
    {
        if ($this->pdo === null) {
            return true;
        }
        if (!SqlIdentifierValidator::isValid($module->tableName)) {
            return false;
        }

        return SqlTableSchemaHelper::hasColumn($this->pdo, $module->tableName, 'co_owners');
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
     * Resolves fallback alternative table name strictly within the active tier when dedicated table is absent.
     */
    private function resolveFallbackTable(ModuleMetadata $module, string $centralTable, string $prefix = ''): string
    {
        $altCandidates = array_values(array_unique(array_filter([
            $prefix . 'mod_' . $module->name . '_records_co_owners',
            $centralTable,
        ])));

        foreach ($altCandidates as $candidate) {
            if ($this->isTablePresent($candidate)) {
                return $candidate;
            }
        }

        return $centralTable;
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

        if ($structIn !== null && $structIn !== '') {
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
     * Resolves the tier-scoped `{prefix}core_record_shared_emails` table name (empty if absent on test DB).
     */
    public function resolveSharedEmailsTable(ModuleMetadata $module): string
    {
        $prefix = preg_match(self::TIER_PREFIX_PATTERN, $module->tableName, $m)
            ? $m[1] . '_'
            : (new TierPrefixResolver())->resolvePrefix($module->name);
        $table = $prefix . 'core_record_shared_emails';
        if ($this->pdo === null) {
            return $table;
        }

        return $this->isTablePresent($table) ? $table : '';
    }

    /**
     * Builds ESR-indexed EXISTS subquery against `{prefix}core_record_shared_emails`.
     */
    public function buildSharedEmailsSubquery(
        string $sharedTable,
        string $parentAlias,
        string $subAlias,
        string $emailPlaceholder,
        string $modPlaceholder
    ): string {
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
        $tierId = match (true) {
            str_starts_with($module->tableName, 'p_') => 1,
            str_starts_with($module->tableName, 'h_') => 2,
            str_starts_with($module->tableName, 'c_') => 3,
            str_starts_with($module->tableName, 's_') => 4,
            default => ($fallbackTierId >= 1 && $fallbackTierId <= 4) ? $fallbackTierId : 1,
        };
        if ($this->pdo === null) {
            return SharingFieldPolicy::allEnabled($tierId, $module->name);
        }
        $repo = new SqlSharingFieldPolicyRepository($this->pdo);

        return $repo->findPolicy($tierId, $module->name)
            ?? SharingFieldPolicy::allEnabled($tierId, $module->name);
    }

    private function isTablePresent(string $tableName): bool
    {
        $pdoKey = $this->pdo !== null ? spl_object_id($this->pdo) : 0;
        if (isset(self::$tableExistsCache[$pdoKey][$tableName])) {
            return self::$tableExistsCache[$pdoKey][$tableName];
        }

        try {
            $stmt = $this->pdo?->query(sprintf('SELECT 1 FROM `%s` LIMIT 0', $tableName));
            $exists = $stmt !== false;
            if ($stmt !== false && $stmt !== null) {
                $stmt->closeCursor();
            }
        } catch (\PDOException) {
            $exists = false;
        }

        if (count(self::$tableExistsCache) >= 16 && !isset(self::$tableExistsCache[$pdoKey])) {
            array_shift(self::$tableExistsCache);
        }
        self::$tableExistsCache[$pdoKey][$tableName] = $exists;
        RuntimeMemoryRegistry::register(self::class);
        return $exists;
    }
}
