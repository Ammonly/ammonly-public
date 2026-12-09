<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Tickets\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use DateTimeImmutable;
use Exception;
use PDO;

/**
 * Generates signed CSAT survey tokens, processes 1-click rating submissions (`1..5` stars + optional comment),
 * and exposes `VTODO` iCalendar/CalDAV tasks for tickets awaiting acceptance or CSAT rating.
 */
final readonly class TicketCsatSurveyService
{
    private const int MIN_TOKEN_LENGTH = 16;
    private const int MAX_COMMENT_LENGTH = 2000;
    private const int SURVEY_TTL_SECONDS = 2592000;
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

    /**
     * Generates and persists a cryptographic `csat_token` for an active ticket in CRM or Helpdesk.
     */
    public function ensureSurveyToken(string $tableName, int $ticketId, ?DateTimeImmutable $now = null): string
    {
        if (!preg_match('/^\w+$/', $tableName) || $ticketId <= 0) {
            return '';
        }
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_SPECIAL_ACCESS)
            ? ' AND `special_access` = 1' : '';
        $hasIssued = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::COL_CSAT_TOKEN_ISSUED_AT);
        $sel = $hasIssued ? '`id`, `csat_token`, `csat_token_issued_at`' : '`id`, `csat_token`';
        $stmt = $this->pdo->prepare("SELECT {$sel} FROM `{$tableName}` WHERE `id` = :id{$accessSql} LIMIT 1");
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
                ? [
                    ':token' => $token, ':id' => $ticketId,
                    ':issued_at' => ($now ?? new DateTimeImmutable())->format('Y-m-d H:i:s'),
                ]
                : [':token' => $token, ':id' => $ticketId];
            $this->pdo->prepare(
                "UPDATE `{$tableName}` SET `csat_token` = :token{$setIssued} WHERE `id` = :id{$accessSql}"
            )->execute($params);
        }

        return $token;
    }

    /** @return array<int, string> */
    public function buildRatingLinks(string $token, string $baseUrl = ''): array
    {
        $prefix = rtrim($baseUrl, '/');
        $links = [];
        for ($star = 1; $star <= 5; $star++) {
            $links[$star] = sprintf('%s/helpdesk/csat/%s?rating=%d', $prefix, rawurlencode($token), $star);
        }

        return $links;
    }

    /**
     * @return array{
     *     success: bool, already_submitted: bool, invalid_comment: bool,
     *     ticket_no: ?string, rating: int, comment: ?string
     * }
     */
    public function submitRatingByToken(
        string $token, int $rating, ?string $comment = null, ?DateTimeImmutable $now = null,
    ): array {
        $cleanToken = trim($token);
        $trimmedComment = $comment !== null ? trim($comment) : '';
        $isInvalidComment = mb_strlen($trimmedComment) > self::MAX_COMMENT_LENGTH;
        $invalid = $cleanToken === '' || strlen($cleanToken) < self::MIN_TOKEN_LENGTH
            || $rating < 1 || $rating > 5 || $isInvalidComment;
        $referenceNow = $now ?? new DateTimeImmutable();
        $matched = $invalid ? null : $this->findActiveTicketRowByToken($cleanToken, $referenceNow);
        if ($matched === null) {
            return $this->buildFailureResult($isInvalidComment);
        }
        [$matchedTable, $row] = $matched;

        return $this->isAlreadySubmitted($row)
            ? $this->buildAlreadySubmittedResult($row)
            : $this->persistSubmission($matchedTable, $row, $rating, $trimmedComment, $referenceNow);
    }

    /** @return array{ticket_no: string, rating: int, comment: null, already_submitted: bool}|null */
    public function findSurveyByToken(string $token, ?DateTimeImmutable $now = null): ?array
    {
        $cleanToken = trim($token);
        $matched = ($cleanToken === '' || strlen($cleanToken) < self::MIN_TOKEN_LENGTH)
            ? null
            : $this->findActiveTicketRowByToken($cleanToken, $now ?? new DateTimeImmutable());
        if ($matched === null) {
            return null;
        }
        [, $row] = $matched;

        return [
            'ticket_no'         => (string) ($row['ticket_no'] ?? ''),
            'rating'            => isset($row[self::COL_CSAT_RATING]) ? (int) $row[self::COL_CSAT_RATING] : 0,
            'comment'           => null,
            'already_submitted' => $this->isAlreadySubmitted($row),
        ];
    }

    /**
     * Generates a CalDAV `VTODO` calendar component for a ticket awaiting acceptance/rating.
     *
     * @param array<string, mixed> $ticket
     */
    public function buildCalDavVTodoPayload(array $ticket): string
    {
        $rawTicketNo = (string) ($ticket['ticket_no'] ?? ('T' . ($ticket['id'] ?? '0')));
        $rawSubject = (string) ($ticket['subject'] ?? 'Ticket Acceptance');
        $ticketNo = trim((string) preg_replace('/[\r\n]+/', ' ', $rawTicketNo));
        $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $rawSubject));
        $rating = isset($ticket[self::COL_CSAT_RATING]) ? (int) $ticket[self::COL_CSAT_RATING] : 0;
        $status = $rating > 0 ? 'COMPLETED' : 'NEEDS-ACTION';

        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Ammonly Helpdesk//CSAT CalDAV VTODO//EN',
            'BEGIN:VTODO', 'UID:ammonly-ticket-csat-' . $ticketNo,
            'SUMMARY:[CSAT] ' . $ticketNo . ' - ' . $subject, 'STATUS:' . $status,
            'X-AMMONLY-TICKET-NO:' . $ticketNo,
            'X-AMMONLY-CSAT-RATING:' . ($rating > 0 ? (string) $rating : ''),
            'END:VTODO', 'END:VCALENDAR',
        ];

        return implode("\r\n", $lines);
    }

    /** @return array{0: string, 1: array<string, mixed>}|null */
    private function findActiveTicketRowByToken(string $cleanToken, DateTimeImmutable $referenceNow): ?array
    {
        $tables = [AppTier::helpdesk()->moduleTable('tickets'), AppTier::crm()->moduleTable('tickets')];
        foreach ($tables as $table) {
            $row = $this->fetchVerifiedRowFromTable($table, $cleanToken, $referenceNow);
            if ($row !== null) {
                return [$table, $row];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchVerifiedRowFromTable(
        string $table,
        string $cleanToken,
        DateTimeImmutable $referenceNow
    ): ?array {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_CSAT_TOKEN)) {
            return null;
        }

        $cols = ['`id`', '`ticket_no`', '`csat_token`'];
        $optionalCols = [
            self::COL_CSAT_TOKEN_ISSUED_AT,
            self::COL_CSAT_RATING,
            self::COL_CSAT_SUBMITTED_AT,
            self::COL_RESOLVED_AT,
            self::COL_CREATED_AT,
        ];
        foreach ($optionalCols as $optionalCol) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, $optionalCol)) {
                $cols[] = "`{$optionalCol}`";
            }
        }
        $accessClause = SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS)
            ? ' AND `special_access` = 1'
            : '';

        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $cols) . " FROM `{$table}` WHERE `csat_token` = :token{$accessClause} LIMIT 1"
        );
        $stmt->execute([':token' => $cleanToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (
            !is_array($row)
            || !hash_equals((string) ($row[self::COL_CSAT_TOKEN] ?? ''), $cleanToken)
            || $this->isSurveyExpired($row, $referenceNow)
        ) {
            return null;
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function isAlreadySubmitted(array $row): bool
    {
        return isset($row[self::COL_CSAT_SUBMITTED_AT])
            && trim((string) $row[self::COL_CSAT_SUBMITTED_AT]) !== '';
    }

    /** @param array<string, mixed> $row */
    private function isSurveyExpired(array $row, DateTimeImmutable $referenceNow): bool
    {
        $anchor = '';
        foreach ([self::COL_CSAT_TOKEN_ISSUED_AT, self::COL_RESOLVED_AT, self::COL_CREATED_AT] as $col) {
            $candidate = isset($row[$col]) ? trim((string) $row[$col]) : '';
            if ($candidate !== '') {
                $anchor = $candidate;
                break;
            }
        }
        if ($anchor === '') {
            return array_key_exists(self::COL_CSAT_TOKEN_ISSUED_AT, $row);
        }

        $ttlDays = RuntimeSettingResolver::getInt('tickets.csat_survey_ttl_days', $this->pdo, null, 365);
        $ttlSeconds = $ttlDays > 0 ? $ttlDays * 86400 : self::SURVEY_TTL_SECONDS;
        try {
            $issuedOrResolvedAt = new DateTimeImmutable($anchor);

            return ($referenceNow->getTimestamp() - $issuedOrResolvedAt->getTimestamp()) > $ttlSeconds;
        } catch (Exception) {
            return true;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{
     *     success: bool, already_submitted: bool, invalid_comment: bool,
     *     ticket_no: ?string, rating: int, comment: ?string
     * }
     */
    private function persistSubmission(
        string $matchedTable,
        array $row,
        int $rating,
        string $trimmedComment,
        DateTimeImmutable $referenceNow
    ): array {
        $cleanComment = $trimmedComment !== '' ? $trimmedComment : null;
        $submittedAt = $referenceNow->format('Y-m-d H:i:s');
        $ticketNo = (string) ($row['ticket_no'] ?? '');
        $ticketId = (int) ($row['id'] ?? 0);

        $lockSql = $this->buildSingleUseWhereClause($matchedTable);
        $upd = $this->pdo->prepare(
            "UPDATE `{$matchedTable}` SET `csat_rating` = :rating, `csat_comment` = :comment, "
            . "`csat_submitted_at` = :submitted_at WHERE `id` = :id{$lockSql}"
        );
        $upd->execute([
            ':rating' => $rating, ':comment' => $cleanComment, ':submitted_at' => $submittedAt, ':id' => $ticketId,
        ]);
        if ($upd->rowCount() === 0) {
            return [
                'success' => false, 'already_submitted' => true, 'invalid_comment' => false,
                'ticket_no' => $ticketNo !== '' ? $ticketNo : null, 'rating' => $rating, 'comment' => null,
            ];
        }

        if ($ticketId > 0) {
            $this->propagateViaIdentityMap($matchedTable, $ticketId, $rating, $cleanComment, $submittedAt);
        }

        return [
            'success' => true, 'already_submitted' => false, 'invalid_comment' => false,
            'ticket_no' => $ticketNo, 'rating' => $rating, 'comment' => $cleanComment,
        ];
    }

    private function propagateViaIdentityMap(
        string $sourceTable, int $sourceRecordId, int $rating, ?string $comment, string $submittedAt
    ): void {
        $mapTable = AppTier::panel()->coreTable('sync_identity_map');
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $mapTable, 'source_record_id')) {
            return;
        }
        $hdTickets = AppTier::helpdesk()->moduleTable('tickets');
        $crmTickets = AppTier::crm()->moduleTable('tickets');
        $isHelpdesk = $sourceTable === $hdTickets;
        $sourceTier = $isHelpdesk ? 'helpdesk' : 'crm';
        $targetTier = $isHelpdesk ? 'crm' : 'helpdesk';
        $targetTable = $isHelpdesk ? $crmTickets : $hdTickets;
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $targetTable, self::COL_CSAT_SUBMITTED_AT)) {
            return;
        }

        $mapStmt = $this->pdo->prepare(
            'SELECT CASE WHEN `source_tier` = :st1 AND `source_record_id` = :sid1 '
            . 'THEN `target_record_id` ELSE `source_record_id` END AS `mapped_id` '
            . "FROM `{$mapTable}` WHERE `source_module` = 'tickets' AND `target_module` = 'tickets' "
            . 'AND ((`source_tier` = :st2 AND `source_record_id` = :sid2 AND `target_tier` = :tt1) '
            . 'OR (`target_tier` = :st3 AND `target_record_id` = :sid3 AND `source_tier` = :tt2)) LIMIT 1'
        );
        $mapStmt->execute([
            ':st1' => $sourceTier, ':sid1' => $sourceRecordId, ':st2' => $sourceTier, ':sid2' => $sourceRecordId,
            ':tt1' => $targetTier, ':st3' => $sourceTier, ':sid3' => $sourceRecordId, ':tt2' => $targetTier,
        ]);
        $targetId = (int) $mapStmt->fetchColumn();
        if ($targetId <= 0) {
            return;
        }

        $lockSql = $this->buildSingleUseWhereClause($targetTable);
        $this->pdo->prepare(
            "UPDATE `{$targetTable}` SET `csat_rating` = :rating, `csat_comment` = :comment, "
            . "`csat_submitted_at` = :submitted_at WHERE `id` = :target_id{$lockSql}"
        )->execute([
            ':rating' => $rating, ':comment' => $comment, ':submitted_at' => $submittedAt, ':target_id' => $targetId,
        ]);
    }

    private function buildSingleUseWhereClause(string $table): string
    {
        $clauses = [];
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS)) {
            $clauses[] = '`special_access` = 1';
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_CSAT_SUBMITTED_AT)) {
            $clauses[] = "(`csat_submitted_at` IS NULL OR `csat_submitted_at` = '')";
        }

        return $clauses === [] ? '' : ' AND ' . implode(' AND ', $clauses);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{
     *     success: false, already_submitted: true, invalid_comment: false,
     *     ticket_no: string, rating: int, comment: null
     * }
     */
    private function buildAlreadySubmittedResult(array $row): array
    {
        return [
            'success' => false, 'already_submitted' => true, 'invalid_comment' => false,
            'ticket_no' => (string) ($row['ticket_no'] ?? ''),
            'rating' => isset($row[self::COL_CSAT_RATING]) ? (int) $row[self::COL_CSAT_RATING] : 0, 'comment' => null,
        ];
    }

    /**
     * @return array{
     *     success: false, already_submitted: false, invalid_comment: bool,
     *     ticket_no: null, rating: 0, comment: null
     * }
     */
    private function buildFailureResult(bool $invalidComment = false): array
    {
        return [
            'success' => false, 'already_submitted' => false, 'invalid_comment' => $invalidComment,
            'ticket_no' => null, 'rating' => 0, 'comment' => null,
        ];
    }
}
