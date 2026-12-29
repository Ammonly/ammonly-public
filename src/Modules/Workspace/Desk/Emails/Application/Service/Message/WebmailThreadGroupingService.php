<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Message;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;

/**
 * Conversation Thread Grouping Service for Webmail Message Lists.
 *
 * Groups messages belonging to the same RFC 5322 thread (via Message-ID, In-Reply-To,
 * References, and normalized conversation subject) into expandable root summaries.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Message
 */
final readonly class WebmailThreadGroupingService
{
    /**
     * Groups flat ordered message summaries into threaded conversation roots.
     *
     * @param array<int, MailMessageSummaryDto> $messages
     * @return array<int, MailMessageSummaryDto>
     */
    public function groupIntoThreads(array $messages): array
    {
        if (count($messages) <= 1) {
            return $messages;
        }

        /** @var array<string, string> $tokenToGroupKey */
        $tokenToGroupKey = [];
        /** @var array<string, string> $firstByNormSubj */
        $firstByNormSubj = [];
        /** @var array<string, string> $replySubjToGroupKey */
        $replySubjToGroupKey = [];
        /** @var array<string, list<MailMessageSummaryDto>> $groups */
        $groups = [];

        foreach ($messages as $index => $msg) {
            [$midTokens, $normSubj, $isReplyOrFwd] = $this->extractThreadSignals($msg);
            $matchedKeys = $this->collectMatchedGroupKeys(
                $midTokens,
                $normSubj,
                $isReplyOrFwd,
                $tokenToGroupKey,
                $firstByNormSubj,
                $replySubjToGroupKey
            );

            $groupKey = $this->mergeMatchedGroups(
                $matchedKeys,
                'thread_' . $index . '_' . $msg->uid,
                $groups,
                $tokenToGroupKey,
                $firstByNormSubj,
                $replySubjToGroupKey
            );

            $this->registerMessageGroup(
                $groupKey,
                $midTokens,
                $normSubj,
                $isReplyOrFwd,
                $tokenToGroupKey,
                $firstByNormSubj,
                $replySubjToGroupKey
            );
            $groups[$groupKey][] = $msg;
        }

        return array_map($this->buildThreadSummary(...), array_values($groups));
    }

    /**
     * @param list<string>          $midTokens
     * @param array<string, string> $tokenToGroupKey
     * @param array<string, string> $firstByNormSubj
     * @param array<string, string> $replySubjToGroupKey
     * @return list<string>
     */
    private function collectMatchedGroupKeys(
        array $midTokens,
        string $normSubj,
        bool $isReplyOrFwd,
        array $tokenToGroupKey,
        array $firstByNormSubj,
        array $replySubjToGroupKey
    ): array {
        $matched = [];
        foreach ($midTokens as $token) {
            if (isset($tokenToGroupKey[$token])) {
                $matched[$tokenToGroupKey[$token]] = true;
            }
        }
        if ($normSubj !== '') {
            $subjKey = $isReplyOrFwd
                ? ($firstByNormSubj[$normSubj] ?? $replySubjToGroupKey[$normSubj] ?? null)
                : ($replySubjToGroupKey[$normSubj] ?? null);
            if ($subjKey !== null) {
                $matched[$subjKey] = true;
            }
        }

        return array_keys($matched);
    }

    /**
     * @param list<string>          $midTokens
     * @param array<string, string> $tokenToGroupKey
     * @param array<string, string> $firstByNormSubj
     * @param array<string, string> $replySubjToGroupKey
     */
    private function registerMessageGroup(
        string $groupKey,
        array $midTokens,
        string $normSubj,
        bool $isReplyOrFwd,
        array &$tokenToGroupKey,
        array &$firstByNormSubj,
        array &$replySubjToGroupKey
    ): void {
        foreach ($midTokens as $token) {
            $tokenToGroupKey[$token] = $groupKey;
        }
        if ($normSubj !== '') {
            $firstByNormSubj[$normSubj] ??= $groupKey;
            if ($isReplyOrFwd) {
                $replySubjToGroupKey[$normSubj] = $groupKey;
            }
        }
    }

    /**
     * @param list<string>                               $matchedKeys
     * @param array<string, list<MailMessageSummaryDto>> $groups
     * @param array<string, string>                      $tokenToGroupKey
     * @param array<string, string>                      $firstByNormSubj
     * @param array<string, string>                      $replySubjToGroupKey
     */
    private function mergeMatchedGroups(
        array $matchedKeys,
        string $fallbackKey,
        array &$groups,
        array &$tokenToGroupKey,
        array &$firstByNormSubj,
        array &$replySubjToGroupKey
    ): string {
        if ($matchedKeys === []) {
            return $fallbackKey;
        }
        $primary = $matchedKeys[0];
        foreach (array_slice($matchedKeys, 1) as $secondary) {
            if ($secondary !== $primary && isset($groups[$secondary])) {
                $groups[$primary] = array_merge($groups[$primary] ?? [], $groups[$secondary]);
                unset($groups[$secondary]);
                $this->reassignGroupKey($tokenToGroupKey, $secondary, $primary);
                $this->reassignGroupKey($firstByNormSubj, $secondary, $primary);
                $this->reassignGroupKey($replySubjToGroupKey, $secondary, $primary);
            }
        }

        return $primary;
    }

    /** @param array<string, string> $map */
    private function reassignGroupKey(array &$map, string $from, string $to): void
    {
        foreach ($map as $key => $val) {
            if ($val === $from) {
                $map[$key] = $to;
            }
        }
    }

    /**
     * Normalizes an email subject by stripping reply/forward prefixes in EN/PL/DE.
     */
    public function normalizeSubject(string $subject): string
    {
        $clean = trim($subject);
        $prefixPattern = '/^\s*(?:re|fwd?|odp|pd|aw|wg|sv|vs)\s*(?:\[\d+\])?\s*:\s*/iu';
        while (preg_match($prefixPattern, $clean, $m) === 1) {
            $clean = substr($clean, strlen($m[0]));
        }
        $collapsed = preg_replace('/\s+/u', ' ', trim($clean)) ?? trim($clean);

        return mb_strtolower($collapsed, 'UTF-8');
    }

    /**
     * @return array{0: list<string>, 1: string, 2: bool}
     */
    private function extractThreadSignals(MailMessageSummaryDto $msg): array
    {
        $tokens = [];
        if ($msg->messageId !== null && $msg->messageId !== '') {
            $tokens[] = 'mid:' . strtolower(trim($msg->messageId));
        }
        if ($msg->inReplyTo !== null && $msg->inReplyTo !== '') {
            $tokens[] = 'mid:' . strtolower(trim($msg->inReplyTo));
        }
        foreach ($msg->references as $ref) {
            $trimmed = strtolower(trim((string) $ref));
            if ($trimmed !== '') {
                $tokens[] = 'mid:' . $trimmed;
            }
        }

        $isReplyOrFwd = preg_match('/^\s*(?:re|fw|fwd|odp|pd|aw|wg|sv|vs)\s*(?:\[\d+\])?\s*:/iu', $msg->subject) === 1
            || ($msg->inReplyTo !== null && $msg->inReplyTo !== '')
            || $msg->references !== [];
        $normSubj = $this->normalizeSubject($msg->subject);
        if ($normSubj === '(no subject)') {
            $normSubj = '';
        }

        return [array_values(array_unique($tokens)), $normSubj, $isReplyOrFwd];
    }

    /**
     * @param list<MailMessageSummaryDto> $groupMessages
     */
    private function buildThreadSummary(array $groupMessages): MailMessageSummaryDto
    {
        if (count($groupMessages) === 1) {
            return $groupMessages[0];
        }

        $lead = $groupMessages[0];
        $anyUnseen = false;
        $anyFlagged = false;
        $anyAnswered = false;
        $anyAttachments = false;
        $highestPriority = 3;

        foreach ($groupMessages as $item) {
            if ($item->dateTimestamp > $lead->dateTimestamp) {
                $lead = $item;
            }
            if (!$item->isSeen) {
                $anyUnseen = true;
            }
            if ($item->isFlagged) {
                $anyFlagged = true;
            }
            if ($item->isAnswered) {
                $anyAnswered = true;
            }
            if ($item->hasAttachments) {
                $anyAttachments = true;
            }
            if ($item->priority < $highestPriority) {
                $highestPriority = $item->priority;
            }
        }

        $chronological = $groupMessages;
        usort(
            $chronological,
            static fn(MailMessageSummaryDto $a, MailMessageSummaryDto $b): int =>
                $a->dateTimestamp <=> $b->dateTimestamp
        );

        return new MailMessageSummaryDto(
            uid: $lead->uid,
            messageId: $lead->messageId,
            subject: $lead->subject,
            fromName: $lead->fromName,
            fromEmail: $lead->fromEmail,
            to: $lead->to,
            cc: $lead->cc,
            date: $lead->date,
            dateTimestamp: $lead->dateTimestamp,
            size: $lead->size,
            isSeen: !$anyUnseen,
            isFlagged: $anyFlagged,
            isAnswered: $anyAnswered,
            isDraft: $lead->isDraft,
            hasAttachments: $anyAttachments,
            snippet: $lead->snippet,
            folder: $lead->folder,
            keywords: $lead->keywords,
            dateRelative: $lead->dateRelative,
            dateFull: $lead->dateFull,
            inReplyTo: $lead->inReplyTo,
            references: $lead->references,
            priority: $highestPriority,
            threadCount: count($groupMessages),
            threadMessages: $chronological
        );
    }
}
