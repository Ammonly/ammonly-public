<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\About\Application\DataSource;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Closure;
use PDO;
use PDOException;

/**
 * Dynamic Data Provider querying active tier notification records (`*_mod_notifications_records`).
 *
 * Enforces fail-close authentication, published status, schedule window, and owner/shared visibility.
 *
 * @package App\Modules\About\Application\DataSource
 */
final readonly class NotificationsDynamicDataProvider extends AbstractInMemoryDataProvider
{
    private const string MODULE_NAME = 'notifications';
    private const array SELECTABLE_COLUMNS = [
        'id',
        'title',
        'type',
        'message',
        'target_url',
        'is_read',
        'created_at',
        'status',
        'view_access',
        'publish_up',
        'publish_down',
        'owner',
        'shared_with',
        'is_shared',
    ];

    /**
     * @param PDO|null               $pdo              Injected database connection.
     * @param string|null            $tablePrefix      Explicit tier table prefix override.
     * @param (Closure(): ?PDO)|null $fallbackResolver Optional fallback PDO resolver for deterministic tests.
     */
    public function __construct(
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null,
        private ?Closure $fallbackResolver = null,
    ) {
    }

    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return $moduleName === self::MODULE_NAME;
    }

    /** {@inheritdoc} */
    protected function getDefaultSortColumn(): string
    {
        return 'id';
    }

    /** {@inheritdoc} */
    protected function loadRows(): array
    {
        return [];
    }

    /** {@inheritdoc} */
    protected function loadRowsForContext(PermissionContext $context): array
    {
        $pdo = $context->isAuthenticated() ? $this->resolvePdo() : null;
        $prefix = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $table = $prefix . 'mod_notifications_records';
        if ($pdo === null || !TierRegistry::isValidPrefix($prefix)) {
            return [];
        }

        $result = [];
        try {
            $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
            $selectCols = $this->buildSelectColumns($pdo, $table, $cols);
            if ($selectCols !== '') {
                $where = $this->buildWhereSql($cols);
                $sql = 'SELECT ' . $selectCols . ' FROM ' . SqlIdentifierValidator::quote($table)
                    . $where['sql'] . ' ORDER BY `id` DESC LIMIT 200';
                $stmt = $pdo->prepare($sql);
                $stmt->execute($where['params']);
                /** @var list<array<string, mixed>> $rows */
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $result = $this->normalizeRows($this->filterVisibleRows($rows, $context));
            }
        } catch (PDOException $e) {
            error_log('[NotificationsDynamicDataProvider] Failed to query notifications: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{sql: string, params: array<string, string>}
     */
    private function buildWhereSql(array $cols): array
    {
        $clauses = [];
        $params = [];
        $now = gmdate('Y-m-d H:i:s');

        if (isset($cols['special_access'])) {
            $clauses[] = '`special_access` = 1';
        }
        if (isset($cols['status'])) {
            $clauses[] = "`status` NOT IN ('draft', 'inactive', 'archived', 'deleted')";
        }
        if (isset($cols['publish_up'])) {
            $clauses[] = '(`publish_up` IS NULL OR `publish_up` <= :now_up)';
            $params[':now_up'] = $now;
        }
        if (isset($cols['publish_down'])) {
            $clauses[] = '(`publish_down` IS NULL OR `publish_down` >= :now_down)';
            $params[':now_down'] = $now;
        }

        return [
            'sql'    => $clauses !== [] ? ' WHERE ' . implode(' AND ', $clauses) : '',
            'params' => $params,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterVisibleRows(array $rows, PermissionContext $context): array
    {
        return array_values(array_filter(
            $rows,
            fn(array $row): bool => $this->isRowVisibleToContext($row, $context)
        ));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isRowVisibleToContext(array $row, PermissionContext $context): bool
    {
        $viewAccess = strtolower(trim((string) ($row['view_access'] ?? '')));
        $ownerId = isset($row['owner']) ? (int) $row['owner'] : 0;
        $isSharedMatch = (int) ($row['is_shared'] ?? 0) === 1
            && $this->idListContains($row['shared_with'] ?? null, $context->actorUserId);

        return in_array($viewAccess, ['public', 'all', 'authenticated'], true)
            || ($ownerId > 0 && $ownerId === $context->actorUserId)
            || $this->idListContains($row['co_owners'] ?? null, $context->actorUserId)
            || $isSharedMatch
            || ($viewAccess === '' && $ownerId === 0);
    }

    private function idListContains(mixed $raw, int $userId): bool
    {
        if ($userId <= 0 || $raw === null || $raw === '') {
            return false;
        }
        $items = is_array($raw) ? $raw : json_decode((string) $raw, true);

        return is_array($items) && array_any($items, static fn(mixed $entry): bool => (int) $entry === $userId);
    }

    private function resolvePdo(): ?PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        return $this->fallbackResolver !== null
            ? ($this->fallbackResolver)()
            : FallbackPdoResolver::resolveDefaultConnection();
    }

    /**
     * @param array<string, mixed> $availableColumns
     */
    private function buildSelectColumns(PDO $pdo, string $table, array $availableColumns): string
    {
        if (!isset($availableColumns['id'])) {
            return '';
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $quoted = [];
        foreach (self::SELECTABLE_COLUMNS as $col) {
            if (isset($availableColumns[$col])) {
                $quoted[] = SqlIdentifierValidator::quote($col);
            }
        }
        $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($pdo, $table, $safeTable);
        if ($coExpr !== null) {
            $quoted[] = $coExpr;
        } elseif (isset($availableColumns[CoOwnerSnapshotColumn::COLUMN])) {
            $quoted[] = SqlIdentifierValidator::quote(CoOwnerSnapshotColumn::COLUMN);
        }

        return implode(', ', $quoted);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, string>>
     */
    private function normalizeRows(array $rows): array
    {
        return array_values(array_map(static fn(array $row): array => [
            'id'         => (string) ($row['id'] ?? ''),
            'title'      => (string) ($row['title'] ?? ''),
            'type'       => (string) ($row['type'] ?? 'info'),
            'message'    => (string) ($row['message'] ?? ''),
            'target_url' => (string) ($row['target_url'] ?? ''),
            'is_read'    => (string) ($row['is_read'] ?? '0'),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ], $rows));
    }
}
