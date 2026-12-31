<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for saving personal 360° Record View & Form field/relation preferences
 * (`PUT /api/v1/engine/{module}/record-views/{slug}/preferences`).
 */
final readonly class SaveRecordViewPreferenceRequestDto
{
    public const array ALLOWED_FIELD_DISPLAY_MODES = [
        'highlights_only', 'flat', 'accordion', 'tabs_icons', 'tabs_full',
    ];

    /**
     * @param list<mixed>|null          $pinnedRelations
     * @param list<mixed>|null          $highlightedRelations
     * @param list<mixed>|null          $overflowRelations
     * @param list<mixed>|null          $expandedBlocks
     * @param array<string, mixed>|null $relationBlockConfigs
     * @param list<mixed>|null          $hiddenBlocks
     * @param array<string, mixed>|null $displayModes
     * @param array<string, mixed>|null $emptyBehaviors
     * @param array<string, mixed>|null $blockZones
     * @param list<mixed>|null          $pinnedFields
     * @param list<mixed>|null          $visibleFields
     * @param list<mixed>|null          $highlightedFields
     */
    public function __construct(
        #[Data('layout_archetype')]
        #[In(
            ['workspace_three_column', 'ops_two_column', 'workspace_full'],
            skipOnEmpty: new WhenNull(),
            message: 'Invalid layout_archetype (expected workspace_three_column, ops_two_column, or workspace_full).',
        )]
        public ?string $layoutArchetype = null,
        #[Data('pinned_relations')]
        #[Count(max: 40, skipOnEmpty: new WhenNull())]
        public ?array $pinnedRelations = null,
        #[Data('highlighted_relations')]
        #[Count(max: 30, skipOnEmpty: new WhenNull())]
        public ?array $highlightedRelations = null,
        #[Data('overflow_relations')]
        #[Count(max: 40, skipOnEmpty: new WhenNull())]
        public ?array $overflowRelations = null,
        #[Data('expanded_blocks')]
        #[Count(max: 60, skipOnEmpty: new WhenNull())]
        public ?array $expandedBlocks = null,
        #[Data('relation_block_configs')]
        #[Count(max: 40, skipOnEmpty: new WhenNull())]
        public ?array $relationBlockConfigs = null,
        #[Data('hidden_blocks')]
        #[Count(max: 60, skipOnEmpty: new WhenNull())]
        public ?array $hiddenBlocks = null,
        #[Data('display_modes')]
        #[Count(max: 50, skipOnEmpty: new WhenNull())]
        public ?array $displayModes = null,
        #[Data('empty_behaviors')]
        #[Count(max: 50, skipOnEmpty: new WhenNull())]
        public ?array $emptyBehaviors = null,
        #[Data('block_zones')]
        #[Count(max: 50, skipOnEmpty: new WhenNull())]
        public ?array $blockZones = null,
        #[Data('pinned_fields')]
        #[Count(max: 30, skipOnEmpty: new WhenNull())]
        public ?array $pinnedFields = null,
        #[Data('visible_fields')]
        #[Count(max: 120, skipOnEmpty: new WhenNull())]
        public ?array $visibleFields = null,
        #[Data('highlighted_fields')]
        #[Count(max: 25, skipOnEmpty: new WhenNull())]
        public ?array $highlightedFields = null,
        #[Data('fields_display_mode')]
        #[In(
            self::ALLOWED_FIELD_DISPLAY_MODES,
            skipOnEmpty: new WhenNull(),
            message: 'Invalid fields_display_mode.',
        )]
        public ?string $fieldsDisplayMode = null,
        #[Data('hide_empty_fields')]
        public ?bool $hideEmptyFields = null,
        #[Data('hide_header_duplicates')]
        public ?bool $hideHeaderDuplicates = null,
        #[Data('hide_empty_relations')]
        public ?bool $hideEmptyRelations = null,
        #[Data('show_fields_column')]
        public ?bool $showFieldsColumn = null,
        #[Data('timeline_limit')]
        #[Integer(min: 5, max: 100, skipOnEmpty: new WhenNull())]
        public ?int $timelineLimit = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toPreferencesArray(): array
    {
        $map = [
            'layout_archetype'       => $this->layoutArchetype,
            'pinned_relations'       => $this->pinnedRelations,
            'highlighted_relations'  => $this->highlightedRelations,
            'overflow_relations'     => $this->overflowRelations,
            'expanded_blocks'        => $this->expandedBlocks,
            'relation_block_configs' => $this->relationBlockConfigs,
            'hidden_blocks'          => $this->hiddenBlocks,
            'display_modes'          => $this->displayModes,
            'empty_behaviors'        => $this->emptyBehaviors,
            'block_zones'            => $this->blockZones,
            'pinned_fields'          => $this->pinnedFields,
            'visible_fields'         => $this->visibleFields,
            'highlighted_fields'     => $this->highlightedFields,
            'fields_display_mode'    => $this->fieldsDisplayMode,
            'hide_empty_fields'      => $this->hideEmptyFields,
            'hide_header_duplicates' => $this->hideHeaderDuplicates,
            'hide_empty_relations'   => $this->hideEmptyRelations,
            'show_fields_column'     => $this->showFieldsColumn,
            'timeline_limit'         => $this->timelineLimit,
        ];

        return array_filter($map, static fn(mixed $v): bool => $v !== null);
    }
}
