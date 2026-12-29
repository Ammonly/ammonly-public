<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable domain value object representing a configured checklist item definition.
 *
 * @package App\Modules\Panel\Automation\Checklist\Domain\Model
 */
final readonly class ChecklistItemDefinition
{
    public function __construct(
        public int $id,
        public string $taskCode,
        public string $name,
        public string $targetModule,
        public string $stageField,
        public string $stageValue,
        public ?int $parentId,
        public ?int $dependsOnId,
        public ChecklistEnforcementMode $enforcementMode,
        public int $weight,
        public int $sortOrder,
        public ?string $hintText,
        public ?string $stageHintText,
        public ?string $visibilityConditions,
        public ?string $completionConditions,
        public bool $isActive,
        public int $specialAccess = 1,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $parentRaw = $row['parent_id'] ?? null;
        $dependsRaw = $row['depends_on_id'] ?? null;

        return new self(
            id: (int) ($row['id'] ?? 0),
            taskCode: (string) ($row['task_code'] ?? ''),
            name: (string) ($row['name'] ?? ''),
            targetModule: (string) ($row['target_module'] ?? ''),
            stageField: (string) ($row['stage_field'] ?? 'status'),
            stageValue: (string) ($row['stage_value'] ?? ''),
            parentId: is_numeric($parentRaw) && (int) $parentRaw > 0 ? (int) $parentRaw : null,
            dependsOnId: is_numeric($dependsRaw) && (int) $dependsRaw > 0 ? (int) $dependsRaw : null,
            enforcementMode: ChecklistEnforcementMode::fromString((string) ($row['enforcement_mode'] ?? 'optional')),
            weight: max(0, (int) ($row['weight'] ?? 10)),
            sortOrder: (int) ($row['sort_order'] ?? 10),
            hintText: self::nullableTrim($row['hint_text'] ?? null),
            stageHintText: self::nullableTrim($row['stage_hint_text'] ?? null),
            visibilityConditions: self::nullableTrim($row['visibility_conditions'] ?? null),
            completionConditions: self::nullableTrim($row['completion_conditions'] ?? null),
            isActive: (int) ($row['is_active'] ?? 1) === 1,
            specialAccess: (int) ($row['special_access'] ?? 1),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'task_code' => $this->taskCode,
            'name' => $this->name,
            'target_module' => $this->targetModule,
            'stage_field' => $this->stageField,
            'stage_value' => $this->stageValue,
            'parent_id' => $this->parentId,
            'depends_on_id' => $this->dependsOnId,
            'enforcement_mode' => $this->enforcementMode->value,
            'weight' => $this->weight,
            'sort_order' => $this->sortOrder,
            'hint_text' => $this->hintText,
            'stage_hint_text' => $this->stageHintText,
            'visibility_conditions' => $this->visibilityConditions,
            'completion_conditions' => $this->completionConditions,
            'is_active' => $this->isActive,
            'special_access' => $this->specialAccess,
        ];
    }

    private static function nullableTrim(mixed $val): ?string
    {
        $str = is_string($val) ? trim($val) : '';

        return $str !== '' ? $str : null;
    }
}
