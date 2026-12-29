<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Repository\CompanyScopedRepositoryTrait;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;

/**
 * Base abstract SQL PDO repository offering multi-tenant routing, prefix handling, and reusable CRUD primitives.
 */
abstract readonly class AbstractSqlRepository
{
    use CompanyScopedRepositoryTrait {
        getPdo as protected;
    }

    private const int DEFAULT_LIMIT = 1000;
    private const int MAX_LIMIT = 5000;

    protected string $tablePrefix;

    /**
     * AbstractSqlRepository constructor.
     *
     * @param PDO $pdo Active PDO connection.
     * @param string|null $tablePrefix Optional explicit table prefix (e.g. 't1_', 't2_', 't3_').
     * @param InstanceContextManagerInterface|null $instanceManager Multi-instance context coordinator.
     * @param PDO|null $userPdo Dedicated tenant user database connection.
     */
    public function __construct(
        protected PDO $pdo,
        ?string $tablePrefix = null,
        protected ?InstanceContextManagerInterface $instanceManager = null,
        protected ?PDO $userPdo = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Returns the base table name without tier prefix (e.g. 'mod_discounts_records').
     */
    abstract protected function getBaseTableName(): string;

    /**
     * Returns explicit, whitelisted column names for SELECT statements.
     */
    abstract protected function getSelectFields(): string;

    /**
     * Returns fully resolved table name with active tier prefix.
     */
    public function getFullTableName(): string
    {
        return $this->tablePrefix . $this->getBaseTableName();
    }

    /**
     * Returns active tier table prefix.
     */
    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /**
     * Fetches single active database row by numeric identifier.
     *
     * @param int $id Primary record ID.
     * @return array<string, mixed>|null Associative row data or null if not found.
     */
    protected function findRowById(int $id): ?array
    {
        $table = $this->getQuotedTableName();
        $fields = $this->getSelectFields();
        $sql = "SELECT {$fields} FROM {$table} WHERE `id` = :id AND `special_access` = :sa LIMIT 1";

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':sa', SpecialAccess::AVAILABLE, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Fetches single active database row by unique business code.
     *
     * @param string $codeColumn Column name storing business code.
     * @param string $code Target code value.
     * @return array<string, mixed>|null Associative row data or null if not found.
     */
    protected function findRowByCode(string $codeColumn, string $code): ?array
    {
        $table = $this->getQuotedTableName();
        $fields = $this->getSelectFields();
        $safeCodeCol = SqlIdentifierValidator::quote($codeColumn);
        $sql = "SELECT {$fields} FROM {$table} WHERE {$safeCodeCol} = :code AND `special_access` = :sa LIMIT 1";

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':code', $code, PDO::PARAM_STR);
        $stmt->bindValue(':sa', SpecialAccess::AVAILABLE, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Fetches default active record marked with is_default = 1.
     *
     * @return array<string, mixed>|null Associative row data or null if none defined.
     */
    protected function findDefaultRow(): ?array
    {
        $table = $this->getQuotedTableName();
        $fields = $this->getSelectFields();
        $sql = "SELECT {$fields} FROM {$table} "
            . 'WHERE `is_default` = 1 AND `special_access` = :sa '
            . 'ORDER BY `id` ASC LIMIT 1';

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':sa', SpecialAccess::AVAILABLE, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Fetches bounded active records matching optional filters and security scope.
     *
     * @param array<string, mixed>             $filters         Optional equality filters (`is_default`, `owner`).
     * @param string                           $orderBy         Comma-separated `column [ASC|DESC]` specification.
     * @param int                              $limit           Bounded row limit (1..5000).
     * @param int                              $offset          Non-negative pagination offset.
     * @param ModuleMetadata|null              $module          Optional module metadata for CBAC row scoping.
     * @param PermissionContext|null           $context         Optional actor permission context.
     * @param SecurityFilterClauseBuilder|null $securityBuilder Optional security filter clause builder.
     * @return list<array<string, mixed>> List of associative row dictionaries.
     */
    protected function findAllRows(
        array $filters = [],
        string $orderBy = 'id ASC',
        int $limit = self::DEFAULT_LIMIT,
        int $offset = 0,
        ?ModuleMetadata $module = null,
        ?PermissionContext $context = null,
        ?SecurityFilterClauseBuilder $securityBuilder = null
    ): array {
        $table = $this->getQuotedTableName();
        $fields = $this->getSelectFields();
        $aliasPrefix = $module !== null ? SqlIdentifierValidator::quote($module->tableAlias) . '.' : '';
        $fromClause = $module !== null ? $table . ' AS ' . SqlIdentifierValidator::quote($module->tableAlias) : $table;
        $where = [$aliasPrefix . '`special_access` = :sa'];
        $params = [':sa' => SpecialAccess::AVAILABLE];

        $this->appendStandardFilters($filters, $aliasPrefix, $where, $params);
        $this->appendSecurityFilter($module, $context, $securityBuilder, $where, $params);

        $safeOrderBy = $this->parseStrictOrderBy($orderBy, $aliasPrefix);
        $safeLimit = max(1, min(self::MAX_LIMIT, $limit));
        $safeOffset = max(0, $offset);
        $sql = "SELECT {$fields} FROM {$fromClause} WHERE "
            . implode(' AND ', $where)
            . " ORDER BY {$safeOrderBy} LIMIT :row_limit OFFSET :row_offset";

        $stmt = $this->getPdo()->prepare($sql);
        foreach ($params as $param => $val) {
            $paramType = is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindValue($param, $val, $paramType);
        }
        $stmt->bindValue(':row_limit', $safeLimit, PDO::PARAM_INT);
        $stmt->bindValue(':row_offset', $safeOffset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Performs standard soft delete by setting special_access = 3 (Deleted).
     *
     * @param int $id Primary record ID.
     * @return bool True if record was updated.
     */
    protected function softDeleteRow(int $id): bool
    {
        $table = $this->getQuotedTableName();
        $sql = "UPDATE {$table} SET `special_access` = :deleted WHERE `id` = :id";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':deleted', SpecialAccess::DELETED, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    /**
     * Checks if given business code value is unique among active records in the repository table.
     *
     * @param string $codeColumn Column name storing business code.
     * @param string $code Target code value.
     * @param int|null $excludeId Optional ID to exclude from check (for updates).
     * @return bool True if code is unique.
     */
    protected function isCodeValueUnique(string $codeColumn, string $code, ?int $excludeId = null): bool
    {
        $table = $this->getQuotedTableName();
        $safeCodeCol = SqlIdentifierValidator::quote($codeColumn);
        $sql = "SELECT COUNT(*) FROM {$table} WHERE {$safeCodeCol} = :code AND `special_access` = :sa";
        if ($excludeId !== null) {
            $sql .= ' AND `id` != :exclude_id';
        }

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':code', $code, PDO::PARAM_STR);
        $stmt->bindValue(':sa', SpecialAccess::AVAILABLE, PDO::PARAM_INT);
        if ($excludeId !== null) {
            $stmt->bindValue(':exclude_id', $excludeId, PDO::PARAM_INT);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn() === 0;
    }

    protected function getQuotedTableName(): string
    {
        return SqlIdentifierValidator::quote($this->getFullTableName());
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string>         &$where
     * @param array<string, mixed> &$params
     */
    private function appendStandardFilters(
        array $filters,
        string $aliasPrefix,
        array &$where,
        array &$params
    ): void {
        if (isset($filters['is_default'])) {
            $where[] = $aliasPrefix . '`is_default` = :is_default';
            $params[':is_default'] = (int) (bool) $filters['is_default'];
        }
        if (isset($filters['owner'])) {
            $where[] = $aliasPrefix . '`owner` = :filter_owner';
            $params[':filter_owner'] = (int) $filters['owner'];
        }
    }

    /**
     * @param list<string>         &$where
     * @param array<string, mixed> &$params
     */
    private function appendSecurityFilter(
        ?ModuleMetadata $module,
        ?PermissionContext $context,
        ?SecurityFilterClauseBuilder $securityBuilder,
        array &$where,
        array &$params
    ): void {
        if ($module === null || $context === null) {
            return;
        }
        $builder = $securityBuilder ?? new SecurityFilterClauseBuilder(pdo: $this->getPdo());
        $where[] = $builder->buildOwnerCondition($module, $context, $params);
    }

    /**
     * Parses a strict comma-separated ORDER BY list into validated quoted `column ASC|DESC` segments.
     */
    private function parseStrictOrderBy(string $orderBy, string $aliasPrefix): string
    {
        $trimmed = trim($orderBy);
        if ($trimmed === '') {
            return $aliasPrefix . '`id` ASC';
        }

        $segments = [];
        foreach (explode(',', $trimmed) as $rawClause) {
            $clause = trim($rawClause);
            $tokens = preg_split('/\s+/', $clause, -1, PREG_SPLIT_NO_EMPTY);
            if (!is_array($tokens) || empty($tokens) || count($tokens) > 2) {
                throw new InvalidArgumentException('Invalid ORDER BY expression.');
            }
            $column = trim($tokens[0], '`');
            $direction = isset($tokens[1]) ? strtoupper($tokens[1]) : 'ASC';
            if (!in_array($direction, ['ASC', 'DESC'], true)) {
                throw new InvalidArgumentException('Invalid ORDER BY direction.');
            }
            $segments[] = $aliasPrefix . SqlIdentifierValidator::quote($column) . ' ' . $direction;
        }

        return implode(', ', $segments);
    }
}
