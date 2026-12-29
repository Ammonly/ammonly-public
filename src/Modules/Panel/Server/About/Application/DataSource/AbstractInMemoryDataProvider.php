<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\DataSource;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\DataSource\DynamicDataProviderInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\AlphabetFilterProvider;
use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;
use Yiisoft\Data\Paginator\OffsetPaginator;
use Yiisoft\Data\Reader\Filter\Equals;
use Yiisoft\Data\Reader\Filter\Like;
use Yiisoft\Data\Reader\Iterable\IterableDataReader;

/**
 * Base Abstract In-Memory Data Provider.
 *
 * Provides shared filtering, sorting, and pagination for array-based in-memory DataGrid sources.
 *
 * @package App\Modules\Panel\Server\About\Application\DataSource
 */
abstract readonly class AbstractInMemoryDataProvider implements DynamicDataProviderInterface
{
    /**
     * Loads raw data rows for the grid.
     *
     * @return array<int, array<string, mixed>> Raw data rows.
     */
    abstract protected function loadRows(): array;

    /**
     * Context-aware row loader hook; subclasses may override to enforce actor/record isolation.
     *
     * @return array<int, array<string, mixed>> Raw data rows visible to the caller.
     */
    protected function loadRowsForContext(PermissionContext $context): array
    {
        return $this->loadRows();
    }

    /**
     * Returns default sort column name.
     */
    abstract protected function getDefaultSortColumn(): string;

    /** {@inheritdoc} */
    public function fetchList(
        ModuleMetadata    $module,
        GridRequest       $request,
        PermissionContext $context,
        ?int              $filterId = null
    ): GridResult {
        $rows = $this->loadRowsForContext($context);
        $baseFilters = $request->filters;
        unset($baseFilters['_with_letters'], $baseFilters['_letter'], $baseFilters['_letter_field']);
        $baseFiltered = $this->applyFilters($rows, $baseFilters);

        $letterField = isset($request->filters['_letter_field']) && trim($request->filters['_letter_field']) !== ''
            ? trim($request->filters['_letter_field'])
            : $this->getDefaultSortColumn();
        $withLetters = ($request->filters['_with_letters'] ?? '') === '1'
            || ($request->filters['_with_letters'] ?? '') === 'true';
        $availableLetters = $withLetters ? $this->computeAvailableLetters($baseFiltered, $letterField) : null;
        $filtered = $this->applyLetterFilter($baseFiltered, $letterField, $request->filters['_letter'] ?? null);

        $sortColumn    = !empty($request->sortColumn) ? $request->sortColumn : $this->getDefaultSortColumn();
        $sortDirection = strtoupper($request->sortDirection) === 'ASC' ? 1 : -1;
        $sorted = $this->sortRows($filtered, $sortColumn, $sortDirection);

        $dataReader   = new IterableDataReader($sorted);
        $limit        = max(1, $request->limit);
        $paginator    = (new OffsetPaginator($dataReader))->withPageSize($limit);
        $totalRecords = $paginator->getTotalItems();
        $totalPages   = max(1, $paginator->getTotalPages());
        $page         = max(1, min($request->page, $totalPages));
        $paginator    = $paginator->withCurrentPage($page);

        $pagedRows = $totalRecords > 0
            ? array_values(iterator_to_array($paginator->read()))
            : [];

        return new GridResult(
            rows:             $pagedRows,
            totalRecords:     $totalRecords,
            gridRequest:      new GridRequest(
                $page,
                $limit,
                $sortColumn,
                $request->sortDirection,
                $request->filters
            ),
            columns:          [],
            statusCounts:     ['system' => 0, 'available' => $totalRecords, 'archived' => 0, 'deleted' => 0],
            availableLetters: $availableLetters,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<string>
     */
    private function computeAvailableLetters(array $rows, string $letterField): array
    {
        $provider = new AlphabetFilterProvider();
        $set = [];
        foreach ($rows as $row) {
            $first = mb_substr(ltrim((string) ($row[$letterField] ?? '')), 0, 1, 'UTF-8');
            $token = $provider->normalizeLetterToken($first);
            if ($token !== null) {
                $set[$token] = true;
            }
        }

        return array_values(array_map('strval', array_keys($set)));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function applyLetterFilter(array $rows, string $letterField, ?string $rawLetter): array
    {
        $token = (new AlphabetFilterProvider())->normalizeLetterToken($rawLetter);
        if ($token === null) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static function (array $row) use ($letterField, $token): bool {
                $first = mb_substr(ltrim((string) ($row[$letterField] ?? '')), 0, 1, 'UTF-8');
                if ($token === AlphabetFilterProvider::TOKEN_DIGITS) {
                    return $first >= '0' && $first <= '9';
                }

                return mb_strtoupper($first, 'UTF-8') === $token;
            }
        ));
    }

    /**
     * Filters rows by request criteria.
     *
     * @param array<int, array<string, mixed>> $rows    Raw rows.
     * @param array<string, string>            $filters Column filter criteria.
     * @return array<int, array<string, mixed>> Filtered rows.
     */
    protected function applyFilters(array $rows, array $filters): array
    {
        return array_values(array_filter(
            $rows,
            fn(array $row): bool => array_all(
                $filters,
                fn(string $val, int|string $col): bool => $val === ''
                    || $this->matchFilter($row, (string) $col, (string) $val)
            )
        ));
    }

    /**
     * Tests a single filter condition against a row using Yiisoft Data Filter handlers.
     */
    protected function matchFilter(array $row, string $column, string $filterValue): bool
    {
        $stringRow = [$column => (string) ($row[$column] ?? '')];
        $filter = $column === 'status'
            ? new Equals($column, $filterValue)
            : new Like($column, $filterValue, caseSensitive: false);

        return (new IterableDataReader([$stringRow]))->withFilter($filter)->count() === 1;
    }

    /**
     * Sorts rows by column and direction.
     *
     * @param array<int, array<string, mixed>> $rows          Rows to sort.
     * @param string                           $sortColumn    Sort column name.
     * @param int                              $sortDirection 1 for ASC, -1 for DESC.
     * @return array<int, array<string, mixed>> Sorted rows.
     */
    protected function sortRows(array $rows, string $sortColumn, int $sortDirection): array
    {
        usort($rows, static function (array $a, array $b) use ($sortColumn, $sortDirection): int {
            $valA = (string) ($a[$sortColumn] ?? '');
            $valB = (string) ($b[$sortColumn] ?? '');
            if ($sortColumn === 'id') {
                return ((int) $valA <=> (int) $valB) * $sortDirection;
            }
            return strnatcasecmp($valA, $valB) * $sortDirection;
        });

        return $rows;
    }

    /** {@inheritdoc} */
    public function fetchFacetedFilterOptions(
        ModuleMetadata    $module,
        PermissionContext $context
    ): array {
        return [];
    }
}
