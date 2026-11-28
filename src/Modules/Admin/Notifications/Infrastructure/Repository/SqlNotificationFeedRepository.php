<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Notifications\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Admin\Notifications\Domain\Repository\NotificationFeedRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of {@see NotificationFeedRepositoryInterface} for tier-isolated notification records.
 */
final class SqlNotificationFeedRepository implements NotificationFeedRepositoryInterface
{
    private const array SELECTABLE_COLUMNS = [
        'id', 'title', 'type', 'display_mode', 'message', 'pill_text', 'cta_label',
        'target_url', 'language_code', 'view_access', 'publish_up', 'publish_down',
        'sort_order', 'is_read', 'status', 'special_access', 'owner', 'co_owners', 'created_at',
    ];

    private readonly string $tablePrefix;

    /** @var array<string, list<array<string, mixed>>> */
    private array $requestCache = [];

    public function __construct(
        private readonly PDO $pdo,
        string $tablePrefix = 'p_'
    ) {
        $cleaned = preg_replace('/\W/', '', $tablePrefix) ?? 'p_';
        $this->tablePrefix = $cleaned !== '' ? $cleaned : 'p_';
    }

    /**
     * {@inheritdoc}
     */
    public function fetchActiveRows(string $languageCode = '*'): array
    {
        $normLang = $this->normalizeLanguageCode($languageCode);
        $tableName = $this->tablePrefix . 'mod_notifications_records';
        $cacheKey = $tableName . ':' . $normLang;
        if (isset($this->requestCache[$cacheKey])) {
            return $this->requestCache[$cacheKey];
        }

        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        if (!isset($cols['id'], $cols['title'])) {
            return $this->requestCache[$cacheKey] = [];
        }

        $rows = [];
        try {
            $selectCols = $this->buildSelectColumnsSql($cols);
            $safeTable = SqlIdentifierValidator::quote($tableName);
            $conditions = $this->buildWhereConditions($cols, $normLang);
            $whereSql = $conditions['clauses'] !== [] ? 'WHERE ' . implode(' AND ', $conditions['clauses']) : '';
            $orderSql = isset($cols['sort_order'])
                ? 'ORDER BY `sort_order` ASC, `id` DESC'
                : 'ORDER BY `id` DESC';
            $stmt = $this->pdo->prepare("SELECT {$selectCols} FROM {$safeTable} {$whereSql} {$orderSql} LIMIT 250");
            $stmt->execute($conditions['params']);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlNotificationFeedRepository] fetchActiveRows error: ' . $e->getMessage());
        }

        return $this->requestCache[$cacheKey] = $rows;
    }

    /**
     * @param array<string, mixed> $cols
     */
    private function buildSelectColumnsSql(array $cols): string
    {
        $present = [];
        foreach (self::SELECTABLE_COLUMNS as $col) {
            if (isset($cols[$col]) && SqlIdentifierValidator::isValid($col)) {
                $present[] = SqlIdentifierValidator::quote($col);
            }
        }

        return implode(', ', $present);
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{clauses: list<string>, params: array<string, mixed>}
     */
    private function buildWhereConditions(array $cols, string $normLang): array
    {
        $clauses = [];
        $params = [];

        if (isset($cols['special_access'])) {
            $clauses[] = '`special_access` = 1';
        }
        if (isset($cols['status'])) {
            $clauses[] = "`status` NOT IN ('draft', 'inactive', 'archived', 'deleted')";
        }
        $now = gmdate('Y-m-d H:i:s');
        if (isset($cols['publish_up'])) {
            $clauses[] = '(`publish_up` IS NULL OR `publish_up` <= :now_up)';
            $params[':now_up'] = $now;
        }
        if (isset($cols['publish_down'])) {
            $clauses[] = '(`publish_down` IS NULL OR `publish_down` >= :now_down)';
            $params[':now_down'] = $now;
        }
        if (isset($cols['language_code']) && $normLang !== '*') {
            $clauses[] = '(`language_code` = :lang OR `language_code` = \'*\')';
            $params[':lang'] = $normLang;
        }

        return ['clauses' => $clauses, 'params' => $params];
    }

    private function normalizeLanguageCode(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '' || $clean === '*') {
            return '*';
        }
        if (str_contains($clean, '_') || str_contains($clean, '-')) {
            $clean = substr($clean, 0, 2);
        }

        return preg_match('/^[a-z]{2}$/', $clean) === 1 ? $clean : '*';
    }
}
