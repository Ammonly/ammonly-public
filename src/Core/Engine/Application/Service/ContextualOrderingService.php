<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use InvalidArgumentException;
use PDO;

/**
 * Contextual Ordering Service (Joomla 6 ordering, reorder, saveOrder, and orderby_pri/orderby_sec pattern).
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

    public function __construct(
        private PDO $pdo
    ) {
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
        $whereClause = $whereSql !== '' ? ' WHERE ' . $whereSql : '';

        $sql = "SELECT COALESCE(MAX({$quotedCol}), 0) FROM {$quotedTable}{$whereClause}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return ((int) $stmt->fetchColumn()) + 1;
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

        return $this->runInTransaction(function () use ($quotedTable, $quotedCol, $whereSql, $scopeParams): array {
            $ids = $this->fetchLockedScopedIds($quotedTable, $quotedCol, $whereSql, $scopeParams);
            $this->persistSequentialOrderInTx($quotedTable, $ids, $quotedCol, $whereSql, $scopeParams);

            return $ids;
        });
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
        [$whereSql, $scopeParams] = $this->buildScopeWhere($groupScope);

        return $this->runInTransaction(
            function () use ($quotedTable, $quotedCol, $requestedIds, $groupScope, $whereSql, $scopeParams): array {
                $finalIds = $requestedIds;
                if ($groupScope !== []) {
                    $existingIds = $this->fetchLockedScopedIds($quotedTable, $quotedCol, $whereSql, $scopeParams);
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
                } else {
                    $this->lockExplicitIds($quotedTable, $finalIds);
                }

                $this->persistSequentialOrderInTx($quotedTable, $finalIds, $quotedCol, $whereSql, $scopeParams);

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

        return $this->runInTransaction(
            function () use (
                $quotedTable,
                $quotedCol,
                $recordId,
                $placement,
                $afterRecordId,
                $whereSql,
                $scopeParams
            ): array {
                $currentIds = $this->fetchLockedScopedIds($quotedTable, $quotedCol, $whereSql, $scopeParams);
                $withoutTarget = array_values(
                    array_filter($currentIds, static fn(int $id): bool => $id !== $recordId)
                );
                $finalIds = $this->insertAtPlacement($withoutTarget, $recordId, $placement, $afterRecordId);
                $this->persistSequentialOrderInTx($quotedTable, $finalIds, $quotedCol, $whereSql, $scopeParams);

                return $finalIds;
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
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function runInTransaction(callable $callback): mixed
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $callback();
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $result;
        } catch (\Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $scopeParams
     * @return list<int>
     */
    private function fetchLockedScopedIds(
        string $quotedTable,
        string $quotedCol,
        string $whereSql,
        array $scopeParams,
    ): array {
        $whereClause = $whereSql !== '' ? ' WHERE ' . $whereSql : '';
        $forUpdate = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $sql = "SELECT `id` FROM {$quotedTable}{$whereClause} ORDER BY {$quotedCol} ASC, `id` ASC{$forUpdate}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($scopeParams);
        /** @var list<int|string> $rawIds */
        $rawIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn(int|string $id): int => (int) $id, $rawIds);
    }

    /** @param list<int> $orderedIds */
    private function lockExplicitIds(string $quotedTable, array $orderedIds): void
    {
        if ($orderedIds === [] || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }

        $placeholders = implode(', ', array_fill(0, count($orderedIds), '?'));
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE `id` IN ({$placeholders}) FOR UPDATE");
        $stmt->execute($orderedIds);
        $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * @param list<int>            $orderedIds
     * @param array<string, mixed> $scopeParams
     */
    private function persistSequentialOrderInTx(
        string $quotedTable,
        array $orderedIds,
        string $quotedCol,
        string $whereSql,
        array $scopeParams,
    ): void {
        if ($orderedIds === []) {
            return;
        }

        $scopeSuffix = $whereSql !== '' ? ' AND ' . $whereSql : '';
        $stmt = $this->pdo->prepare("UPDATE {$quotedTable} SET {$quotedCol} = :ord WHERE `id` = :id{$scopeSuffix}");
        foreach ($orderedIds as $idx => $id) {
            $stmt->execute(array_merge($scopeParams, [':ord' => $idx + 1, ':id' => $id]));
        }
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
