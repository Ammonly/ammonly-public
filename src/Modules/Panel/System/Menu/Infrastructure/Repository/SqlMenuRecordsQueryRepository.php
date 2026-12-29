<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuRecordsQueryRepositoryInterface;
use PDO;
use PDOException;

/**
 * PDO-backed read-model repository for paginated active menu records (`{prefix}core_menu_records`).
 *
 * @package App\Modules\Panel\System\Menu\Infrastructure\Repository
 */
final readonly class SqlMenuRecordsQueryRepository implements MenuRecordsQueryRepositoryInterface
{
    private const array ALLOWED_SORT_COLUMNS = [
        'id', 'target_tier_id', 'parent_id', 'type', 'label', 'route_url', 'sort_order', 'special_access',
    ];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $raw = $tablePrefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($raw);
    }

    /** {@inheritdoc} */
    public function fetchPaginatedActiveRecords(
        int $page,
        int $limit,
        string $sortColumn,
        string $sortDirection,
        string $searchTerm = '',
        ?int $scopedOwnerId = null,
    ): array {
        $table = $this->tablePrefix . 'core_menu_records';
        $quotedTable = SqlIdentifierValidator::quote($table);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);

        [$whereSql, $params] = $this->buildWhereClause($cols, $searchTerm, $scopedOwnerId);
        $sortCol = in_array($sortColumn, self::ALLOWED_SORT_COLUMNS, true) ? $sortColumn : 'sort_order';
        $sortDir = strtoupper($sortDirection) === 'DESC' ? 'DESC' : 'ASC';
        $quotedSort = SqlIdentifierValidator::quote($sortCol);

        $boundedLimit = max(1, min($limit, 200));
        $boundedPage = max(1, $page);
        $offset = ($boundedPage - 1) * $boundedLimit;

        try {
            $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quotedTable}{$whereSql}");
            $countStmt->execute($params);
            $total = (int) $countStmt->fetchColumn();

            $selectCols = $this->resolveSelectColumns($cols);
            $sql = "SELECT {$selectCols} FROM {$quotedTable}{$whereSql} "
                . "ORDER BY {$quotedSort} {$sortDir}, `id` ASC LIMIT {$boundedLimit} OFFSET {$offset}";
            $dataStmt = $this->pdo->prepare($sql);
            $dataStmt->execute($params);
            /** @var list<array<string, mixed>> $rows */
            $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

            return ['total' => $total, 'rows' => $rows];
        } catch (PDOException $e) {
            error_log('[SqlMenuRecordsQueryRepository] fetchPaginatedActiveRecords error: ' . $e->getMessage());

            return ['total' => 0, 'rows' => []];
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildWhereClause(array $cols, string $searchTerm, ?int $scopedOwnerId): array
    {
        $whereParts = [];
        $params = [];
        if ($cols === [] || isset($cols['special_access'])) {
            $whereParts[] = '`special_access` = 1';
        }
        if ($scopedOwnerId !== null && isset($cols['owner'])) {
            $whereParts[] = '`owner` = :actor_owner_id';
            $params[':actor_owner_id'] = $scopedOwnerId;
        }
        $cleanSearch = trim($searchTerm);
        if ($cleanSearch !== '') {
            $whereParts[] = '(`label` LIKE :search_label OR `route_url` LIKE :search_route)';
            $params[':search_label'] = SqlParameterSanitizer::likeContains($cleanSearch);
            $params[':search_route'] = SqlParameterSanitizer::likeContains($cleanSearch);
        }

        return [$whereParts !== [] ? ' WHERE ' . implode(' AND ', $whereParts) : '', $params];
    }

    /**
     * @param array<string, mixed> $cols
     */
    private function resolveSelectColumns(array $cols): string
    {
        $desired = [
            'id', 'target_tier_id', 'parent_id', 'type', 'label',
            'route_url', 'icon_class', 'sort_order', 'special_access',
        ];
        if ($cols !== []) {
            $desired = array_values(array_filter($desired, static fn(string $c): bool => isset($cols[$c])));
        }

        return implode(', ', array_map(SqlIdentifierValidator::quote(...), $desired !== [] ? $desired : ['id']));
    }
}
