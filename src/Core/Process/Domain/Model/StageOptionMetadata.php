<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Process\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Value Object representing process & pipeline intelligence on a dictionary stage option.
 *
 * @package App\Core\Process\Domain\Model
 */
final readonly class StageOptionMetadata
{
    public const string CATEGORY_OPEN = 'open';
    public const string CATEGORY_WON = 'won';
    public const string CATEGORY_LOST = 'lost';
    public const string CATEGORY_CANCELLED = 'cancelled';
    public const string CATEGORY_ON_HOLD = 'on_hold';
    private const string DEFAULT_COLOR = 'secondary';
    private const string DEFAULT_ICON = 'bi bi-circle';

    private const array VALID_CATEGORIES = [
        self::CATEGORY_OPEN,
        self::CATEGORY_WON,
        self::CATEGORY_LOST,
        self::CATEGORY_CANCELLED,
        self::CATEGORY_ON_HOLD,
    ];

    /**
     * @param array<string, mixed>|null $followupPreset
     */
    public function __construct(
        public string $value,
        public string $label,
        public int $sortOrder = 0,
        public string $color = self::DEFAULT_COLOR,
        public string $iconClass = self::DEFAULT_ICON,
        public string $stageCategory = self::CATEGORY_OPEN,
        public ?int $defaultProbability = null,
        public ?int $slaMaxHours = null,
        public ?int $requiresReasonPicklistId = null,
        public ?array $followupPreset = null,
        public ?string $stageHint = null,
    ) {
    }

    /**
     * Hydrates stage metadata from a `*_core_picklist_value_records` row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $rawCat = strtolower(trim((string) ($row['stage_category'] ?? self::CATEGORY_OPEN)));
        $category = in_array($rawCat, self::VALID_CATEGORIES, true) ? $rawCat : self::CATEGORY_OPEN;
        $prob = isset($row['default_probability']) && $row['default_probability'] !== ''
            ? max(0, min(100, (int) $row['default_probability']))
            : null;
        $sla = isset($row['sla_max_hours']) && (int) $row['sla_max_hours'] > 0
            ? (int) $row['sla_max_hours']
            : null;
        $reasonPid = isset($row['requires_reason_picklist_id']) && (int) $row['requires_reason_picklist_id'] > 0
            ? (int) $row['requires_reason_picklist_id']
            : null;
        $hint = isset($row['stage_hint']) && trim((string) $row['stage_hint']) !== ''
            ? trim((string) $row['stage_hint'])
            : null;

        return new self(
            value: trim((string) ($row['value'] ?? '')),
            label: (string) ($row['label'] ?? ''),
            sortOrder: (int) ($row['sort_order'] ?? 0),
            color: trim((string) ($row['color'] ?? self::DEFAULT_COLOR)) ?: self::DEFAULT_COLOR,
            iconClass: trim((string) ($row['icon_class'] ?? self::DEFAULT_ICON)) ?: self::DEFAULT_ICON,
            stageCategory: $category,
            defaultProbability: $prob,
            slaMaxHours: $sla,
            requiresReasonPicklistId: $reasonPid,
            followupPreset: self::decodeJsonArray($row['followup_preset_json'] ?? null),
            stageHint: $hint,
        );
    }

    public function isWon(): bool
    {
        return $this->stageCategory === self::CATEGORY_WON;
    }

    public function isLostOrCancelled(): bool
    {
        return $this->stageCategory === self::CATEGORY_LOST || $this->stageCategory === self::CATEGORY_CANCELLED;
    }

    public function isTerminal(): bool
    {
        return $this->isWon() || $this->isLostOrCancelled();
    }

    public function isDockZoneStage(): bool
    {
        return $this->stageCategory !== self::CATEGORY_OPEN;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'value'                       => $this->value,
            'label'                       => $this->label,
            'sort_order'                  => $this->sortOrder,
            'color'                       => $this->color,
            'icon_class'                  => $this->iconClass,
            'stage_category'              => $this->stageCategory,
            'default_probability'         => $this->defaultProbability,
            'sla_max_hours'               => $this->slaMaxHours,
            'requires_reason_picklist_id' => $this->requiresReasonPicklistId,
            'followup_preset'             => $this->followupPreset,
            'stage_hint'                  => $this->stageHint,
            'is_terminal'                 => $this->isTerminal(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodeJsonArray(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw !== [] ? $raw : null;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) && $decoded !== [] ? $decoded : null;
    }
}
