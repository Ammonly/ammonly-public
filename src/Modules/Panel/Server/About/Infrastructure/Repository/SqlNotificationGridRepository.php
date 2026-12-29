<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Server\About\Domain\Repository\NotificationGridRepositoryInterface;
use PDO;
use PDOException;

/**
 * PDO-backed repository reading published active-tier notification rows and per-user read states.
 *
 * @package App\Modules\Panel\Server\About\Infrastructure\Repository
 */
final readonly class SqlNotificationGridRepository implements NotificationGridRepositoryInterface
{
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

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function fetchPublishedNotifications(string $tablePrefix, int $actorUserId, int $limit = 200): array
    {
        if (!TierRegistry::isValidPrefix($tablePrefix)) {
            return [];
        }

        $table = $tablePrefix . 'mod_notifications_records';
        $rows = [];
        try {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
            $selectCols = $this->buildSelectColumns($table, $cols);
            if ($selectCols !== '') {
                $where = $this->buildWhereSql($cols);
                $boundedLimit = max(1, min(500, $limit));
                $sql = 'SELECT ' . $selectCols . ' FROM ' . SqlIdentifierValidator::quote($table)
                    . $where['sql'] . " ORDER BY `id` DESC LIMIT {$boundedLimit}";
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($where['params']);
                /** @var list<array<string, mixed>> $fetched */
                $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $rows = $this->applyPerUserReads($tablePrefix, $fetched, $actorUserId);
            }
        } catch (PDOException $e) {
            error_log('[SqlNotificationGridRepository] Failed to query notifications: ' . $e->getMessage());
        }

        return $rows;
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
    private function applyPerUserReads(string $prefix, array $rows, int $actorUserId): array
    {
        $readsTable = $prefix . 'core_record_reads';
        if ($rows === [] || $actorUserId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $readsTable)) {
            return $rows;
        }
        $quoted = SqlIdentifierValidator::quote($readsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `record_id` FROM {$quoted} WHERE `module_name` = 'notifications' AND `user_id` = :uid"
        );
        $stmt->execute([':uid' => $actorUserId]);
        $readMap = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rawId) {
            $readMap[(int) $rawId] = true;
        }
        foreach ($rows as &$row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && isset($readMap[$id])) {
                $row['is_read'] = 1;
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<string, mixed> $availableColumns
     */
    private function buildSelectColumns(string $table, array $availableColumns): string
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
        $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $table, $safeTable);
        if ($coExpr !== null) {
            $quoted[] = $coExpr;
        } elseif (isset($availableColumns[CoOwnerSnapshotColumn::COLUMN])) {
            $quoted[] = SqlIdentifierValidator::quote(CoOwnerSnapshotColumn::COLUMN);
        }

        return implode(', ', $quoted);
    }
}
