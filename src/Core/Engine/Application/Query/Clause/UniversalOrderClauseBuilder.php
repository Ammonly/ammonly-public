<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Grid\GridRequest;

/**
 * Universal Order and Pagination Clause Builder.
 *
 * Resolves SQL ORDER BY clauses and pagination LIMIT / OFFSET constraints.
 *
 * @package App\Core\Engine\Application\Query\Clause
 */
final readonly class UniversalOrderClauseBuilder
{
    private const string FORMAT_ORDER_COMPOSITE = '%s %s, %s %s';
    private const string FORMAT_ORDER_SINGLE = '%s %s';

    /**
     * Constructs SQL ORDER BY clause.
     *
     * @param string $sortColumn Primary sort column expression.
     * @param string $sortOrder Sort direction (ASC or DESC).
     * @param string $pkExpr Primary key column expression.
     * @return string Valid SQL ORDER BY expression.
     */
    public function resolveOrderClause(string $sortColumn, string $sortOrder, string $pkExpr): string
    {
        return $sortColumn !== $pkExpr
            ? sprintf(self::FORMAT_ORDER_COMPOSITE, $sortColumn, $sortOrder, $pkExpr, $sortOrder)
            : sprintf(self::FORMAT_ORDER_SINGLE, $sortColumn, $sortOrder);
    }

    /**
     * Resolves sanitized limit and offset integers from GridRequest.
     *
     * @param GridRequest $gridRequest Active grid request.
     * @return array{0: int, 1: int} [limit, offset] tuple.
     */
    public function resolveLimitOffset(GridRequest $gridRequest): array
    {
        $limit  = max(1, min(200, $gridRequest->limit));
        $offset = max(0, ($gridRequest->page - 1) * $limit);
        return [$limit, $offset];
    }
}
