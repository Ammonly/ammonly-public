<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Menu Item Domain Entity Aggregate representing a navigation node across all tiers (`1..N`).
 */
final class MenuItem
{
    /** @var array<int, MenuItem> */
    private array $children = [];

    private ?string $moduleName = null;
    private ?string $tierCode = null;
    private ?string $categoryType = null;
    private string $targetType = 'module_workspace';
    private ?int $targetEntityId = null;
    private ?int $templateId = 1;
    private bool $isHome = false;
    private string $menuLocation = 'sidebar_main';
    private string $languageCode = '*';
    private string $viewAccess = 'guest';
    private ?string $allowedProfileIds = null;
    private ?string $allowedAccessIds = null;
    private string $sidebarPosition = 'default';
    private ?string $pageHeading = null;
    private bool $showPageHeading = false;
    private string $pageHeadingTag = 'h1';
    private bool $showInMenu = true;
    private bool $openInNewTab = false;
    /** @var array<string, mixed> */
    private array $params = [];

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

    public function getId(): ?int { return $this->id; }
    public function getParentId(): ?int { return $this->parentId; }
    public function getType(): string { return $this->type; }
    public function getLabel(): string { return $this->label; }
    public function getRouteUrl(): ?string { return $this->routeUrl; }
    public function getIconClass(): ?string { return $this->iconClass; }
    public function getSortOrder(): int { return $this->sortOrder; }
    public function isActive(): bool { return $this->isActive; }
    public function getCreatedAt(): ?DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): ?DateTimeImmutable { return $this->updatedAt; }
    public function getCreatedBy(): int { return $this->createdBy; }
    public function getOwner(): int { return $this->owner; }
    public function getModuleName(): ?string { return $this->moduleName; }
    public function getTierCode(): ?string { return $this->tierCode; }
    public function getCategoryType(): ?string { return $this->categoryType; }
    public function getTargetType(): string { return $this->targetType; }
    public function getTargetEntityId(): ?int { return $this->targetEntityId; }
    public function getTemplateId(): ?int { return $this->templateId; }
    public function isHome(): bool { return $this->isHome; }
    public function getMenuLocation(): string { return $this->menuLocation; }
    public function getLanguageCode(): string { return $this->languageCode; }
    public function getViewAccess(): string { return $this->viewAccess; }
    public function getAllowedProfileIds(): ?string { return $this->allowedProfileIds; }
    public function getAllowedAccessIds(): ?string { return $this->allowedAccessIds; }
    public function getSidebarPosition(): string { return $this->sidebarPosition; }
    public function getPageHeading(): ?string { return $this->pageHeading; }
    public function showPageHeading(): bool { return $this->showPageHeading; }
    public function getPageHeadingTag(): string { return $this->pageHeadingTag; }
    public function showInMenu(): bool { return $this->showInMenu; }
    public function openInNewTab(): bool { return $this->openInNewTab; }
    /** @return array<string, mixed> */
    public function getParams(): array { return $this->params; }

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

    /** @param array<string, mixed> $row */
    public function withRoutingMeta(array $row): self
    {
        $clone = clone $this;
        $rawParams = $row['params_json'] ?? null;
        $decoded = is_string($rawParams) && trim($rawParams) !== '' ? json_decode($rawParams, true) : $rawParams;
        $eid = isset($row['target_entity_id']) ? (int) $row['target_entity_id'] : 0;
        $tid = isset($row['template_id']) ? (int) $row['template_id'] : 0;

        $clone->targetType = self::cleanStr($row['target_type'] ?? null) ?? 'module_workspace';
        $clone->targetEntityId = $eid > 0 ? $eid : null;
        $clone->templateId = $tid > 0 ? $tid : null;
        $clone->isHome = !empty($row['is_home']);
        $clone->menuLocation = self::cleanStr($row['menu_location'] ?? null) ?? 'sidebar_main';
        $clone->languageCode = self::cleanStr($row['language_code'] ?? null) ?? '*';
        $clone->viewAccess = self::cleanStr($row['view_access'] ?? null) ?? 'guest';
        $clone->allowedProfileIds = self::cleanStr($row['allowed_profile_ids'] ?? null);
        $clone->allowedAccessIds = self::cleanStr($row['allowed_access_ids'] ?? null);
        $clone->sidebarPosition = self::cleanStr($row['sidebar_position'] ?? null) ?? 'default';
        $clone->pageHeading = self::cleanStr($row['page_heading'] ?? null);
        $clone->showPageHeading = !empty($row['show_page_heading']);
        $clone->pageHeadingTag = self::cleanStr($row['page_heading_tag'] ?? null) ?? 'h1';
        $clone->showInMenu = !array_key_exists('show_in_menu', $row) || (bool) $row['show_in_menu'];
        $clone->openInNewTab = !empty($row['open_in_new_tab']);
        $clone->params = is_array($decoded) ? $decoded : [];

        return $clone;
    }

    /** @return array<string, mixed> */
    public function toVisibilityEntity(): array
    {
        return [
            'id'                  => $this->id,
            'owner'               => $this->owner,
            'view_access'         => $this->viewAccess,
            'allowed_profile_ids' => $this->allowedProfileIds,
            'allowed_access_ids'  => $this->allowedAccessIds,
        ];
    }

    public function addChild(MenuItem $child): void
    {
        $this->children[] = $child;
    }

    /** @return array<int, MenuItem> */
    public function getChildren(): array
    {
        return $this->children;
    }

    /** @param array<int, MenuItem> $children */
    public function setChildren(array $children): void
    {
        $this->children = $children;
    }

    /** @param array<int, MenuItem> $children */
    public function withChildren(array $children): self
    {
        $clone = clone $this;
        $clone->children = $children;

        return $clone;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'               => $this->id,
            'parent_id'        => $this->parentId,
            'type'             => $this->type,
            'target_type'      => $this->targetType,
            'target_entity_id' => $this->targetEntityId,
            'template_id'      => $this->templateId,
            'is_home'          => $this->isHome,
            'menu_location'    => $this->menuLocation,
            'view_access'      => $this->viewAccess,
            'open_in_new_tab'  => $this->openInNewTab,
            'label'            => $this->label,
            'route_url'        => $this->routeUrl,
            'icon_class'       => $this->iconClass,
            'sort_order'       => $this->sortOrder,
            'is_active'        => $this->isActive,
            ...($this->params !== [] ? ['params' => $this->params] : []),
            ...($this->moduleName !== null ? ['module_name' => $this->moduleName] : []),
            ...($this->tierCode !== null ? ['tier_code' => $this->tierCode] : []),
            ...($this->categoryType !== null ? ['category_type' => $this->categoryType] : []),
            'children'         => array_map(static fn(MenuItem $c): array => $c->toArray(), $this->children),
        ];
    }

    private static function cleanStr(mixed $val): ?string
    {
        if (!is_scalar($val)) {
            return null;
        }
        $trimmed = trim((string) $val);

        return $trimmed !== '' ? $trimmed : null;
    }
}
