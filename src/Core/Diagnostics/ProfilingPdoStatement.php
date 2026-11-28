<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Diagnostics;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDOStatement;

/**
 * Lightweight PDOStatement decorator measuring prepared statement execution time when diagnostics are active.
 *
 * When no RequestTimingCollector is active on the current request, execution delegates immediately
 * to parent::execute() with zero object allocation or retention overhead.
 */
final class ProfilingPdoStatement extends PDOStatement
{
    /**
     * Protected constructor mandated by PHP PDO::ATTR_STATEMENT_CLASS contract.
     */
    protected function __construct()
    {
    }

    /**
     * Executes a prepared statement and records elapsed wall-clock milliseconds when profiling is active.
     *
     * @param array<int|string, mixed>|null $params Bound statement parameters.
     */
    public function execute(?array $params = null): bool
    {
        $collector = RequestTimingCollector::current();
        if ($collector === null) {
            return parent::execute($params);
        }

        $startedNs = hrtime(true);
        try {
            return parent::execute($params);
        } finally {
            $elapsedMs = (hrtime(true) - $startedNs) / 1_000_000.0;
            $collector->recordSqlQuery($elapsedMs);
        }
    }
}
