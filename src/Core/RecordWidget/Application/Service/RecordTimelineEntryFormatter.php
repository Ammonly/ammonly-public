<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Projects raw database rows into XSS-safe, compact 360° Timeline entries (`comment`, `calendar`,
 * `checklist`, `email`, `document`, `audit`) with structured relative dates, read-watermark
 * timestamps (`activity_recorded_at`), and contextual hover-action metadata.
 */
final readonly class RecordTimelineEntryFormatter
{
    private const int SNIPPET_MAX_CHARS = 240;
    private const int PREVIEW_MAX_CHARS = 2500;

    private RelativeTimelineDateFormatter $dateFormatter;
    private RecordTimelineAuditEntryFormatter $auditFormatter;

    public function __construct(
        ?RelativeTimelineDateFormatter $dateFormatter = null,
        ?RecordTimelineAuditEntryFormatter $auditFormatter = null,
    ) {
        $this->dateFormatter = $dateFormatter ?? new RelativeTimelineDateFormatter();
        $this->auditFormatter = $auditFormatter ?? new RecordTimelineAuditEntryFormatter($this->dateFormatter);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function formatComment(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        $pin = ((int) ($row['is_pinned'] ?? 0) === 1);
        $rawPlain = $this->extractPlainText((string) ($row['content'] ?? ''), self::PREVIEW_MAX_CHARS);
        [$docRefLabel, $cleanPlain] = $this->extractLeadingDocumentRef($rawPlain);
        $snippet = $this->truncateText($cleanPlain, self::SNIPPET_MAX_CHARS);
        $created = trim((string) ($row['created_at'] ?? ''));
        $updated = trim((string) ($row['updated_at'] ?? ''));
        $authorId = (int) ($row['created_by'] ?? $row['owner'] ?? 0);

        return [
            'id'                   => 'comment:' . $id,
            'raw_id'               => $id,
            'type'                 => 'comment',
            'icon'                 => $pin ? 'bi-pin-angle-fill' : 'bi-chat-left-text-fill',
            'badge_color'          => $pin ? 'warning' : 'primary',
            'title'                => $pin ? 'Pinned Note' : 'Note',
            'summary'              => $cleanPlain,
            'snippet'              => $snippet,
            'preview_body'         => $rawPlain,
            'doc_ref_label'        => $docRefLabel,
            'is_pinned'            => $pin,
            'can_edit_entry'       => !empty($row['_can_edit_entry']),
            'author_id'            => $authorId,
            'created_by_id'        => $authorId,
            'occurred_at'          => $created,
            'activity_recorded_at' => $this->maxTimestamp($created, $updated),
            'date_desc'            => $this->dateFormatter->describe($created),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function formatCalendar(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        $status = trim((string) ($row['status'] ?? 'open'));
        $eventType = trim((string) ($row['event_type'] ?? 'task'));
        $priority = trim((string) ($row['priority'] ?? ''));
        $done = in_array(strtolower($status), ['completed', 'closed', 'cancelled', 'canceled'], true);
        $start = trim((string) ($row['start_date'] ?? ''));
        $end = trim((string) ($row['end_date'] ?? ''));
        $isAllDay = ((int) ($row['is_all_day'] ?? 0) === 1);
        $location = trim((string) ($row['location'] ?? ''));
        $plainDesc = $this->extractPlainText((string) ($row['description'] ?? ''), self::PREVIEW_MAX_CHARS);
        $created = trim((string) ($row['created_at'] ?? ''));
        $updated = trim((string) ($row['updated_at'] ?? ''));
        $occurred = $start !== '' ? $start : $created;
        $dateDesc = $this->dateFormatter->describe($occurred, $end, $isAllDay, null, !$done && $start !== '');
        $badgeColor = 'warning';
        if ($done) {
            $badgeColor = 'success';
        } elseif ($dateDesc['is_overdue']) {
            $badgeColor = 'danger';
        }

        $customIcon = TimelinePicklistIconResolver::normalizeTimelineIcon((string) ($row['_type_icon'] ?? ''));

        return [
            'id'                   => 'calendar:' . $id,
            'raw_id'               => $id,
            'type'                 => 'calendar',
            'sub_type'             => '',
            'icon'                 => $customIcon !== '' ? $customIcon : $this->resolveCalendarIcon($eventType),
            'badge_color'          => $badgeColor,
            'title'                => trim((string) ($row['subject'] ?? '')) ?: 'Activity',
            'summary'              => trim($eventType . ' · ' . $status),
            'event_type'           => $eventType,
            'status_code'          => $status,
            'priority'             => $priority,
            'is_completed'         => $done,
            'is_all_day'           => $isAllDay,
            'start_date_raw'       => substr($start, 0, 16),
            'end_date_raw'         => substr($end, 0, 16),
            'date_range'           => $this->formatDateRange($start, $end),
            'location'             => $location,
            'snippet'              => $this->truncateText($plainDesc, self::SNIPPET_MAX_CHARS),
            'preview_body'         => $plainDesc,
            'record_url'           => $id > 0 ? ('/calendar/' . $id) : '',
            'is_pinned'            => false,
            'can_edit_entry'       => !empty($row['_can_edit_entry']),
            'author_id'            => (int) ($row['owner'] ?? 0),
            'created_by_id'        => (int) ($row['created_by'] ?? $row['owner'] ?? 0),
            'occurred_at'          => $occurred,
            'activity_recorded_at' => $this->maxTimestamp($created !== '' ? $created : $occurred, $updated),
            'date_desc'            => $dateDesc,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function formatChecklist(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        $done = ((int) ($row['is_completed'] ?? 0) === 1);
        $note = $this->extractPlainText((string) ($row['completion_note'] ?? ''), self::PREVIEW_MAX_CHARS);
        $occurred = trim((string) ($row['completed_at'] ?? $row['updated_at'] ?? ''));
        $authorId = (int) ($row['completed_by'] ?? 0);
        $fallbackSummary = $done ? 'Step completed' : 'Step reopened';

        return [
            'id'                   => 'checklist:' . $id,
            'raw_id'               => $id,
            'type'                 => 'checklist',
            'icon'                 => $done ? 'bi-check2-square' : 'bi-arrow-counterclockwise',
            'badge_color'          => $done ? 'teal' : 'secondary',
            'title'                => (string) ($row['item_title_snapshot'] ?? 'Checklist Step'),
            'summary'              => $note !== '' ? $note : $fallbackSummary,
            'snippet'              => $this->truncateText($note, self::SNIPPET_MAX_CHARS),
            'preview_body'         => $note,
            'is_completed'         => $done,
            'is_pinned'            => false,
            'can_edit_entry'       => false,
            'author_id'            => $authorId,
            'created_by_id'        => $authorId,
            'occurred_at'          => $occurred,
            'activity_recorded_at' => $this->maxTimestamp($occurred, trim((string) ($row['updated_at'] ?? ''))),
            'date_desc'            => $this->dateFormatter->describe($occurred),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function formatEmail(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        $fromEmail = trim((string) ($row['from_email'] ?? ''));
        $fromName = trim((string) ($row['from_name'] ?? ''));
        $fromLabel = $this->formatSenderLabel($fromName, $fromEmail);
        $toLabel = trim((string) ($row['to_email'] ?? ''));
        $ccLabel = trim((string) ($row['cc_email'] ?? $row['cc'] ?? ''));
        $direction = strtolower(trim((string) ($row['direction'] ?? '')));
        $rawBody = trim((string) ($row['body_text'] ?? '')) ?: (string) ($row['body_html'] ?? '');
        $plainBody = $this->extractPlainText($rawBody, self::PREVIEW_MAX_CHARS);
        $dt = trim((string) ($row['dt'] ?? $row['created_at'] ?? ''));
        $created = trim((string) ($row['created_at'] ?? $dt));
        $authorId = (int) ($row['created_by'] ?? $row['owner'] ?? 0);
        $customIcon = TimelinePicklistIconResolver::normalizeTimelineIcon((string) ($row['_type_icon'] ?? ''));
        $defaultIcon = $direction === 'outbound' ? 'bi-envelope-arrow-up' : 'bi-envelope-arrow-down';

        return [
            'id'                   => 'email:' . $id,
            'raw_id'               => $id,
            'type'                 => 'email',
            'icon'                 => $customIcon !== '' ? $customIcon : $defaultIcon,
            'badge_color'          => 'azure',
            'title'                => trim((string) ($row['subject'] ?? '')) ?: 'Email Message',
            'summary'              => $fromEmail,
            'from_email'           => $fromEmail,
            'from_name'            => $fromName,
            'from_label'           => $fromLabel,
            'to_label'             => $toLabel,
            'cc_label'             => $ccLabel,
            'direction'            => $direction,
            'message_id'           => trim((string) ($row['message_id'] ?? '')),
            'attachments_count'    => max(
                0,
                (int) ($row['attachments_count'] ?? ((int) ($row['has_attachments'] ?? 0) > 0 ? 1 : 0))
            ),
            'snippet'              => $this->truncateText($plainBody, self::SNIPPET_MAX_CHARS),
            'preview_body'         => $plainBody,
            'record_url'           => $id > 0 ? ('/emails/' . $id) : '',
            'is_pinned'            => false,
            'can_edit_entry'       => false,
            'author_id'            => (int) ($row['owner'] ?? 0),
            'created_by_id'        => $authorId,
            'occurred_at'          => $dt,
            'activity_recorded_at' => $this->maxTimestamp($dt, $created),
            'date_desc'            => $this->dateFormatter->describe($dt),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function formatDocument(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        $ext = strtoupper(trim((string) ($row['extension'] ?? '')));
        $version = trim((string) ($row['current_version'] ?? ''));
        $docType = trim((string) ($row['document_type'] ?? ''));
        $docStatus = trim((string) ($row['document_status'] ?? ''));
        $linkUrl = trim((string) ($row['link_url'] ?? ''));
        $expiryDate = substr(trim((string) ($row['expiry_date'] ?? '')), 0, 10);
        $plainDesc = $this->extractPlainText((string) ($row['description'] ?? ''), self::PREVIEW_MAX_CHARS);
        $verBadge = $version !== '' ? ('v' . ltrim($version, 'vV')) : '';
        $created = trim((string) ($row['created_at'] ?? ''));
        $updated = trim((string) ($row['updated_at'] ?? ''));
        $occurred = $created !== '' ? $created : $updated;
        $authorId = (int) ($row['created_by'] ?? $row['owner'] ?? 0);
        $customIcon = TimelinePicklistIconResolver::normalizeTimelineIcon((string) ($row['_type_icon'] ?? ''));

        return [
            'id'                   => 'document:' . $id,
            'raw_id'               => $id,
            'type'                 => 'document',
            'icon'                 => $customIcon !== ''
                ? $customIcon
                : $this->resolveDocumentFallbackIcon($docType, $ext),
            'badge_color'          => 'purple',
            'title'                => trim((string) ($row['document_name'] ?? '')) ?: ('Document #' . $id),
            'summary'              => implode(' · ', array_values(array_filter([$ext, $verBadge, $docStatus]))),
            'doc_extension'        => $ext,
            'doc_version'          => $version,
            'doc_type'             => $docType,
            'doc_status'           => $docStatus,
            'link_url'             => $linkUrl,
            'expiry_date'          => $expiryDate !== '0000-00-00' ? $expiryDate : '',
            'snippet'              => $this->truncateText($plainDesc, self::SNIPPET_MAX_CHARS),
            'preview_body'         => $plainDesc,
            'record_url'           => $id > 0 ? ('/documents/' . $id) : '',
            'is_pinned'            => false,
            'can_edit_entry'       => !empty($row['_can_edit_entry']),
            'author_id'            => $authorId,
            'created_by_id'        => $authorId,
            'occurred_at'          => $occurred,
            'activity_recorded_at' => $this->maxTimestamp($created, $updated),
            'date_desc'            => $this->dateFormatter->describe($occurred),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function formatAudit(array $row): array
    {
        return $this->auditFormatter->format($row, $this->extractPlainText(...));
    }

    /** Strips `<style>` / `<script>` blocks and HTML tags, decoding entities into clean plain text. */
    public function extractPlainText(string $raw, int $maxChars = self::PREVIEW_MAX_CHARS): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        $withoutBlocks = (string) preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', ' ', $trimmed);
        $withBreaks = (string) preg_replace('#<(br\s*/?|/p|/div|/li|/tr|/h[1-6])>#i', "\n", $withoutBlocks);
        $decoded = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = (string) preg_replace("/[ \t]+/u", ' ', str_replace(["\r\n", "\r"], "\n", $decoded));
        $collapsed = trim((string) preg_replace("/\n{2,}/u", "\n", $normalized));

        return $this->truncateText($collapsed, $maxChars);
    }

    /** @return array{0: string, 1: string} */
    private function extractLeadingDocumentRef(string $plain): array
    {
        if (preg_match('/^\[(?:Doc|Document|Dokument):\s*([^\]]{1,120})\]\s*(.*)$/su', $plain, $m) === 1) {
            return [trim($m[1]), trim($m[2]) !== '' ? trim($m[2]) : $plain];
        }

        return ['', $plain];
    }

    private function maxTimestamp(string $a, string $b): string
    {
        if ($a === '') {
            return $b;
        }

        return ($b !== '' && strcmp($b, $a) > 0) ? $b : $a;
    }

    private function formatSenderLabel(string $fromName, string $fromEmail): string
    {
        if ($fromName !== '' && $fromEmail !== '' && $fromName !== $fromEmail) {
            return $fromName . ' <' . $fromEmail . '>';
        }

        return $fromName !== '' ? $fromName : $fromEmail;
    }

    private function truncateText(string $text, int $maxChars): string
    {
        return ($text === '' || mb_strlen($text, 'UTF-8') <= $maxChars)
            ? $text
            : (rtrim(mb_substr($text, 0, $maxChars - 1, 'UTF-8')) . '…');
    }

    private function formatDateRange(string $start, string $end): string
    {
        $s = substr($start, 0, 16);
        $e = substr($end, 0, 16);
        if ($s === '' || $e === '' || $s === $e) {
            return $s;
        }

        return substr($s, 0, 10) === substr($e, 0, 10) ? ($s . ' – ' . substr($e, 11, 5)) : ($s . ' – ' . $e);
    }

    private function resolveCalendarIcon(string $eventType): string
    {
        return match (strtolower($eventType)) {
            'call', 'phone' => 'bi-telephone',
            'meeting'       => 'bi-people',
            'task'          => 'bi-check2-square',
            'presentation'  => 'bi-display',
            'review'        => 'bi-clipboard-check',
            default         => 'bi-calendar-event',
        };
    }

    private function resolveDocumentFallbackIcon(string $docType, string $ext): string
    {
        return match (strtolower($docType)) {
            'internal' => 'bi-file-earmark-lock',
            'external' => 'bi-file-earmark-arrow-up',
            'link'     => 'bi-link-45deg',
            default    => $this->resolveDocumentIcon($ext),
        };
    }

    private function resolveDocumentIcon(string $ext): string
    {
        return match ($ext) {
            'PDF'                               => 'bi-file-earmark-pdf-fill',
            'XLS', 'XLSX', 'CSV'                => 'bi-file-earmark-spreadsheet-fill',
            'DOC', 'DOCX', 'ODT'                => 'bi-file-earmark-word-fill',
            'PNG', 'JPG', 'JPEG', 'WEBP', 'SVG' => 'bi-file-earmark-image-fill',
            'ZIP', '7Z', 'TAR', 'GZ'            => 'bi-file-earmark-zip-fill',
            default                             => 'bi-file-earmark-richtext-fill',
        };
    }
}
