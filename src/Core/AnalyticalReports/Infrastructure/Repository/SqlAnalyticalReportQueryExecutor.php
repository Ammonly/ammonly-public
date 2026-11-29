<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;

/**
 * Executes compiled read-only analytical report SQL queries via PDO prepared statements.
 *
 * @package App\Core\AnalyticalReports\Infrastructure\Repository
 */
final readonly class SqlAnalyticalReportQueryExecutor
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Executes a parameterized `SELECT` query and returns associative rows.
     *
     * @param array<string, int|float|string> $bindings
     * @return list<array<string, mixed>>
     */
    public function fetchRows(string $sql, array $bindings): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bindings);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
