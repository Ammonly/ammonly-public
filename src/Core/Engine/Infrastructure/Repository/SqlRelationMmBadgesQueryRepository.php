<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\RelationMmBadgesQueryRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * SQL implementation of {@see RelationMmBadgesQueryRepositoryInterface} executing single-query M:M badge hydration.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlRelationMmBadgesQueryRepository implements RelationMmBadgesQueryRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function hasPivotAndTargetTables(array $spec): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $spec['pivot_table'])
            && SqlTableSchemaHelper::tableExists($this->pdo, $spec['target_table']);
    }

    /** {@inheritdoc} */
    public function fetchBatchPivotRows(array $spec, array $sourceIds): array
    {
        if ($sourceIds === []) {
            return [];
        }
        $pivotSql = SqlIdentifierValidator::quote($spec['pivot_table']);
        $targetSql = SqlIdentifierValidator::quote($spec['target_table']);
        $srcFkSql = SqlIdentifierValidator::quote($spec['source_fk']);
        $tgtFkSql = SqlIdentifierValidator::quote($spec['target_fk']);
        $tgtKeySql = SqlIdentifierValidator::quote($spec['target_key']);

        $targetCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $spec['target_table']);
        $labelExpr = $this->buildTargetLabelSql($spec['target_label']);
        $extraSelects = [];
        foreach (['owner', 'created_by', 'special_access', 'company_id'] as $secCol) {
            if (isset($targetCols[$secCol])) {
                $extraSelects[] = 't.' . SqlIdentifierValidator::quote($secCol);
            }
        }
        $extraSql = $extraSelects !== [] ? (', ' . implode(', ', $extraSelects)) : '';
        $accessWhere = isset($targetCols['special_access']) ? ' AND t.`special_access` = 1' : '';

        $placeholders = [];
        $params = [];
        foreach ($sourceIds as $idx => $sid) {
            $ph = ':mm_sid_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $sid;
        }

        $sql = "SELECT rel.{$srcFkSql} AS `src_id`, t.{$tgtKeySql} AS `tgt_id`, {$labelExpr} AS `tgt_label`{$extraSql} "
            . "FROM {$pivotSql} rel "
            . "INNER JOIN {$targetSql} t ON t.{$tgtKeySql} = rel.{$tgtFkSql} "
            . "WHERE rel.{$srcFkSql} IN (" . implode(', ', $placeholders) . "){$accessWhere} "
            . "ORDER BY t.{$tgtKeySql} ASC";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> $fetched */
            $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $fetched;
        } catch (PDOException $e) {
            error_log('[SqlRelationMmBadgesQueryRepository] Batch query failed: ' . $e->getMessage());

            return [];
        }
    }

    private function buildTargetLabelSql(string $csvLabels): string
    {
        $cols = array_values(array_filter(array_map('trim', explode(',', $csvLabels))));
        if (count($cols) === 1) {
            return 't.' . SqlIdentifierValidator::quote($cols[0]);
        }
        $parts = array_map(
            static fn(string $c): string => 'COALESCE(t.' . SqlIdentifierValidator::quote($c) . ", '')",
            $cols
        );

        return "TRIM(CONCAT_WS(' ', " . implode(', ', $parts) . '))';
    }
}
