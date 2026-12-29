<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Workspace\Support\Tickets\Domain\Repository\TicketCsatSurveyRepositoryInterface;
use PDO;

/**
 * SQL implementation for Ticket CSAT survey token persistence and single-use rating updates.
 */
final readonly class SqlTicketCsatSurveyRepository implements TicketCsatSurveyRepositoryInterface
{
    private const string COL_CSAT_TOKEN = 'csat_token';
    private const string COL_CSAT_TOKEN_ISSUED_AT = 'csat_token_issued_at';
    private const string COL_CSAT_RATING = 'csat_rating';
    private const string COL_CSAT_SUBMITTED_AT = 'csat_submitted_at';
    private const string COL_RESOLVED_AT = 'resolved_at';
    private const string COL_CREATED_AT = 'created_at';
    private const string COL_SPECIAL_ACCESS = 'special_access';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function ensureSurveyToken(string $tableName, int $ticketId, string $issuedAt): string
    {
        if (!SqlIdentifierValidator::isValid($tableName) || $ticketId <= 0) {
            return '';
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_SPECIAL_ACCESS)
            ? ' AND `special_access` = 1'
            : '';
        $hasIssued = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_CSAT_TOKEN_ISSUED_AT);
        $sel = $hasIssued ? '`id`, `csat_token`, `csat_token_issued_at`' : '`id`, `csat_token`';
        $stmt = $this->pdo->prepare("SELECT {$sel} FROM {$quotedTable} WHERE `id` = :id{$accessSql} LIMIT 1");
        $stmt->execute([':id' => $ticketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return '';
        }

        $token = trim((string) ($row[self::COL_CSAT_TOKEN] ?? ''));
        $issued = trim((string) ($row[self::COL_CSAT_TOKEN_ISSUED_AT] ?? ''));
        if ($token === '' || ($hasIssued && $issued === '')) {
            $token = $token !== '' ? $token : bin2hex(random_bytes(24));
            $setIssued = $hasIssued ? ', `csat_token_issued_at` = :issued_at' : '';
            $params = $hasIssued
                ? [':token' => $token, ':id' => $ticketId, ':issued_at' => $issuedAt]
                : [':token' => $token, ':id' => $ticketId];
            $this->pdo->prepare(
                "UPDATE {$quotedTable} SET `csat_token` = :token{$setIssued} WHERE `id` = :id{$accessSql}"
            )->execute($params);
        }

        return $token;
    }

    public function findTicketRowByToken(string $tableName, string $cleanToken): ?array
    {
        if (
            !SqlIdentifierValidator::isValid($tableName)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_CSAT_TOKEN)
        ) {
            return null;
        }

        $cols = ['`id`', '`ticket_no`', '`csat_token`'];
        $optional = [
            self::COL_CSAT_TOKEN_ISSUED_AT,
            self::COL_CSAT_RATING,
            self::COL_CSAT_SUBMITTED_AT,
            self::COL_RESOLVED_AT,
            self::COL_CREATED_AT,
        ];
        foreach ($optional as $col) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $col)) {
                $cols[] = "`{$col}`";
            }
        }
        $accessClause = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_SPECIAL_ACCESS)
            ? ' AND `special_access` = 1'
            : '';
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $cols)
            . " FROM {$quotedTable} WHERE `csat_token` = :token{$accessClause} LIMIT 1"
        );
        $stmt->execute([':token' => $cleanToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function resolveSurveyTtlDays(): int
    {
        return RuntimeSettingResolver::getInt('tickets.csat_survey_ttl_days', $this->pdo, null, 365);
    }

    public function recordSingleUseSubmission(
        string $tableName,
        int $ticketId,
        int $rating,
        ?string $comment,
        string $submittedAt,
    ): bool {
        if (!SqlIdentifierValidator::isValid($tableName) || $ticketId <= 0) {
            return false;
        }
        $clauses = [];
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_SPECIAL_ACCESS)) {
            $clauses[] = '`special_access` = 1';
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_CSAT_SUBMITTED_AT)) {
            $clauses[] = "(`csat_submitted_at` IS NULL OR `csat_submitted_at` = '')";
        }
        $lockSql = $clauses === [] ? '' : ' AND ' . implode(' AND ', $clauses);
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $upd = $this->pdo->prepare(
            "UPDATE {$quotedTable} SET `csat_rating` = :rating, `csat_comment` = :comment, "
            . "`csat_submitted_at` = :submitted_at WHERE `id` = :id{$lockSql}"
        );
        $upd->execute([
            ':rating'       => $rating,
            ':comment'      => $comment,
            ':submitted_at' => $submittedAt,
            ':id'           => $ticketId,
        ]);

        return $upd->rowCount() > 0;
    }
}
