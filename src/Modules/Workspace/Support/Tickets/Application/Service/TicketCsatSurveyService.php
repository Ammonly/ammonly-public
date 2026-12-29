<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Support\Tickets\Domain\Repository\TicketCsatSurveyRepositoryInterface;
use App\Modules\Workspace\Support\Tickets\Infrastructure\Repository\SqlTicketCsatSurveyRepository;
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

    private TicketCsatSurveyRepositoryInterface $repository;

    public function __construct(
        PDO|TicketCsatSurveyRepositoryInterface $source,
    ) {
        $this->repository = $source instanceof TicketCsatSurveyRepositoryInterface
            ? $source
            : new SqlTicketCsatSurveyRepository($source);
    }

    /**
     * Generates and persists a cryptographic `csat_token` for an active ticket in Workspace.
     */
    public function ensureSurveyToken(string $tableName, int $ticketId, ?DateTimeImmutable $now = null): string
    {
        if (!preg_match('/^\w+$/', $tableName) || $ticketId <= 0) {
            return '';
        }

        return $this->repository->ensureSurveyToken(
            $tableName,
            $ticketId,
            ($now ?? new DateTimeImmutable())->format('Y-m-d H:i:s')
        );
    }

    /** @return array<int, string> */
    public function buildRatingLinks(string $token, string $baseUrl = ''): array
    {
        $prefix = rtrim($baseUrl, '/');
        $links = [];
        for ($star = 1; $star <= 5; $star++) {
            $links[$star] = sprintf('%s/workspace/csat/%s?rating=%d', $prefix, rawurlencode($token), $star);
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
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Ammonly Workspace//CSAT CalDAV VTODO//EN',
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
        foreach (AppTier::cases() as $tier) {
            if ($tier->isControlPlane()) {
                continue;
            }
            $table = $tier->moduleTable('tickets');
            $row = $this->fetchVerifiedRowFromTable($table, $cleanToken, $referenceNow);
            if ($row !== null) {
                return [$table, $row];
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function fetchVerifiedRowFromTable(
        string $table,
        string $cleanToken,
        DateTimeImmutable $referenceNow
    ): ?array {
        $row = $this->repository->findTicketRowByToken($table, $cleanToken);
        if (
            $row === null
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

        $ttlDays = $this->repository->resolveSurveyTtlDays();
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

        $saved = $this->repository->recordSingleUseSubmission(
            $matchedTable,
            $ticketId,
            $rating,
            $cleanComment,
            $submittedAt
        );
        if (!$saved) {
            return [
                'success' => false, 'already_submitted' => true, 'invalid_comment' => false,
                'ticket_no' => $ticketNo !== '' ? $ticketNo : null, 'rating' => $rating, 'comment' => null,
            ];
        }

        return [
            'success' => true, 'already_submitted' => false, 'invalid_comment' => false,
            'ticket_no' => $ticketNo, 'rating' => $rating, 'comment' => $cleanComment,
        ];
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
