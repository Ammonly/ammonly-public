<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\RecordView\Application\Service\Relation360CatalogLoader;
use PDO;

/**
 * Executes a single batched `UNION ALL` `EXISTS(SELECT 1 ...)` probe across candidate relation tables
 * so empty `1:M`, `M:M`, and polymorphic `_relations` targets skip full 60-column hydration queries.
 */
final readonly class Relation360BatchExistenceProber
{
    /**
     * @param array<int, array{sql_from_where: string, params: array<string, mixed>}> $probes
     * @return array<int, bool> Map of probe index => true when at least one matching row exists.
     */
    public static function probeNonEmptyIndices(
        PDO $pdo,
        Relation360CatalogLoader $catalog,
        array $probes,
    ): array {
        if (count($probes) <= 1) {
            return array_fill_keys(array_keys($probes), true);
        }

        $selects = [];
        $mergedParams = [];
        foreach ($probes as $idx => $spec) {
            $rebound = self::rebindProbeClause((int) $idx, $spec['sql_from_where'], $spec['params'], $mergedParams);
            $selects[] = 'SELECT ' . ((int) $idx) . ' AS `probe_idx`, '
                . 'EXISTS(SELECT 1 FROM ' . $rebound . ') AS `has_rows`';
        }

        $rows = $catalog->safeFetch($pdo, implode(' UNION ALL ', $selects), $mergedParams);
        if (count($rows) !== count($probes)) {
            return array_fill_keys(array_keys($probes), true);
        }

        $result = array_fill_keys(array_keys($probes), false);
        foreach ($rows as $row) {
            $pIdx = (int) ($row['probe_idx'] ?? -1);
            if (array_key_exists($pIdx, $result)) {
                $result[$pIdx] = ((int) ($row['has_rows'] ?? 0)) === 1;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $mergedParams
     */
    private static function rebindProbeClause(
        int $probeIndex,
        string $sqlFromWhere,
        array $params,
        array &$mergedParams,
    ): string {
        if ($params === []) {
            return $sqlFromWhere;
        }

        $sorted = $params;
        uksort($sorted, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        $replaceMap = [];
        $paramSeq = 0;
        foreach ($sorted as $rawName => $val) {
            $norm = str_starts_with($rawName, ':') ? $rawName : (':' . $rawName);
            $fresh = ':_r360_bp_' . $probeIndex . '_' . $paramSeq;
            $paramSeq++;
            $replaceMap[$norm] = $fresh;
            $mergedParams[$fresh] = $val;
        }

        return strtr($sqlFromWhere, $replaceMap);
    }
}
