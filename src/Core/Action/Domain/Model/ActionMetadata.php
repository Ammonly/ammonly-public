<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Action\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Action Metadata Value Object.
 *
 * Encapsulates immutable metadata configuration for system and module-specific actions
 * (e.g. bulk actions, row actions, toolbar buttons).
 *
 * @package App\Core\Action\Domain\Model
 */
final readonly class ActionMetadata
{
    /**
     * ActionMetadata constructor.
     *
     * @param int         $id                   Action primary identifier.
     * @param int|null    $moduleId             Module ID (null for global actions).
     * @param string      $name                 Unique action machine name.
     * @param string      $label                Human-readable localized label.
     * @param string      $category             Action category (grid_bulk, grid_toolbar, record_row, record_detail).
     * @param string      $targetType           Action target scope (single, bulk).
     * @param string      $handlerKey           Handler identifier (e.g. bulk_edit, bulk_archive).
     * @param string|null $iconClass            Bootstrap icon class.
     * @param string      $buttonClass          CSS button class.
     * @param bool        $confirmationRequired Whether user confirmation is needed.
     * @param string|null $confirmationMessage  Custom confirmation dialog text.
     * @param int         $sortOrder            Display sorting order.
     * @param bool        $isActive             Active status.
     * @param bool        $isSystem             System immutable action flag.
     * @param list<int>   $targetModuleIds      Optional list of assigned module IDs.
     */
    public function __construct(
        public int $id,
        public ?int $moduleId,
        public string $name,
        public string $label,
        public string $category = 'grid_bulk',
        public string $targetType = 'bulk',
        public string $handlerKey = '',
        public ?string $iconClass = null,
        public string $buttonClass = 'btn-outline-secondary',
        public bool $confirmationRequired = false,
        public ?string $confirmationMessage = null,
        public int $sortOrder = 10,
        public bool $isActive = true,
        public bool $isSystem = true,
        public array $targetModuleIds = [],
    ) {
    }

    /**
     * Creates an ActionMetadata instance from a database row.
     *
     * @param array<string, mixed> $row Database associative record row.
     * @return self Reconstituted action metadata value object.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id:                   (int) $row['id'],
            moduleId:             isset($row['module_id']) && $row['module_id'] !== '' ? (int) $row['module_id'] : null,
            name:                 (string) $row['name'],
            label:                (string) $row['label'],
            category:             (string) ($row['category'] ?? 'grid_bulk'),
            targetType:           (string) ($row['target_type'] ?? 'bulk'),
            handlerKey:           (string) ($row['handler_key'] ?? (string) $row['name']),
            iconClass:            isset($row['icon_class']) ? (string) $row['icon_class'] : null,
            buttonClass:          (string) ($row['button_class'] ?? 'btn-outline-secondary'),
            confirmationRequired: (bool) ($row['confirmation_required'] ?? false),
            confirmationMessage:  isset($row['confirmation_message']) ? (string) $row['confirmation_message'] : null,
            sortOrder:            (int) ($row['sort_order'] ?? 10),
            isActive:             (bool) ($row['is_active'] ?? true),
            isSystem:             (bool) ($row['is_system'] ?? true),
            targetModuleIds:      self::parseTargetModuleIds($row['target_module_ids'] ?? null),
        );
    }

    /**
     * Checks whether this action applies to a given module ID (or globally when null).
     */
    public function appliesToModule(?int $moduleId): bool
    {
        $isGlobal = $this->moduleId === null && $this->targetModuleIds === [];
        if ($moduleId === null) {
            return $isGlobal;
        }

        if ($isGlobal || $this->moduleId === $moduleId) {
            return true;
        }

        return in_array($moduleId, $this->targetModuleIds, true);
    }

    /**
     * @return list<int>
     */
    private static function parseTargetModuleIds(mixed $raw): array
    {
        $items = null;
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $items = is_array($decoded) ? $decoded : null;
        }

        if ($items === null) {
            return [];
        }

        return array_values(array_filter(array_map('intval', $items), static fn(int $id): bool => $id > 0));
    }

    /**
     * Serializes action metadata to an array representation for JSON API responses.
     *
     * @return array<string, mixed> Serialized action dictionary.
     */
    public function toArray(): array
    {
        return [
            'id'                    => $this->id,
            'module_id'             => $this->moduleId,
            'target_module_ids'     => $this->targetModuleIds,
            'name'                  => $this->name,
            'label'                 => $this->label,
            'category'              => $this->category,
            'target_type'           => $this->targetType,
            'handler_key'           => $this->handlerKey,
            'icon_class'            => $this->iconClass,
            'button_class'          => $this->buttonClass,
            'confirmation_required' => $this->confirmationRequired,
            'confirmation_message'  => $this->confirmationMessage,
            'sort_order'            => $this->sortOrder,
            'is_active'             => $this->isActive,
            'is_system'             => $this->isSystem,
        ];
    }
}
