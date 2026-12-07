<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Menu Item Domain Entity Aggregate.
 *
 * Represents a menu item record in tree hierarchy (group, module, view, separator).
 *
 * @package App\Modules\Menu\Domain\Model
 */
final class MenuItem
{
    /**
     * @var array<int, MenuItem> Child menu items.
     */
    private array $children = [];

    private ?string $moduleName = null;
    private ?string $tierCode = null;
    private ?string $categoryType = null;

    /**
     * MenuItem constructor.
     *
     * @param int|null $id Primary menu item ID.
     * @param int|null $parentId Parent menu item ID if nested.
     * @param string $type Item type ('group', 'module', 'view', 'separator').
     * @param string $label Human-readable label.
     * @param string|null $routeUrl Target URL route.
     * @param string|null $iconClass CSS icon class string.
     * @param int $sortOrder Sort order sequence integer.
     * @param bool $isActive Active flag state.
     * @param DateTimeImmutable|null $createdAt Creation timestamp.
     * @param DateTimeImmutable|null $updatedAt Modification timestamp.
     * @param int $createdBy Creator user ID.
     * @param int $owner Owner user ID.
     */
    public function __construct(
        private ?int $id,
        private ?int $parentId,
        private string $type,
        private string $label,
        private ?string $routeUrl = null,
        private ?string $iconClass = null,
        private int $sortOrder = 0,
        private bool $isActive = true,
        private ?DateTimeImmutable $createdAt = null,
        private ?DateTimeImmutable $updatedAt = null,
        private int $createdBy = 1,
        private int $owner = 1
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getParentId(): ?int
    {
        return $this->parentId;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getRouteUrl(): ?string
    {
        return $this->routeUrl;
    }

    public function getIconClass(): ?string
    {
        return $this->iconClass;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCreatedBy(): int
    {
        return $this->createdBy;
    }

    public function getOwner(): int
    {
        return $this->owner;
    }

    public function getModuleName(): ?string
    {
        return $this->moduleName;
    }

    public function getTierCode(): ?string
    {
        return $this->tierCode;
    }

    public function getCategoryType(): ?string
    {
        return $this->categoryType;
    }

    public function withCatalogMeta(
        ?string $moduleName,
        ?string $tierCode = null,
        ?string $categoryType = null,
    ): self {
        $clone = clone $this;
        $clone->moduleName = $moduleName !== null && trim($moduleName) !== '' ? trim($moduleName) : null;
        $clone->tierCode = $tierCode !== null && trim($tierCode) !== '' ? trim($tierCode) : null;
        $clone->categoryType = $categoryType !== null && trim($categoryType) !== '' ? trim($categoryType) : null;

        return $clone;
    }

    /**
     * Adds a child MenuItem to tree hierarchy.
     *
     * @param MenuItem $child Child MenuItem instance.
     * @return void
     */
    public function addChild(MenuItem $child): void
    {
        $this->children[] = $child;
    }

    /**
     * Gets array of child MenuItem instances.
     *
     * @return array<int, MenuItem> Children items.
     */
    public function getChildren(): array
    {
        return $this->children;
    }

    /**
     * Sets children items array.
     *
     * @param array<int, MenuItem> $children Child items list.
     * @return void
     */
    public function setChildren(array $children): void
    {
        $this->children = $children;
    }

    /**
     * Returns a clone with updated children list.
     *
     * @param array<int, MenuItem> $children Child items list.
     * @return self New MenuItem instance with updated children.
     */
    public function withChildren(array $children): self
    {
        $clone = clone $this;
        $clone->children = $children;
        return $clone;
    }

    /**
     * Converts MenuItem to array for JSON serialization.
     *
     * @return array<string, mixed> Serialized array.
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'parent_id'  => $this->parentId,
            'type'       => $this->type,
            'label'      => $this->label,
            'route_url'  => $this->routeUrl,
            'icon_class' => $this->iconClass,
            'sort_order' => $this->sortOrder,
            'is_active'  => $this->isActive,
            ...($this->moduleName !== null ? ['module_name' => $this->moduleName] : []),
            ...($this->tierCode !== null ? ['tier_code' => $this->tierCode] : []),
            ...($this->categoryType !== null ? ['category_type' => $this->categoryType] : []),
            'children'   => array_map(static fn(MenuItem $c): array => $c->toArray(), $this->children),
        ];
    }
}
