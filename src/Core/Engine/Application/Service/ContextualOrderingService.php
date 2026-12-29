<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionStateRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordCompanionStateRepository;
use InvalidArgumentException;
use PDO;

/**
 * Contextual Ordering Service (group-scoped sequential ordering, reorder, and batch sort persistence).
 *
 * Maintains normalized 1..N integer sequences within a validated group scope (e.g. `category_id` or `parent_id`),
 * locks target rows inside transactions, enforces scope predicates on batch UPDATE statements,
 * and quotes all dynamic SQL identifiers via `SqlIdentifierValidator::quote()`.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class ContextualOrderingService
{
    public const string SORT_USE_DEFAULT = 'use_default';
    public const string SORT_MANUAL = 'manual_order';
    public const string SORT_FEATURED = 'featured_order';
    public const string SORT_PUBLISH_DESC = 'publish_desc';
    public const string SORT_PUBLISH_ASC = 'publish_asc';
    public const string SORT_TITLE_ASC = 'title_asc';
    public const string SORT_TITLE_DESC = 'title_desc';
    public const string SORT_HITS_DESC = 'hits_desc';
    public const string SORT_PRICE_ASC = 'price_asc';
    public const string SORT_PRICE_DESC = 'price_desc';

    private EngineRecordCompanionStateRepositoryInterface $repository;

    public function __construct(
        PDO|EngineRecordCompanionStateRepositoryInterface $pdo,
        ?EngineRecordCompanionStateRepositoryInterface $repository = null,
    ) {
        $this->repository = $repository
            ?? ($pdo instanceof EngineRecordCompanionStateRepositoryInterface
                ? $pdo
                : new SqlEngineRecordCompanionStateRepository($pdo));
    }

    /**
     * Computes the next contiguous 1-based sequence number (`MAX(col) + 1`) within a group scope.
     *
     * @param string               $tableName   Physical table name.
     * @param array<string, mixed> $groupScope  Group filter (e.g. ['category_id' => 3]).
     * @param string               $orderColumn Ordering column name ('sort_order' or 'featured_order').
     * @return int Next 1-based order position.
     */
    public function assignNextOrder(
        string $tableName,
        array $groupScope = [],
        string $orderColumn = 'sort_order'
    ): int {
        $quotedTable = $this->quoteSafeIdentifier($tableName);
        $quotedCol = $this->quoteSafeIdentifier($orderColumn);
        [$whereSql, $params] = $this->buildScopeWhere($groupScope);

        return $this->repository->fetchMaxGroupOrder($quotedTable, $quotedCol, $whereSql, $params) + 1;
    }

    /**
     * Compacts ordering values within a group scope into a clean 1, 2, 3... sequence without gaps or duplicates.
     *
     * @param string               $tableName   Physical table name.
     * @param array<string, mixed> $groupScope  Group filter.
     * @param string               $orderColumn Ordering column name.
     * @return list<int> Ordered record IDs after compaction.
     */
    public function compactGroupOrder(
        string $tableName,
        array $groupScope = [],
        string $orderColumn = 'sort_order'
    ): array {
        $quotedTable = $this->quoteSafeIdentifier($tableName);
        $quotedCol = $this->quoteSafeIdentifier($orderColumn);
        [$whereSql, $scopeParams] = $this->buildScopeWhere($groupScope);

        return $this->repository->executeScopedGroupOrderMutation(
            $quotedTable,
            $quotedCol,
            $whereSql,
            $scopeParams,
            static fn(array $ids): array => $ids
        );
    }

    /**
     * Saves an explicit drag-and-drop sequence of IDs (`saveOrderAjax` pattern) as 1..N within `$groupScope`.
     *
     * Out-of-scope IDs are strictly ignored and the UPDATE enforces `$groupScope` in its WHERE predicate.
     *
     * @param string               $tableName   Physical table name.
     * @param list<int>            $orderedIds  Explicitly ordered record IDs.
     * @param array<string, mixed> $groupScope  Optional group scope restricting updates and appending remaining items.
     * @param string               $orderColumn Ordering column name.
     * @return list<int> Final normalized sequence of IDs.
     */
    public function saveBatchOrder(
        string $tableName,
        array $orderedIds,
        array $groupScope = [],
        string $orderColumn = 'sort_order'
    ): array {
        $quotedTable = $this->quoteSafeIdentifier($tableName);
        $quotedCol = $this->quoteSafeIdentifier($orderColumn);
        $requestedIds = array_values(array_unique(array_filter($orderedIds, static fn(int $id): bool => $id > 0)));
        if ($groupScope === []) {
            return $this->repository->executeUnscopedBatchOrderMutation($quotedTable, $quotedCol, $requestedIds);
        }

        [$whereSql, $scopeParams] = $this->buildScopeWhere($groupScope);

        return $this->repository->executeScopedGroupOrderMutation(
            $quotedTable,
            $quotedCol,
            $whereSql,
            $scopeParams,
            static function (array $existingIds) use ($requestedIds): array {
                $allowedSet = array_flip($existingIds);
                $finalIds = array_values(array_filter(
                    $requestedIds,
                    static fn(int $id): bool => isset($allowedSet[$id])
                ));
                foreach ($existingIds as $existingId) {
                    if (!in_array($existingId, $finalIds, true)) {
                        $finalIds[] = $existingId;
                    }
                }

                return $finalIds;
            }
        );
    }

    /**
     * Places a record at a relative position ('first', 'last', or 'after') within its group and compacts 1..N.
     *
     * @param string               $tableName     Physical table name.
     * @param int                  $recordId      Record ID to position.
     * @param string               $placement     'first', 'last', or 'after'.
     * @param int|null             $afterRecordId Reference sibling ID when `$placement === 'after'`.
     * @param array<string, mixed> $groupScope    Group filter (e.g. ['category_id' => 2]).
     * @param string               $orderColumn   Ordering column name.
     * @return list<int> Final ordered IDs in the group.
     */
    public function placeRelativeTo(
        string $tableName,
        int $recordId,
        string $placement = 'last',
        ?int $afterRecordId = null,
        array $groupScope = [],
        string $orderColumn = 'sort_order'
    ): array {
        $quotedTable = $this->quoteSafeIdentifier($tableName);
        $quotedCol = $this->quoteSafeIdentifier($orderColumn);
        [$whereSql, $scopeParams] = $this->buildScopeWhere($groupScope);

        return $this->repository->executeScopedGroupOrderMutation(
            $quotedTable,
            $quotedCol,
            $whereSql,
            $scopeParams,
            function (array $currentIds) use ($recordId, $placement, $afterRecordId): array {
                $withoutTarget = array_values(
                    array_filter($currentIds, static fn(int $id): bool => $id !== $recordId)
                );

                return $this->insertAtPlacement($withoutTarget, $recordId, $placement, $afterRecordId);
            }
        );
    }

    /**
     * Normalizes `featured_order` (1..N) across all records marked with `is_featured = 1`.
     *
     * @param string               $tableName  Physical table name.
     * @param array<string, mixed> $extraScope Optional additional scope (e.g. ['language_code' => 'pl']).
     * @return list<int> Ordered featured record IDs.
     */
    public function compactFeaturedOrder(string $tableName, array $extraScope = []): array
    {
        $scope = array_merge($extraScope, ['is_featured' => 1]);

        return $this->compactGroupOrder($tableName, $scope, 'featured_order');
    }

    /**
     * Resolves the effective sort mode by cascading Menu Item `sort_mode` -> Category `default_sort_mode`.
     */
    public function resolveEffectiveSortMode(
        ?string $menuSortMode,
        ?string $categorySortMode = null,
        string $fallback = self::SORT_MANUAL
    ): string {
        if ($menuSortMode !== null && $menuSortMode !== '' && $menuSortMode !== self::SORT_USE_DEFAULT) {
            return $menuSortMode;
        }
        if ($categorySortMode !== null && $categorySortMode !== '' && $categorySortMode !== self::SORT_USE_DEFAULT) {
            return $categorySortMode;
        }

        return $fallback;
    }

    /**
     * Translates a semantic sort mode into a safe SQL `ORDER BY` expression.
     */
    public function resolveSqlOrderBy(
        string $sortMode,
        string $tableAlias = 'p',
        string $entityType = 'page'
    ): string {
        $alias = $this->assertSafeIdentifier($tableAlias);
        $titleCol = match ($entityType) {
            'product'  => 'product_name',
            'service'  => 'service_name',
            'category' => 'category_name',
            default    => 'title',
        };
        $quotedTitle = SqlIdentifierValidator::quote($titleCol);

        return match ($sortMode) {
            self::SORT_FEATURED     => "{$alias}.`is_featured` DESC, {$alias}.`featured_order` ASC, "
                . "{$alias}.`sort_order` ASC, {$alias}.`id` DESC",
            self::SORT_PUBLISH_DESC => "COALESCE({$alias}.`publish_up`, {$alias}.`created_at`) DESC, "
                . "{$alias}.`id` DESC",
            self::SORT_PUBLISH_ASC  => "COALESCE({$alias}.`publish_up`, {$alias}.`created_at`) ASC, "
                . "{$alias}.`id` ASC",
            self::SORT_TITLE_ASC    => "{$alias}.{$quotedTitle} ASC, {$alias}.`id` ASC",
            self::SORT_TITLE_DESC   => "{$alias}.{$quotedTitle} DESC, {$alias}.`id` DESC",
            self::SORT_HITS_DESC    => "{$alias}.`hits` DESC, {$alias}.`sort_order` ASC",
            self::SORT_PRICE_ASC    => "{$alias}.`sales_price_gross` ASC, {$alias}.`id` ASC",
            self::SORT_PRICE_DESC   => "{$alias}.`sales_price_gross` DESC, {$alias}.`id` DESC",
            default                 => "{$alias}.`sort_order` ASC, {$alias}.{$quotedTitle} ASC, {$alias}.`id` ASC",
        };
    }

    /**
     * @param list<int> $withoutTarget
     * @return list<int>
     */
    private function insertAtPlacement(
        array $withoutTarget,
        int $recordId,
        string $placement,
        ?int $afterRecordId
    ): array {
        if ($placement === 'first') {
            return [$recordId, ...$withoutTarget];
        }
        $afterIdx = $afterRecordId !== null ? array_search($afterRecordId, $withoutTarget, true) : false;
        if ($placement === 'after' && $afterIdx !== false) {
            array_splice($withoutTarget, $afterIdx + 1, 0, [$recordId]);

            return array_values($withoutTarget);
        }

        $withoutTarget[] = $recordId;

        return $withoutTarget;
    }

    /**
     * @param array<string, mixed> $scope
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildScopeWhere(array $scope): array
    {
        $clauses = [];
        $params = [];
        foreach ($scope as $col => $val) {
            $safeCol = $this->assertSafeIdentifier($col);
            $quotedCol = SqlIdentifierValidator::quote($safeCol);
            if ($val === null) {
                $clauses[] = "{$quotedCol} IS NULL";
            } else {
                $paramKey = ':scope_' . $safeCol;
                $clauses[] = "{$quotedCol} = {$paramKey}";
                $params[$paramKey] = $val;
            }
        }

        return [implode(' AND ', $clauses), $params];
    }

    private function assertSafeIdentifier(string $identifier): string
    {
        if (preg_match('/[\r\n]/', $identifier) === 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL identifier "%s".', $identifier));
        }

        return SqlIdentifierValidator::assertIdentifier($identifier);
    }

    private function quoteSafeIdentifier(string $identifier): string
    {
        return SqlIdentifierValidator::quote($this->assertSafeIdentifier($identifier));
    }
}
