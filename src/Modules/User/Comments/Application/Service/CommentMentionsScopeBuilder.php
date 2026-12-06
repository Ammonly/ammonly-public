<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Builds SQL filters and aggregates mention counts across various time/read status scopes.
 *
 * @package App\Modules\Comments\Application\Service
 */
final readonly class CommentMentionsScopeBuilder
{
    private const string DATE_FORMAT_SQL = 'Y-m-d H:i:s';

    /**
     * @param (Closure(array<string, mixed>): bool)|null $accessFilter
     */
    public function __construct(
        private ?Closure $accessFilter = null,
    ) {
    }

    /**
     * Returns an immutable copy applying a record-accessibility predicate before counting rows.
     *
     * @param Closure(array<string, mixed>): bool $accessFilter
     */
    public function withAccessFilter(Closure $accessFilter): self
    {
        return new self($accessFilter);
    }

    /**
     * Builds SQL condition matching any of the given mention tokens.
     *
     * @param array<int, string> $tokens
     * @return array{0: string, 1: array<string, string>}
     */
    public function buildTokenMatchSql(array $tokens): array
    {
        $clauses = [];
        $params = [];
        foreach ($tokens as $idx => $token) {
            $param = ':tok_' . $idx;
            $clauses[] = 'c.content LIKE ' . $param;
            $params[$param] = '%@' . SqlParameterSanitizer::escapeLikeWildcards($token) . '%';
        }

        return [implode(' OR ', $clauses), $params];
    }

    /**
     * Builds SQL time scope conditions and parameters.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function buildScopeCondition(string $scope, int $userId, ?string $watermark): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Warsaw'));
        $todayStart = $now->setTime(0, 0, 0)->format(self::DATE_FORMAT_SQL);
        $yesterdayStart = $now->modify('-1 day')->setTime(0, 0, 0)->format(self::DATE_FORMAT_SQL);
        $weekStart = $now->modify('monday this week')->setTime(0, 0, 0)->format(self::DATE_FORMAT_SQL);
        $monthStart = $now->modify('first day of this month')->setTime(0, 0, 0)->format(self::DATE_FORMAT_SQL);

        return match ($scope) {
            'unread' => [
                ' AND c.created_at > :wm AND c.owner != :cur_uid',
                [':wm' => $watermark ?? '1970-01-01 00:00:00.000000', ':cur_uid' => $userId],
            ],
            'today' => [
                ' AND c.created_at >= :today_st',
                [':today_st' => $todayStart],
            ],
            'yesterday' => [
                ' AND c.created_at >= :yest_st AND c.created_at < :today_st',
                [':yest_st' => $yesterdayStart, ':today_st' => $todayStart],
            ],
            'this_week' => [
                ' AND c.created_at >= :week_st',
                [':week_st' => $weekStart],
            ],
            'this_month' => [
                ' AND c.created_at >= :month_st',
                [':month_st' => $monthStart],
            ],
            default => ['', []],
        };
    }

    /**
     * Calculates mention counts across all scope tabs after optional record-accessibility filtering.
     *
     * @param array{direct: array<int, string>, structure: array<int, string>, all: array<int, string>} $userTokens
     * @return array<string, int>
     */
    public function getCountsByScope(
        PDO $pdo,
        string $tableComments,
        string $tableUsers,
        int $userId,
        array $userTokens,
        ?string $watermark,
        string $searchQuery
    ): array {
        if (empty($userTokens['all'])) {
            return ['unread' => 0, 'today' => 0, 'yesterday' => 0, 'this_week' => 0, 'this_month' => 0, 'all' => 0];
        }

        $scopes = ['unread', 'today', 'yesterday', 'this_week', 'this_month', 'all'];
        [$tokenSql, $tokenParams] = $this->buildTokenMatchSql($userTokens['all']);

        $searchSql = '';
        $searchParams = [];
        if (trim($searchQuery) !== '') {
            $term = SqlParameterSanitizer::likeContains(trim($searchQuery));
            $searchSql = ' AND (c.content LIKE :sqc_body OR u.username LIKE :sqc_user)';
            $searchParams[':sqc_body'] = $term;
            $searchParams[':sqc_user'] = $term;
        }

        $safeCommentsTable = SqlIdentifierValidator::quote($tableComments);
        $safeUsersTable = SqlIdentifierValidator::quote($tableUsers);
        $joinSql = ($searchSql !== '') ? 'LEFT JOIN ' . $safeUsersTable . ' u ON u.id = c.owner ' : '';
        $selectCols = $this->resolveCountSelectColumns($pdo, $tableComments);

        $counts = [];
        foreach ($scopes as $s) {
            [$scopeSql, $scopeParams] = $this->buildScopeCondition($s, $userId, $watermark);
            $sql = 'SELECT DISTINCT ' . $selectCols . ' FROM ' . $safeCommentsTable . ' c '
                . $joinSql
                . 'WHERE c.special_access = 1 AND (' . $tokenSql . ')'
                . $scopeSql . $searchSql;

            $stmt = $pdo->prepare($sql);
            foreach (array_merge($tokenParams, $scopeParams, $searchParams) as $k => $v) {
                $stmt->bindValue($k, $v);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $filtered = $this->accessFilter !== null ? array_filter($rows, $this->accessFilter) : $rows;
            $counts[$s] = count($filtered);
        }

        return $counts;
    }

    private function resolveCountSelectColumns(PDO $pdo, string $tableComments): string
    {
        $hasTargetCols = SqlTableSchemaHelper::hasColumn($pdo, $tableComments, 'target_module')
            && SqlTableSchemaHelper::hasColumn($pdo, $tableComments, 'target_record_id');

        return $hasTargetCols ? 'c.id, c.target_module, c.target_record_id' : 'c.id';
    }
}
