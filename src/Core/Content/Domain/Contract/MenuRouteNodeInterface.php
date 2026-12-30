<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tier-agnostic domain contract representing a resolved Menu Item route.
 */
interface MenuRouteNodeInterface
{
    public function menuItemId(): int;

    public function targetType(): string;

    public function targetEntityId(): ?int;

    public function templateId(): ?int;

    public function routeUrl(): ?string;

    public function routePath(): ?string;

    public function sidebarPosition(): string;

    public function sortMode(): string;

    public function metaTitle(): ?string;

    public function metaDescription(): ?string;

    public function metaRobots(): string;

    public function moduleName(): ?string;

    /** @return array<string, mixed> */
    public function routeParams(): array;

    /** @return list<int> */
    public function effectiveLineageIds(): array;

    /**
     * Returns an inherited copy for child categories/articles within this menu item's subtree.
     *
     * @param list<int> $lineageIds
     */
    public function withLineageIds(array $lineageIds, bool $clearPageSpecificMeta = false): self;
}
