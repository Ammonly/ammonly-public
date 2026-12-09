<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\ModuleAccessLevel;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * SQL persistence repository for module access levels (core_access_modules).
 *
 * Strictly scopes reads and writes by validated tier prefix, `tier_id`, and `access_id`.
 *
 * @package App\Core\Access\Infrastructure\Repository
 */
final readonly class SqlModuleAccessLevelRepository
{
    private const string SQL_SELECT = 'SELECT ';
    private const string SQL_FROM = ' FROM ';
    private const string SQL_INSERT_INTO = 'INSERT INTO ';
    private const string SQL_COLS = ' (`access_id`, `tier_id`, `module_name`, `access_level`, `updated_by`) ';

    private string $tablePrefix;
    private string $tableQuoted;
    private int $tierId;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix: "%s".', $resolved));
        }
        $this->tablePrefix = $tier->prefix();
        $this->tierId = $tier->tierId();
        $this->tableQuoted = SqlIdentifierValidator::quote($tier->prefix() . 'core_access_modules');
    }

    /**
     * Retrieves current access level configured for given module within active tier and access definition.
     */
    public function getModuleLevel(string $moduleName, ?int $accessId = null): ModuleAccessLevel
    {
        $effectiveAccessId = $this->resolveEffectiveAccessId($accessId);
        if ($effectiveAccessId <= 0) {
            return ModuleAccessLevel::PRIVATE;
        }
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT . '`access_level`' . self::SQL_FROM . $this->tableQuoted
            . ' WHERE `tier_id` = :tid AND `access_id` = :aid AND `module_name` = :mod LIMIT 1'
        );
        $stmt->execute([
            ':tid' => $this->tierId,
            ':aid' => $effectiveAccessId,
            ':mod' => $moduleName,
        ]);
        $val = $stmt->fetchColumn();

        if (!is_string($val)) {
            return ModuleAccessLevel::PRIVATE;
        }

        return ModuleAccessLevel::tryFrom($val) ?? ModuleAccessLevel::PRIVATE;
    }

    /**
     * Retrieves map of access levels for all registered modules in active tier and access definition.
     *
     * @return array<string, ModuleAccessLevel>
     */
    public function getAllModuleLevels(?int $accessId = null): array
    {
        $effectiveAccessId = $this->resolveEffectiveAccessId($accessId);
        if ($effectiveAccessId <= 0) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT . '`module_name`, `access_level`' . self::SQL_FROM . $this->tableQuoted
            . ' WHERE `tier_id` = :tid AND `access_id` = :aid'
        );
        $stmt->execute([
            ':tid' => $this->tierId,
            ':aid' => $effectiveAccessId,
        ]);
        $levels = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $name = (string) $row['module_name'];
            $val = (string) $row['access_level'];
            $levels[$name] = ModuleAccessLevel::tryFrom($val) ?? ModuleAccessLevel::PRIVATE;
        }

        return $levels;
    }

    /**
     * Persists or updates module access level scoped to the active tier and access definition.
     */
    public function setModuleLevel(
        string $moduleName,
        ModuleAccessLevel $level,
        ?int $updatedBy = null,
        ?int $accessId = null
    ): void {
        $effectiveAccessId = $this->resolveEffectiveAccessId($accessId);
        if ($moduleName === '' || $effectiveAccessId <= 0) {
            return;
        }
        $this->setModuleLevelsBatch([$moduleName], $level, $updatedBy, $effectiveAccessId);
    }

    /**
     * Persists or updates module access levels for multiple modules in a single multi-row statement.
     *
     * @param list<string> $moduleNames
     */
    public function setModuleLevelsBatch(
        array $moduleNames,
        ModuleAccessLevel $level,
        ?int $updatedBy = null,
        ?int $accessId = null
    ): void {
        $effectiveAccessId = $this->resolveEffectiveAccessId($accessId);
        if ($effectiveAccessId <= 0) {
            return;
        }
        $clean = array_values(array_unique(array_filter(
            $moduleNames,
            static fn(string $m): bool => $m !== ''
        )));
        if ($clean === []) {
            return;
        }

        $tuples = [];
        $params = [];
        foreach ($clean as $idx => $mod) {
            $tuples[] = "(:a{$idx}, :t{$idx}, :m{$idx}, :l{$idx}, :b{$idx})";
            $params[':a' . $idx] = $effectiveAccessId;
            $params[':t' . $idx] = $this->tierId;
            $params[':m' . $idx] = $mod;
            $params[':l' . $idx] = $level->value;
            $params[':b' . $idx] = $updatedBy;
        }

        $sql = $this->buildUpsertSql(implode(', ', $tuples));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function resolveEffectiveAccessId(?int $accessId): int
    {
        if ($accessId !== null) {
            return $accessId;
        }
        $accessTable = $this->tablePrefix . 'mod_access_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $accessTable);
        if (!isset($cols['is_default'])) {
            return 1;
        }
        $resolved = 0;
        try {
            $quoted = SqlIdentifierValidator::quote($accessTable);
            $conds = ['`is_default` = 1'];
            if (isset($cols['special_access'])) {
                $conds[] = '`special_access` = 1';
            }
            if (isset($cols['status'])) {
                $conds[] = "`status` = 'active'";
            }
            $stmt = $this->pdo->query(
                self::SQL_SELECT . '`id`' . self::SQL_FROM . $quoted
                . ' WHERE ' . implode(' AND ', $conds) . ' ORDER BY `id` ASC LIMIT 1'
            );
            $id = $stmt !== false ? $stmt->fetchColumn() : false;
            if ($stmt !== false) {
                $stmt->closeCursor();
            }
            $resolved = ($id !== false && (int) $id > 0) ? (int) $id : 0;
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return $resolved;
    }

    private function buildUpsertSql(string $valuesSql): string
    {
        $head = self::SQL_INSERT_INTO . $this->tableQuoted . self::SQL_COLS . 'VALUES ' . $valuesSql . ' ';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return $head
                . 'ON CONFLICT(`access_id`, `tier_id`, `module_name`) DO UPDATE SET '
                . '`access_level` = excluded.`access_level`, `updated_by` = excluded.`updated_by`';
        }

        return $head
            . 'ON DUPLICATE KEY UPDATE `access_level` = VALUES(`access_level`), '
            . '`updated_by` = VALUES(`updated_by`)';
    }
}
