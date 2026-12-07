<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\GridRequest;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Application query service for paginated menu records with mandatory `special_access = 1`
 * and CBAC/record-level visibility filtering.
 */
final readonly class MenuRecordsQueryService
{
    private const array ALLOWED_SORT_COLUMNS = [
        'id', 'target_tier_id', 'parent_id', 'type', 'label', 'route_url', 'sort_order', 'special_access',
    ];

    private ?PDO $pdo;
    private string $tablePrefix;

    public function __construct(
        ?object $pdo,
        ?string $tablePrefix = null
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix();
    }

    /**
     * Fetches paginated active menu records enforcing `special_access = 1` and record-level security.
     *
     * @return array{
     *     status: bool,
     *     page: int,
     *     limit: int,
     *     totalRecords: int,
     *     totalPages: int,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function fetchRecords(GridRequest $gridRequest, ?PermissionContext $ctx = null): array
    {
        if ($this->pdo === null) {
            return $this->emptyResult($gridRequest);
        }

        $table = $this->tablePrefix . 'core_menu_records';
        $quotedTable = SqlIdentifierValidator::quote($table);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);

        $whereParts = [];
        $params = [];
        if ($cols === [] || isset($cols['special_access'])) {
            $whereParts[] = '`special_access` = 1';
        }
        if ($ctx !== null && $ctx->ownerScopeEnabled && isset($cols['owner'])) {
            $whereParts[] = '`owner` = :actor_owner_id';
            $params[':actor_owner_id'] = $ctx->actorUserId;
        }
        $search = trim((string) ($gridRequest->filters['label'] ?? $gridRequest->filters['q'] ?? ''));
        if ($search !== '') {
            $whereParts[] = '(`label` LIKE :search_label OR `route_url` LIKE :search_route)';
            $params[':search_label'] = SqlParameterSanitizer::likeContains($search);
            $params[':search_route'] = SqlParameterSanitizer::likeContains($search);
        }

        $whereSql = $whereParts !== [] ? ' WHERE ' . implode(' AND ', $whereParts) : '';
        $sortCol = in_array($gridRequest->sortColumn, self::ALLOWED_SORT_COLUMNS, true)
            ? $gridRequest->sortColumn
            : 'sort_order';
        $sortDir = strtoupper($gridRequest->sortDirection) === 'DESC' ? 'DESC' : 'ASC';
        $quotedSort = SqlIdentifierValidator::quote($sortCol);

        $limit = max(1, min($gridRequest->limit, 200));
        $page = max(1, $gridRequest->page);
        $offset = ($page - 1) * $limit;

        try {
            $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quotedTable}{$whereSql}");
            $countStmt->execute($params);
            $total = (int) $countStmt->fetchColumn();

            $selectCols = $this->resolveSelectColumns($cols);
            $sql = "SELECT {$selectCols} FROM {$quotedTable}{$whereSql} "
                . "ORDER BY {$quotedSort} {$sortDir}, `id` ASC LIMIT {$limit} OFFSET {$offset}";
            $dataStmt = $this->pdo->prepare($sql);
            $dataStmt->execute($params);
            /** @var list<array<string, mixed>> $rows */
            $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

            return [
                'status'       => true,
                'page'         => $page,
                'limit'        => $limit,
                'totalRecords' => $total,
                'totalPages'   => max(1, (int) ceil($total / $limit)),
                'rows'         => $rows,
            ];
        } catch (PDOException $e) {
            error_log('[MenuRecordsQueryService] fetchRecords error: ' . $e->getMessage());

            return $this->emptyResult($gridRequest);
        }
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

    /**
     * @return array{
     *     status: bool,
     *     page: int,
     *     limit: int,
     *     totalRecords: int,
     *     totalPages: int,
     *     rows: list<array<string, mixed>>
     * }
     */
    private function emptyResult(GridRequest $gridRequest): array
    {
        return [
            'status'       => true,
            'page'         => max(1, $gridRequest->page),
            'limit'        => max(1, min($gridRequest->limit, 200)),
            'totalRecords' => 0,
            'totalPages'   => 1,
            'rows'         => [],
        ];
    }
}
