<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative Domain Value Object for a single-record 360 workspace tab (`8/12` extension surface).
 *
 * Replaces ad-hoc template exception arrays with explicit metadata flags (`availableOnCreate`,
 * `lazy`, `targetModuleName`, `badgeCount`) while remaining 100% array-compatible with Twig templates.
 */
final readonly class RecordTabDescriptor
{
    private const array DEFAULT_CREATE_ENABLED_IDS = [
        'calendar_view',
        'template_builder',
        'inventory_items',
        'document_files',
        'profile_permissions',
        'values',
        'plugin_visual_studio',
        'plugin_menu_assignment',
        'page_visual_studio',
        'category_visual_studio',
    ];

    /**
     * @param list<string>         $views
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $icon,
        public string $partial,
        public string $category = 'app',
        public array $views = ['detail'],
        public bool $availableOnCreate = false,
        public bool $lazy = false,
        public string $targetModuleName = '',
        public string $targetFieldKey = '',
        public int $relation1mId = 0,
        public bool $isMmRelation = false,
        public bool $supportsKanban = false,
        public bool $supportsCalendar = false,
        public bool $hasAdd = false,
        public string $addTitle = '',
        public int $limit = 20,
        public ?int $badgeCount = null,
        public array $extra = [],
    ) {
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $id = trim((string) ($raw['id'] ?? ''));
        $rawViews = is_array($raw['views'] ?? null) ? $raw['views'] : ['all'];
        $views = array_values(array_filter(
            array_map(static fn(mixed $v): string => is_string($v) ? strtolower(trim($v)) : '', $rawViews),
            static fn(string $v): bool => $v !== ''
        ));
        $availableOnCreate = array_key_exists('available_on_create', $raw)
            ? (bool) $raw['available_on_create']
            : in_array($id, self::DEFAULT_CREATE_ENABLED_IDS, true);
        $badge = isset($raw['badge_count']) && is_numeric($raw['badge_count'])
            ? max(0, (int) $raw['badge_count'])
            : null;

        $knownKeys = [
            'id', 'label', 'icon', 'partial', 'category', 'views', 'available_on_create', 'lazy',
            'target_module_name', 'target_field_key', 'relation_1m_id', 'is_mm_relation',
            'supports_kanban', 'supports_calendar', 'has_add', 'add_title', 'limit', 'badge_count',
        ];
        $extra = [];
        foreach ($raw as $key => $val) {
            if (is_string($key) && !in_array($key, $knownKeys, true)) {
                $extra[$key] = $val;
            }
        }

        return new self(
            id: $id,
            label: (string) ($raw['label'] ?? $id),
            icon: (string) ($raw['icon'] ?? 'bi bi-folder'),
            partial: (string) ($raw['partial'] ?? ''),
            category: (string) ($raw['category'] ?? 'app'),
            views: $views !== [] ? $views : ['all'],
            availableOnCreate: $availableOnCreate,
            lazy: (bool) ($raw['lazy'] ?? false),
            targetModuleName: (string) ($raw['target_module_name'] ?? ''),
            targetFieldKey: (string) ($raw['target_field_key'] ?? ''),
            relation1mId: (int) ($raw['relation_1m_id'] ?? 0),
            isMmRelation: (bool) ($raw['is_mm_relation'] ?? false),
            supportsKanban: (bool) ($raw['supports_kanban'] ?? false),
            supportsCalendar: (bool) ($raw['supports_calendar'] ?? false),
            hasAdd: (bool) ($raw['has_add'] ?? false),
            addTitle: (string) ($raw['add_title'] ?? ''),
            limit: max(1, (int) ($raw['limit'] ?? 20)),
            badgeCount: $badge,
            extra: $extra,
        );
    }

    public function supportsViewMode(string $viewMode): bool
    {
        if ($viewMode === '') {
            return true;
        }
        $norm = strtolower(trim($viewMode));

        return in_array($norm, $this->views, true) || in_array('all', $this->views, true);
    }

    public function withBadgeCount(?int $badgeCount): self
    {
        return new self(
            id: $this->id,
            label: $this->label,
            icon: $this->icon,
            partial: $this->partial,
            category: $this->category,
            views: $this->views,
            availableOnCreate: $this->availableOnCreate,
            lazy: $this->lazy,
            targetModuleName: $this->targetModuleName,
            targetFieldKey: $this->targetFieldKey,
            relation1mId: $this->relation1mId,
            isMmRelation: $this->isMmRelation,
            supportsKanban: $this->supportsKanban,
            supportsCalendar: $this->supportsCalendar,
            hasAdd: $this->hasAdd,
            addTitle: $this->addTitle,
            limit: $this->limit,
            badgeCount: $badgeCount !== null ? max(0, $badgeCount) : null,
            extra: $this->extra,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge($this->extra, [
            'id'                  => $this->id,
            'label'               => $this->label,
            'icon'                => $this->icon,
            'partial'             => $this->partial,
            'category'            => $this->category,
            'views'               => $this->views,
            'available_on_create' => $this->availableOnCreate,
            'lazy'                => $this->lazy,
            'target_module_name'  => $this->targetModuleName,
            'target_field_key'    => $this->targetFieldKey,
            'relation_1m_id'      => $this->relation1mId,
            'is_mm_relation'      => $this->isMmRelation,
            'supports_kanban'     => $this->supportsKanban,
            'supports_calendar'   => $this->supportsCalendar,
            'has_add'             => $this->hasAdd,
            'add_title'           => $this->addTitle,
            'limit'               => $this->limit,
            'badge_count'         => $this->badgeCount,
        ]);
    }
}
