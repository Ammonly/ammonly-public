<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Service for formatting email dates into human-readable relative and localized representations.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
final readonly class MailDateFormatService
{
    public const string DEFAULT_TIMEZONE = 'UTC';

    /**
     * Formats timestamp into humanized relative time string in English.
     *
     * @param int $timestamp Unix epoch in seconds.
     * @param int|null $now Reference timestamp (defaults to current time).
     * @return string Humanized relative time string.
     */
    public function formatRelativeDate(int $timestamp, ?int $now = null): string
    {
        if ($timestamp <= 0) {
            return '';
        }

        $now ??= time();
        $diff = $now - $timestamp;

        return match (true) {
            $diff < 60    => 'just now',
            $diff < 3600  => max(1, (int) floor($diff / 60)) . ' min ago',
            $diff < 86400 => (int) floor($diff / 3600) === 1
                ? '1 hour ago'
                : (int) floor($diff / 3600) . ' hours ago',
            default       => $this->formatOlderDate($timestamp, $diff, $now),
        };
    }

    /**
     * Formats timestamp older than 24 hours into localized date string.
     *
     * @param int $timestamp Unix timestamp.
     * @param int $diff Seconds elapsed since timestamp.
     * @param int $now Current reference timestamp.
     * @return string Formatted older date.
     */
    private function formatOlderDate(int $timestamp, int $diff, int $now): string
    {
        $days = (int) floor($diff / 86400);
        if ($days === 1) {
            return 'yesterday';
        }
        if ($days < 7) {
            return $days . ' days ago';
        }

        $currentYear = (int) date('Y', $now);
        $msgYear = (int) date('Y', $timestamp);
        $result = date('Y-m-d', $timestamp);
        if ($currentYear === $msgYear) {
            $msgDay = (int) date('j', $timestamp);
            $monthShort = date('M', $timestamp);
            $result = $msgDay . ' ' . $monthShort;
        }

        return $result;
    }

    /**
     * Formats timestamp into precise full date string localized to user timezone.
     *
     * @param int $timestamp Unix epoch in seconds.
     * @param string $timezone IANA timezone identifier.
     * @return string Formatted full date string.
     */
    public function formatFullDate(int $timestamp, string $timezone = self::DEFAULT_TIMEZONE): string
    {
        if ($timestamp <= 0) {
            return '';
        }

        try {
            $tz = new DateTimeZone($timezone);
        } catch (Exception) {
            $tz = new DateTimeZone(self::DEFAULT_TIMEZONE);
        }

        $dt = (new DateTimeImmutable('@' . $timestamp))->setTimezone($tz);
        $day = (int) $dt->format('j');
        $monthName = $dt->format('F');
        $year = $dt->format('Y');
        $time = $dt->format('H:i:s');

        return sprintf('%d %s %s, %s', $day, $monthName, $year, $time);
    }

    /**
     * Enriches summary DTO with relative and user-timezone full date strings.
     *
     * @param MailMessageSummaryDto $summary Summary DTO.
     * @param string $timezone User timezone.
     * @return MailMessageSummaryDto Enriched DTO copy.
     */
    public function enrichSummary(
        MailMessageSummaryDto $summary,
        string $timezone = self::DEFAULT_TIMEZONE
    ): MailMessageSummaryDto {
        $timestamp = $summary->dateTimestamp > 0 ? $summary->dateTimestamp : (int) strtotime($summary->date);
        $dateRelative = $this->formatRelativeDate($timestamp);
        $dateFull = $this->formatFullDate($timestamp, $timezone);

        return new MailMessageSummaryDto(
            uid: $summary->uid,
            messageId: $summary->messageId,
            subject: $summary->subject,
            fromName: $summary->fromName,
            fromEmail: $summary->fromEmail,
            to: $summary->to,
            cc: $summary->cc,
            date: $summary->date,
            dateTimestamp: $timestamp,
            size: $summary->size,
            isSeen: $summary->isSeen,
            isFlagged: $summary->isFlagged,
            isAnswered: $summary->isAnswered,
            isDraft: $summary->isDraft,
            hasAttachments: $summary->hasAttachments,
            snippet: $summary->snippet,
            folder: $summary->folder,
            keywords: $summary->keywords,
            dateRelative: $dateRelative,
            dateFull: $dateFull,
            inReplyTo: $summary->inReplyTo,
            references: $summary->references,
            priority: $summary->priority,
            threadCount: $summary->threadCount,
            threadMessages: $summary->threadMessages
        );
    }
}
