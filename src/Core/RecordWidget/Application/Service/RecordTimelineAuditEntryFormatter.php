<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\AuditDataSanitizer;

/**
 * Formats single or grouped field-level audit rows into XSS-safe, locale-neutral
 * 360° Timeline `audit` entry descriptors with sanitized diff previews.
 */
final readonly class RecordTimelineAuditEntryFormatter
{
    private const int AUDIT_VALUE_MAX_CHARS = 120;

    private RelativeTimelineDateFormatter $dateFormatter;
    private AuditDataSanitizer $sanitizer;

    public function __construct(
        ?RelativeTimelineDateFormatter $dateFormatter = null,
        ?AuditDataSanitizer $sanitizer = null,
    ) {
        $this->dateFormatter = $dateFormatter ?? new RelativeTimelineDateFormatter();
        $this->sanitizer = $sanitizer ?? new AuditDataSanitizer();
    }

    /**
     * @param array<string, mixed>         $row
     * @param callable(string, int):string $plainTextExtractor
     * @return array<string, mixed>
     */
    public function format(array $row, callable $plainTextExtractor): array
    {
        $id = (int) ($row['id'] ?? 0);
        $created = trim((string) ($row['created_at'] ?? ''));
        $actorId = (int) ($row['actor_id'] ?? 0);
        $changes = $this->normalizeChanges($row, $plainTextExtractor);
        $fieldKeys = array_values(array_map(static fn(array $c): string => $c['field_key'], $changes));
        $changedCount = count($changes);
        $primaryKey = $fieldKeys[0] ?? trim((string) ($row['field_key'] ?? ''));

        return [
            'id'                   => 'audit:' . $id,
            'raw_id'               => $id,
            'type'                 => 'audit',
            'icon'                 => 'bi-clock-history',
            'badge_color'          => 'secondary',
            'title'                => $changedCount > 1 ? 'Fields Updated' : 'Field Updated',
            'field_key'            => $primaryKey,
            'field_keys'           => $fieldKeys,
            'changed_count'        => $changedCount,
            'changes'              => $changes,
            'summary'              => $this->buildSummaryFallback($fieldKeys),
            'is_pinned'            => false,
            'can_edit_entry'       => false,
            'author_id'            => $actorId,
            'created_by_id'        => $actorId,
            'occurred_at'          => $created,
            'activity_recorded_at' => $created,
            'date_desc'            => $this->dateFormatter->describe($created),
        ];
    }

    /**
     * @param array<string, mixed>         $row
     * @param callable(string, int):string $plainTextExtractor
     * @return list<array{
     *     field_key: string,
     *     label: string,
     *     old_value: string,
     *     new_value: string,
     *     has_values: bool,
     *     is_sensitive: bool
     * }>
     */
    private function normalizeChanges(array $row, callable $plainTextExtractor): array
    {
        $rawList = is_array($row['changes'] ?? null) ? $row['changes'] : [];
        if ($rawList === [] && trim((string) ($row['field_key'] ?? '')) !== '') {
            $rawList = [$row];
        }

        $normalized = [];
        foreach ($rawList as $item) {
            if (!is_array($item)) {
                continue;
            }
            $entry = $this->normalizeSingleChange($item, $plainTextExtractor);
            if ($entry !== null) {
                $normalized[] = $entry;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed>         $item
     * @param callable(string, int):string $plainTextExtractor
     * @return array{
     *     field_key: string,
     *     label: string,
     *     old_value: string,
     *     new_value: string,
     *     has_values: bool,
     *     is_sensitive: bool
     * }|null
     */
    private function normalizeSingleChange(array $item, callable $plainTextExtractor): ?array
    {
        $fk = trim((string) ($item['field_key'] ?? ''));
        if ($fk === '') {
            return null;
        }
        $hasValues = (bool) ($item['has_values'] ?? (
            array_key_exists('old_value', $item) || array_key_exists('new_value', $item)
        ));
        $isSensitive = $this->isSensitiveChange($fk, $item);
        $oldPlain = $isSensitive
            ? ''
            : $plainTextExtractor((string) ($item['old_value'] ?? ''), self::AUDIT_VALUE_MAX_CHARS);
        $newPlain = $isSensitive
            ? ''
            : $plainTextExtractor((string) ($item['new_value'] ?? ''), self::AUDIT_VALUE_MAX_CHARS);

        return [
            'field_key'    => $fk,
            'label'        => trim((string) ($item['label'] ?? '')),
            'old_value'    => $oldPlain,
            'new_value'    => $newPlain,
            'has_values'   => $hasValues,
            'is_sensitive' => $isSensitive,
        ];
    }

    /** @param array<string, mixed> $item */
    private function isSensitiveChange(string $fieldKey, array $item): bool
    {
        if (!empty($item['is_sensitive']) || $this->sanitizer->isSensitiveKey($fieldKey)) {
            return true;
        }

        return ($item['old_value'] ?? null) === AuditDataSanitizer::REDACTED_PLACEHOLDER
            || ($item['new_value'] ?? null) === AuditDataSanitizer::REDACTED_PLACEHOLDER;
    }

    /** @param list<string> $fieldKeys */
    private function buildSummaryFallback(array $fieldKeys): string
    {
        $count = count($fieldKeys);
        if ($count === 0) {
            return 'Record updated';
        }
        if ($count <= 3) {
            return 'Changed: ' . implode(', ', $fieldKeys);
        }

        return sprintf(
            'Updated %d fields: %s (+%d)',
            $count,
            implode(', ', array_slice($fieldKeys, 0, 3)),
            $count - 3
        );
    }
}
