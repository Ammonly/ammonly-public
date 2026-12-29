<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineGridQueryExecutionRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineGridQueryExecutionRepository;
use App\Core\Grid\GridRequest;
use PDO;

/**
 * Query Status Count Aggregator.
 *
 * Resolves total record count and status breakdown counts (Available, Archived, Deleted, Hidden).
 *
 * @package App\Core\Engine\Application\Query
 */
final readonly class QueryStatusCountAggregator
{
    /**
     * QueryStatusCountAggregator constructor.
     *
     * @param PDO                          $pdo                Database connection.
     * @param RelationResolver             $relationResolver   Auto-JOIN generator for FK fields.
     * @param UniversalFilterClauseBuilder $filterBuilder      Filter clause builder.
     * @param EssentialProjectionResolver  $projectionResolver Module feature and projection helper.
     */
    private EngineGridQueryExecutionRepositoryInterface $queryRepo;

    public function __construct(
        private PDO                          $pdo,
        private RelationResolver             $relationResolver,
        private UniversalFilterClauseBuilder $filterBuilder,
        private EssentialProjectionResolver  $projectionResolver,
        ?EngineGridQueryExecutionRepositoryInterface $queryRepo = null,
    ) {
        $this->queryRepo = $queryRepo ?? new SqlEngineGridQueryExecutionRepository($this->pdo);
    }

    /**
     * Resolves total record count, status breakdown counts, and available first letters.
     *
     * @param ModuleMetadata            $module        Target module.
     * @param array<int, FieldMetadata> $fields        Module fields list.
     * @param FilterMetadata            $filter        Active filter.
     * @param GridRequest               $gridRequest   Grid request parameters.
     * @param array{
     *     context: PermissionContext,
     *     applyOwner: bool,
     *     relFields: array<int, FieldMetadata>,
     *     securityFields?: array<int, FieldMetadata>
     * } $securityScope
     * @param array{from: string, where: string, params: array<string, mixed>} $queryContext
     * @return array{0: int, 1: array<string, int>, 2: list<string>|null} Total, status counts, and letters.
     */
    public function resolveCounts(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        array $securityScope,
        array $queryContext,
    ): array {
        $neededRelFields = $securityScope['relFields'];
        $securityFields  = $securityScope['securityFields'] ?? $fields;
        $fromSql         = $queryContext['from'];
        $whereSql        = $queryContext['where'];
        $params          = $queryContext['params'];

        $features = $this->projectionResolver->detectModuleFeatures($securityFields);
        if ($features['hasRecordStatus'] && $features['accessCol'] !== null) {
            [$statusCounts, $availableLetters] = $this->resolveStatusCountsAndLetters(
                $module,
                $fields,
                $filter,
                $gridRequest,
                $securityScope
            );
            $reqAccess = $gridRequest->specialAccess ?? $gridRequest->recordStatus;
            $totalCount = $this->resolveTotalFromStatusCounts($statusCounts, $reqAccess);

            return [$totalCount, $statusCounts, $availableLetters];
        }

        $countJoinFields = array_filter(
            $neededRelFields,
            static fn(FieldMetadata $f): bool => str_contains($whereSql, 'rel_' . $f->fieldKey)
        );
        $countJoinSql = $this->relationResolver->buildJoins($countJoinFields, $module->tableAlias);
        $letterBuilder = $this->filterBuilder->getLetterFilterBuilder();
        $withLetters = $this->isMysqlDriver()
            && $letterBuilder->shouldComputeAvailableLetters($gridRequest->filters, $filter, $fields);

        if ($withLetters) {
            [$total, $availableLetters] = $this->resolveStatelessCountAndLetters(
                $module,
                $fields,
                $filter,
                $gridRequest,
                $securityScope,
                $fromSql,
                $countJoinSql
            );
        } else {
            $total = $this->executeCountQuery($fromSql, $countJoinSql, $whereSql, $params);
            $availableLetters = null;
        }

        return [
            $total,
            ['system' => 0, 'available' => $total, 'archived' => 0, 'deleted' => 0],
            $availableLetters,
        ];
    }

    /**
     * @param array<string, int> $statusCounts
     */
    private function resolveTotalFromStatusCounts(array $statusCounts, ?int $reqAccess): int
    {
        if ($reqAccess === null) {
            return (int) ($statusCounts['hidden'] ?? 0)
                + (int) ($statusCounts['available'] ?? 0)
                + (int) ($statusCounts['archived'] ?? 0)
                + (int) ($statusCounts['deleted'] ?? 0);
        }

        $statusKey = match ($reqAccess) {
            0       => 'hidden',
            1       => 'available',
            2       => 'archived',
            3       => 'deleted',
            default => 'available',
        };

        return (int) ($statusCounts[$statusKey] ?? 0);
    }

    /**
     * Executes counting SQL query.
     *
     * @param string               $fromSql  FROM table expression.
     * @param string               $joinSql  JOIN SQL expression.
     * @param string               $whereSql WHERE SQL expression.
     * @param array<string, mixed> $params   Bound parameter map.
     * @return int Matching count.
     */
    public function executeCountQuery(
        string $fromSql,
        string $joinSql,
        string $whereSql,
        array $params,
        ?int $maxRows = null,
    ): int {
        $countSql = ($maxRows !== null && $maxRows > 0)
            ? sprintf(
                'SELECT COUNT(*) FROM (SELECT 1 FROM %s %s %s LIMIT %d) AS _bounded_cnt',
                $fromSql,
                $joinSql,
                $whereSql,
                $maxRows
            )
            : sprintf('SELECT COUNT(*) FROM %s %s %s', $fromSql, $joinSql, $whereSql);
        return $this->queryRepo->fetchIntScalar($countSql, $params);
    }

    /**
     * Aggregates counts per record_status and available first letters in a single query.
     *
     * @param ModuleMetadata            $module          Module metadata.
     * @param array<int, FieldMetadata> $fields          All fields.
     * @param FilterMetadata            $filter          Active filter definition.
     * @param GridRequest               $gridRequest     Pagination and filter parameters.
     * @param PermissionContext         $context         Security context.
     * @param bool                      $applyOwner      Whether to filter by owner.
     * @param array<int, FieldMetadata> $neededRelFields Relational fields required for joins.
     * @return array<string, int> Status counts map.
     */
    public function resolveStatusCounts(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
        array $neededRelFields,
    ): array {
        [$counts] = $this->resolveStatusCountsAndLetters(
            $module,
            $fields,
            $filter,
            $gridRequest,
            [
                'context'        => $context,
                'applyOwner'     => $applyOwner,
                'relFields'      => $neededRelFields,
                'securityFields' => $fields,
            ]
        );

        return $counts;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array{
     *     context: PermissionContext,
     *     applyOwner: bool,
     *     relFields: array<int, FieldMetadata>,
     *     securityFields?: array<int, FieldMetadata>
     * } $securityScope
     * @return array{0: array<string, int>, 1: list<string>|null}
     */
    private function resolveStatusCountsAndLetters(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        array $securityScope,
    ): array {
        $context = $securityScope['context'];
        $applyOwner = $securityScope['applyOwner'];
        $neededRelFields = $securityScope['relFields'];
        $securityFields = $securityScope['securityFields'] ?? $fields;

        $features = $this->projectionResolver->detectModuleFeatures($securityFields);
        $accessCol = $features['accessCol'];
        if (!$features['hasRecordStatus'] || $accessCol === null) {
            return [['available' => 0, 'archived' => 0, 'deleted' => 0], null];
        }

        $letterBuilder = $this->filterBuilder->getLetterFilterBuilder();
        $withLetters = $letterBuilder->shouldComputeAvailableLetters($gridRequest->filters, $filter, $fields);
        $effectiveFilterBuilder = $securityFields !== $fields
            ? $this->filterBuilder->withSecurityFields($securityFields)
            : $this->filterBuilder;

        [$whereSql, $params] = $effectiveFilterBuilder->buildStatusCountsWhere(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $context,
            $applyOwner,
            !$withLetters
        );

        $selectTail = 'COUNT(*) as `cnt`';
        if ($withLetters) {
            $aggSelect = $letterBuilder->buildCountAndLettersSelect(
                $gridRequest->filters,
                $filter,
                $fields,
                $params,
                $this->isMysqlDriver()
            );
            $selectTail = sprintf('%s as `cnt`, %s AS `letters`', $aggSelect['countExpr'], $aggSelect['lettersExpr']);
        }

        $statusCountJoinFields = array_filter(
            $neededRelFields,
            static fn(FieldMetadata $f): bool => str_contains($whereSql, 'rel_' . $f->fieldKey)
        );
        $statusCountJoinSql = $this->relationResolver->buildJoins($statusCountJoinFields, $module->tableAlias);

        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safeAccess = SqlIdentifierValidator::assertIdentifier($accessCol);
        $safeTable = SqlIdentifierValidator::assertIdentifier($module->tableName);

        $sql = sprintf(
            'SELECT `%s`.`%s` AS `access_code`, %s FROM `%s` AS `%s` %s %s GROUP BY `%s`.`%s`',
            $safeAlias,
            $safeAccess,
            $selectTail,
            $safeTable,
            $safeAlias,
            $statusCountJoinSql,
            $whereSql,
            $safeAlias,
            $safeAccess
        );

        /** @var list<array{access_code: int|string, cnt: int|string, letters?: string|null}> $rows */
        $rows = $this->queryRepo->fetchAssocRows($sql, $params);

        return $this->hydrateStatusCountsAndLetters(
            $rows,
            $gridRequest->specialAccess ?? $gridRequest->recordStatus,
            $withLetters
        );
    }

    /**
     * @param list<array{access_code: int|string, cnt: int|string, letters?: string|null}> $rows
     * @return array{0: array<string, int>, 1: list<string>|null}
     */
    private function hydrateStatusCountsAndLetters(array $rows, ?int $reqAccess, bool $withLetters): array
    {
        $counts = [
            'hidden'     => 0,
            'available'  => 0,
            'archived'   => 0,
            'deleted'    => 0,
            'system'     => 0,
        ];
        $rawLetterCsvs = [];

        foreach ($rows as $row) {
            $st = (int) $row['access_code'];
            $c  = (int) $row['cnt'];
            if ($st === 0) {
                $counts['hidden'] = $c;
                $counts['system'] = $c;
            } elseif ($st === 1) {
                $counts['available'] = $c;
            } elseif ($st === 2) {
                $counts['archived'] = $c;
            } elseif ($st === 3) {
                $counts['deleted'] = $c;
            }
            if ($withLetters && ($reqAccess === null || $st === $reqAccess)) {
                $rawLetterCsvs[] = isset($row['letters']) ? (string) $row['letters'] : null;
            }
        }

        $letters = $withLetters
            ? $this->filterBuilder->getLetterFilterBuilder()->extractAvailableLetters($rawLetterCsvs)
            : null;

        return [$counts, $letters];
    }

    /**
     * @param array<int, FieldMetadata>                                                                $fields
     * @param array{context: PermissionContext, applyOwner: bool, relFields: array<int, FieldMetadata>} $securityScope
     * @return array{0: int, 1: list<string>}
     */
    private function resolveStatelessCountAndLetters(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        array $securityScope,
        string $fromSql,
        string $joinSql,
    ): array {
        [$whereNoLetter, $paramsNoLetter] = $this->filterBuilder->buildWhere(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $securityScope['context'],
            $securityScope['applyOwner'],
            false
        );
        $letterBuilder = $this->filterBuilder->getLetterFilterBuilder();
        $aggSelect = $letterBuilder->buildCountAndLettersSelect(
            $gridRequest->filters,
            $filter,
            $fields,
            $paramsNoLetter,
            true
        );
        $sql = sprintf(
            'SELECT %s AS `cnt`, %s AS `letters` FROM %s %s %s',
            $aggSelect['countExpr'],
            $aggSelect['lettersExpr'],
            $fromSql,
            $joinSql,
            $whereNoLetter
        );
        $rows = $this->queryRepo->fetchAssocRows($sql, $paramsNoLetter);
        $row = $rows[0] ?? null;
        $total = is_array($row) ? (int) ($row['cnt'] ?? 0) : 0;
        $letters = $letterBuilder->extractAvailableLetters([
            is_array($row) && isset($row['letters']) ? (string) $row['letters'] : null,
        ]);

        return [$total, $letters];
    }

    private function isMysqlDriver(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }
}
