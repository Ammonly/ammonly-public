<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Value Object describing a composable block (relation, field section, or system 360° card)
 * inside a zoned record view layout.
 *
 * @package App\Core\RecordView\Domain\Model
 */
final readonly class RecordSectionBlockDescriptor
{
    public const array ALLOWED_DISPLAY_MODES = ['cards', 'table', 'kanban'];
    public const array ALLOWED_EMPTY_BEHAVIORS = ['pill', 'card'];

    public string $displayMode;
    public string $emptyBehavior;

    public function __construct(
        public string $blockKey,
        public string $category,
        public string $label,
        public string $iconClass,
        public string $zone,
        public int $sortOrder = 100,
        public bool $isPinned = false,
        public bool $isVisible = true,
        string $displayMode = 'cards',
        string $emptyBehavior = 'pill',
        public ?string $targetModule = null,
    ) {
        $this->displayMode = in_array($displayMode, self::ALLOWED_DISPLAY_MODES, true) ? $displayMode : 'cards';
        $this->emptyBehavior = in_array($emptyBehavior, self::ALLOWED_EMPTY_BEHAVIORS, true) ? $emptyBehavior : 'pill';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'block_key'      => $this->blockKey,
            'category'       => $this->category,
            'label'          => $this->label,
            'icon_class'     => $this->iconClass,
            'zone'           => $this->zone,
            'sort_order'     => $this->sortOrder,
            'is_pinned'      => $this->isPinned,
            'is_visible'     => $this->isVisible,
            'display_mode'   => $this->displayMode,
            'empty_behavior' => $this->emptyBehavior,
            'target_module'  => $this->targetModule,
        ];
    }
}
