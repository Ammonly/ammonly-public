<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable domain value object representing a persistent checklist execution relation row.
 *
 * Once created when a user executes or annotates an item on a target record, the relation
 * remains persisted even if execution is later undone (`executionStatus = 'revoked'`).
 *
 * @package App\Modules\Panel\Automation\Checklist\Domain\Model
 */
final readonly class ChecklistRelationRecord
{
    public const string STATUS_COMPLETED = 'completed';
    public const string STATUS_REVOKED = 'revoked';

    public function __construct(
        public int $id,
        public string $targetModule,
        public int $targetRecordId,
        public int $checklistId,
        public string $executionStatus,
        public bool $isCompleted,
        public string $stageField,
        public string $stageValue,
        public string $itemTitleSnapshot,
        public int $weightSnapshot,
        public ?string $completionNote,
        public ?int $completedBy,
        public ?string $completedByName,
        public ?string $completedAt,
        public ?int $revokedBy,
        public ?string $revokedByName,
        public ?string $revokedAt,
        public int $executionCount,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $isCompleted = (int) ($row['is_completed'] ?? 0) === 1;
        $rawStatus = strtolower(trim((string) ($row['execution_status'] ?? '')));
        $status = self::resolveStatus($rawStatus, $isCompleted);

        return new self(
            id: (int) ($row['id'] ?? 0),
            targetModule: (string) ($row['target_module'] ?? ''),
            targetRecordId: (int) ($row['target_record_id'] ?? 0),
            checklistId: (int) ($row['checklist_id'] ?? 0),
            executionStatus: $status,
            isCompleted: $isCompleted,
            stageField: (string) ($row['stage_field'] ?? ''),
            stageValue: (string) ($row['stage_value'] ?? ''),
            itemTitleSnapshot: (string) ($row['item_title_snapshot'] ?? ''),
            weightSnapshot: max(0, (int) ($row['weight_snapshot'] ?? 10)),
            completionNote: self::nullableString($row['completion_note'] ?? null),
            completedBy: self::nullableInt($row['completed_by'] ?? null),
            completedByName: self::resolveActorName($row, 'completed_by_name', 'completed_'),
            completedAt: self::nullableString($row['completed_at'] ?? null),
            revokedBy: self::nullableInt($row['revoked_by'] ?? null),
            revokedByName: self::resolveActorName($row, 'revoked_by_name', 'revoked_'),
            revokedAt: self::nullableString($row['revoked_at'] ?? null),
            executionCount: max(0, (int) ($row['execution_count'] ?? 1)),
            createdAt: (string) ($row['created_at'] ?? ''),
            updatedAt: (string) ($row['updated_at'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'target_module' => $this->targetModule,
            'target_record_id' => $this->targetRecordId,
            'checklist_id' => $this->checklistId,
            'execution_status' => $this->executionStatus,
            'is_completed' => $this->isCompleted,
            'stage_field' => $this->stageField,
            'stage_value' => $this->stageValue,
            'item_title_snapshot' => $this->itemTitleSnapshot,
            'weight_snapshot' => $this->weightSnapshot,
            'completion_note' => $this->completionNote,
            'completed_by' => $this->completedBy,
            'completed_by_name' => $this->completedByName,
            'completed_at' => $this->completedAt,
            'revoked_by' => $this->revokedBy,
            'revoked_by_name' => $this->revokedByName,
            'revoked_at' => $this->revokedAt,
            'execution_count' => $this->executionCount,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }

    private static function resolveStatus(string $rawStatus, bool $isCompleted): string
    {
        if ($rawStatus !== '') {
            return $rawStatus;
        }

        return $isCompleted ? self::STATUS_COMPLETED : self::STATUS_REVOKED;
    }

    private static function nullableInt(mixed $val): ?int
    {
        return is_numeric($val) && (int) $val > 0 ? (int) $val : null;
    }

    private static function nullableString(mixed $val): ?string
    {
        $str = is_string($val) ? trim($val) : '';

        return $str !== '' ? $str : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function resolveActorName(array $row, string $directKey, string $prefix): ?string
    {
        $direct = self::nullableString($row[$directKey] ?? null);
        if ($direct !== null) {
            return $direct;
        }
        $full = trim(
            trim((string) ($row[$prefix . 'first_name'] ?? ''))
            . ' '
            . trim((string) ($row[$prefix . 'last_name'] ?? ''))
        );

        return $full !== '' ? $full : self::nullableString($row[$prefix . 'username'] ?? null);
    }
}
