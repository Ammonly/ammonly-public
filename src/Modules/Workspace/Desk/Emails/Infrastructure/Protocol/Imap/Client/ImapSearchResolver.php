<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\MimeDecoderService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMimePartDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use DateTimeImmutable;
use Exception;

/**
 * Enterprise IMAP Search, Sorting & UID Resolution Engine.
 */
final readonly class ImapSearchResolver
{
    public function buildSearchCommand(MailSearchCriteriaDto $criteria): string
    {
        $terms = $this->collectCriteriaTerms($criteria);

        return $terms !== [] ? 'UID SEARCH ' . implode(' ', $terms) : 'UID SEARCH ALL';
    }

    /** @return list<string> */
    public function buildSearchSegments(MailSearchCriteriaDto $criteria, bool $utf8Accept = false): array
    {
        if ($utf8Accept || !$this->hasNonAsciiCriteria($criteria)) {
            return [$this->buildSearchCommand($criteria)];
        }

        return $this->buildLiteralCommandSegments('UID SEARCH CHARSET UTF-8', $criteria);
    }

    public function buildSortCommand(MailSearchCriteriaDto $criteria): string
    {
        $key = $this->resolveSortKey($criteria->sortField);
        $reverse = strtolower(trim($criteria->sortDirection)) === 'desc' ? 'REVERSE ' : '';
        $terms = $this->collectCriteriaTerms($criteria);

        return sprintf('UID SORT (%s%s) UTF-8 %s', $reverse, $key, $terms !== [] ? implode(' ', $terms) : 'ALL');
    }

    /** @return list<string> */
    public function buildSortSegments(MailSearchCriteriaDto $criteria, bool $utf8Accept = false): array
    {
        if ($utf8Accept || !$this->hasNonAsciiCriteria($criteria)) {
            return [$this->buildSortCommand($criteria)];
        }
        $key = $this->resolveSortKey($criteria->sortField);
        $reverse = strtolower(trim($criteria->sortDirection)) === 'desc' ? 'REVERSE ' : '';

        return $this->buildLiteralCommandSegments(sprintf('UID SORT (%s%s) UTF-8', $reverse, $key), $criteria);
    }

    public function buildThreadCommand(MailSearchCriteriaDto $criteria, string $algorithm = 'REFS'): string
    {
        $safeAlg = in_array(strtoupper($algorithm), ['REFS', 'REFERENCES', 'ORDEREDSUBJECT'], true)
            ? strtoupper($algorithm)
            : 'REFERENCES';
        $terms = $this->collectCriteriaTerms($criteria);

        return sprintf('UID THREAD %s UTF-8 %s', $safeAlg, $terms !== [] ? implode(' ', $terms) : 'ALL');
    }

    /** @return list<string> */
    public function buildThreadSegments(
        MailSearchCriteriaDto $criteria,
        string $algorithm = 'REFS',
        bool $utf8Accept = false,
    ): array {
        if ($utf8Accept || !$this->hasNonAsciiCriteria($criteria)) {
            return [$this->buildThreadCommand($criteria, $algorithm)];
        }
        $safeAlg = in_array(strtoupper($algorithm), ['REFS', 'REFERENCES', 'ORDEREDSUBJECT'], true)
            ? strtoupper($algorithm)
            : 'REFERENCES';

        return $this->buildLiteralCommandSegments(sprintf('UID THREAD %s UTF-8', $safeAlg), $criteria);
    }

    private function resolveSortKey(string $sortField): string
    {
        return match (strtolower(trim($sortField))) {
            'from'    => 'FROM',
            'subject' => 'SUBJECT',
            'size'    => 'SIZE',
            'arrival' => 'ARRIVAL',
            default   => 'DATE',
        };
    }

    private function hasNonAsciiCriteria(MailSearchCriteriaDto $criteria): bool
    {
        $fields = [
            $criteria->from, $criteria->to, $criteria->cc,
            $criteria->subject, $criteria->body, $criteria->query,
        ];
        foreach ($fields as $v) {
            if ($v !== null && preg_match('/[^\x20-\x7E]/', $v) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function buildLiteralCommandSegments(string $prefix, MailSearchCriteriaDto $criteria): array
    {
        $baseTerms = array_merge($this->buildFlagAndSizeTerms($criteria), $this->buildDateRangeTerms($criteria));
        $current = $prefix . ($baseTerms !== [] ? (' ' . implode(' ', $baseTerms)) : '');
        $segments = [];
        $fieldMap = [
            'FROM' => $criteria->from, 'TO' => $criteria->to, 'CC' => $criteria->cc,
            'SUBJECT' => $criteria->subject, 'BODY' => $criteria->body, 'TEXT' => $criteria->query,
        ];
        foreach ($fieldMap as $imapKey => $val) {
            $clean = str_replace(["\r", "\n", "\0"], ' ', trim((string) $val));
            if ($clean === '') {
                continue;
            }
            if (preg_match('/[^\x20-\x7E]/', $clean) === 1) {
                $segments[] = $current . sprintf(' %s {%d}', $imapKey, strlen($clean));
                $current = $clean;
            } else {
                $current .= sprintf(' %s "%s"', $imapKey, addcslashes($clean, '"\\'));
            }
        }
        $segments[] = $current;

        return $segments;
    }

    /** @return list<string> */
    private function collectCriteriaTerms(MailSearchCriteriaDto $criteria): array
    {
        return array_merge(
            $this->buildFlagAndSizeTerms($criteria),
            $this->buildHeaderAndTextTerms($criteria),
            $this->buildDateRangeTerms($criteria)
        );
    }

    /** @return list<string> */
    private function buildFlagAndSizeTerms(MailSearchCriteriaDto $criteria): array
    {
        $terms = [];
        if ($criteria->isUnreadOnly) {
            $terms[] = 'UNSEEN';
        }
        if ($criteria->isFlaggedOnly) {
            $terms[] = 'FLAGGED';
        }
        if ($criteria->isAnsweredOnly) {
            $terms[] = 'ANSWERED';
        }
        if ($criteria->hasAttachmentsOnly) {
            $terms[] = 'HEADER Content-Type "multipart/mixed"';
        }
        if ($criteria->minSizeKb !== null && $criteria->minSizeKb > 0) {
            $terms[] = sprintf('LARGER %d', $criteria->minSizeKb * 1024);
        }
        if ($criteria->maxSizeKb !== null && $criteria->maxSizeKb > 0) {
            $terms[] = sprintf('SMALLER %d', $criteria->maxSizeKb * 1024);
        }

        return $terms;
    }

    /** @return list<string> */
    private function buildHeaderAndTextTerms(MailSearchCriteriaDto $criteria): array
    {
        $terms = [];
        $fieldMap = [
            'FROM' => $criteria->from, 'TO' => $criteria->to, 'CC' => $criteria->cc,
            'SUBJECT' => $criteria->subject, 'BODY' => $criteria->body, 'TEXT' => $criteria->query,
        ];
        foreach ($fieldMap as $imapKey => $val) {
            if ($val !== null && trim($val) !== '') {
                $terms[] = sprintf('%s "%s"', $imapKey, $this->escapeAtom($val));
            }
        }

        return $terms;
    }

    /** @return list<string> */
    private function buildDateRangeTerms(MailSearchCriteriaDto $criteria): array
    {
        $terms = [];
        $since = $this->normalizeImapDate($criteria->sinceDate, false);
        if ($since !== null) {
            $terms[] = 'SINCE ' . $since;
        }
        $before = $this->normalizeImapDate($criteria->beforeDate, true);
        if ($before !== null) {
            $terms[] = 'BEFORE ' . $before;
        }

        return $terms;
    }

    private function escapeAtom(string $raw): string
    {
        $clean = str_replace(["\r", "\n", "\0"], ' ', trim($raw));

        return addcslashes($clean, '"\\');
    }

    private function normalizeImapDate(?string $rawDate, bool $inclusiveEnd): ?string
    {
        $trimmed = trim((string) $rawDate);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^\d{1,2}-[A-Za-z]{3}-\d{4}$/', $trimmed) === 1) {
            $parsedImap = DateTimeImmutable::createFromFormat('!j-M-Y', $trimmed);
            $errors = DateTimeImmutable::getLastErrors();
            $isClean = $parsedImap !== false
                && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));

            return $isClean ? $parsedImap->format('d-M-Y') : null;
        }

        $normalized = null;
        try {
            $dt = new DateTimeImmutable($trimmed);
            if ($inclusiveEnd && preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
                $dt = $dt->modify('+1 day');
            }
            $normalized = $dt->format('d-M-Y');
        } catch (Exception $e) {
            error_log('[ImapSearchResolver] Invalid date criterion: ' . $e->getMessage());
        }

        return $normalized;
    }

    /**
     * Extracts UIDs from `* SEARCH`, `* SORT`, or `* THREAD` responses.
     *
     * @param array<string> $searchLines
     * @return array<string>
     */
    public function resolveSearchUids(array $searchLines, string $sortDirection): array
    {
        $sortLine = array_find($searchLines, static fn(string $l): bool => str_starts_with($l, '* SORT'));
        if ($sortLine !== null) {
            $parts = explode(' ', trim($sortLine));
            array_shift($parts);
            array_shift($parts);

            return array_values(array_filter($parts));
        }

        $threadLine = array_find($searchLines, static fn(string $l): bool => str_starts_with($l, '* THREAD'));
        if ($threadLine !== null) {
            preg_match_all('/\b(\d+)\b/', substr($threadLine, 8), $m);
            $threadUids = $m[1] ?? [];
            return strtolower($sortDirection) === 'desc' ? array_reverse($threadUids) : $threadUids;
        }

        $uids = [];
        $searchLine = array_find($searchLines, static fn(string $l): bool => str_starts_with($l, '* SEARCH'));
        if ($searchLine !== null) {
            $parts = explode(' ', trim($searchLine));
            array_shift($parts);
            array_shift($parts);
            $uids = array_values(array_filter($parts));
        }

        if (strtolower($sortDirection) === 'desc') {
            rsort($uids, SORT_NUMERIC);
        } else {
            sort($uids, SORT_NUMERIC);
        }

        return $uids;
    }

    /**
     * @param array<MailMessageSummaryDto> $messages
     * @return array<MailMessageSummaryDto>
     */
    public function sortMessages(array $messages, string $sortField, string $sortDirection): array
    {
        $field = strtolower(trim($sortField));
        $mult = strtolower($sortDirection) === 'asc' ? 1 : -1;
        if ($field === '' || $field === 'date' || count($messages) <= 1) {
            if ($field === 'date' && count($messages) > 1) {
                usort(
                    $messages,
                    static fn(MailMessageSummaryDto $a, MailMessageSummaryDto $b): int =>
                        ($a->dateTimestamp <=> $b->dateTimestamp) * $mult
                );
            }
            return $messages;
        }

        usort(
            $messages,
            static function (MailMessageSummaryDto $a, MailMessageSummaryDto $b) use ($field, $mult): int {
                $cmp = match ($field) {
                    'from'    => strcasecmp($a->fromName ?: $a->fromEmail, $b->fromName ?: $b->fromEmail),
                    'subject' => strcasecmp($a->subject, $b->subject),
                    'size'    => $a->size <=> $b->size,
                    default   => $a->dateTimestamp <=> $b->dateTimestamp,
                };
                return $cmp * $mult;
            }
        );

        return $messages;
    }

    /**
     * @param array<string> $fetchLines
     * @param array<string> $pageUids
     * @return array<MailMessageSummaryDto>
     */
    public function parseFetchBlocks(
        array $fetchLines,
        string $folderPath,
        array $pageUids,
        ?ImapResponseParser $responseParser = null
    ): array {
        $parser = $responseParser ?? new ImapResponseParser(new MimeDecoderService());
        $messages = [];
        $currentBlock = '';
        foreach ($fetchLines as $line) {
            if (preg_match('/^\*\s+\d+\s+FETCH\b/i', $line)) {
                $summary = $currentBlock !== '' ? $parser->parseFetchSummary($folderPath, $currentBlock) : null;
                if ($summary !== null) {
                    $messages[] = $summary;
                }
                $currentBlock = $line;
            } else {
                $currentBlock .= "\n" . $line;
            }
        }
        if ($currentBlock !== '' && ($summary = $parser->parseFetchSummary($folderPath, $currentBlock)) !== null) {
            $messages[] = $summary;
        }

        $uidOrderMap = array_flip($pageUids);
        usort(
            $messages,
            static fn(MailMessageSummaryDto $a, MailMessageSummaryDto $b): int =>
                ($uidOrderMap[$a->uid] ?? 0) <=> ($uidOrderMap[$b->uid] ?? 0)
        );

        return $messages;
    }

    /**
     * @param array<string|int> $uids
     * @return array<string>
     */
    public function sanitizeUids(array $uids): array
    {
        $clean = [];
        foreach ($uids as $uid) {
            $str = (string) $uid;
            if (ctype_digit($str) && (int) $str > 0) {
                $clean[] = $str;
            }
        }
        return array_values(array_unique($clean));
    }

    /** @param array<string> $lines */
    public function cleanRawMessageLines(array $lines): string
    {
        return (new ImapMimePartResponseParser())->cleanRawMessageLines($lines);
    }

    /** @param array<string> $lines */
    public function parseMimePartFetchLines(
        array $lines,
        string $partId,
        ?MimeDecoderService $decoder = null
    ): MailMimePartDto {
        return (new ImapMimePartResponseParser())->parseMimePartFetchLines($lines, $partId, $decoder);
    }
}
