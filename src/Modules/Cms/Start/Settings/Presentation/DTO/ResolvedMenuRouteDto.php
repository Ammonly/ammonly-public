<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Cms\Domain\Model\MenuPresentationParamsDto;
use App\Modules\Cms\Start\Settings\Domain\Security\SafeCmsUrlSanitizer;

/**
 * Immutable DTO representing a resolved Menu-Driven Route.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\DTO
 */
final readonly class ResolvedMenuRouteDto implements MenuRouteNodeInterface
{
    private const ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
    private const ALLOWED_SIDEBAR_POSITIONS = ['default', 'left', 'right', 'both', 'none'];

    /**
     * @param array<string, mixed> $params
     * @param list<int>            $menuLineageIds
     */
    public function __construct(
        public int $menuItemId,
        public string $label,
        public string $targetType,
        public ?int $targetEntityId,
        public ?int $templateId,
        public ?string $routeUrl,
        public ?string $path,
        public string $languageCode,
        public ?string $associationKey,
        public string $viewAccess,
        public string $sortMode,
        public bool $isHome,
        public array $params = [],
        public ?string $moduleName = null,
        public string $sidebarPosition = 'default',
        public ?string $pageHeading = null,
        public bool $showPageHeading = false,
        string $pageHeadingTag = 'h1',
        public bool $showInMenu = true,
        public bool $openInNewTab = false,
        public ?string $metaTitle = null,
        public ?string $metaDescription = null,
        public string $metaRobots = 'index, follow',
        public ?int $storefrontThemeId = null,
        public array $menuLineageIds = []
    ) {
        $cleanTag = strtolower(trim($pageHeadingTag));
        $this->pageHeadingTag = in_array($cleanTag, self::ALLOWED_HEADING_TAGS, true) ? $cleanTag : 'h1';
    }

    /** @return list<int> */
    public function effectiveLineageIds(): array
    {
        if ($this->menuLineageIds !== []) {
            return $this->menuLineageIds;
        }

        return $this->menuItemId > 0 ? [$this->menuItemId] : [];
    }

    /** @param list<int> $lineageIds */
    public function withLineageIds(array $lineageIds, bool $clearPageSpecificMeta = false): self
    {
        return new self(
            menuItemId: $this->menuItemId,
            label: $this->label,
            targetType: $this->targetType,
            targetEntityId: $this->targetEntityId,
            templateId: $this->templateId,
            routeUrl: $this->routeUrl,
            path: $this->path,
            languageCode: $this->languageCode,
            associationKey: $this->associationKey,
            viewAccess: $this->viewAccess,
            sortMode: $this->sortMode,
            isHome: $clearPageSpecificMeta ? false : $this->isHome,
            params: $this->params,
            moduleName: $this->moduleName,
            sidebarPosition: $this->sidebarPosition,
            pageHeading: $clearPageSpecificMeta ? null : $this->pageHeading,
            showPageHeading: $clearPageSpecificMeta ? false : $this->showPageHeading,
            pageHeadingTag: $this->pageHeadingTag,
            showInMenu: $this->showInMenu,
            openInNewTab: $this->openInNewTab,
            metaTitle: $clearPageSpecificMeta ? null : $this->metaTitle,
            metaDescription: $clearPageSpecificMeta ? null : $this->metaDescription,
            metaRobots: $this->metaRobots,
            storefrontThemeId: $this->storefrontThemeId,
            menuLineageIds: $lineageIds
        );
    }

    public string $pageHeadingTag;

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $params = MenuPresentationParamsDto::parseRawMap($row['params_json'] ?? null);
        $rawHeadingTag = strtolower(trim((string) ($row['page_heading_tag'] ?? 'h1')));
        $rawSidebar = strtolower(trim((string) ($row['sidebar_position'] ?? 'default')));

        $rawRouteUrl = self::nonEmptyOrNull($row['route_url'] ?? null);

        return new self(
            menuItemId: (int) ($row['id'] ?? 0),
            label: (string) ($row['label'] ?? ''),
            targetType: (string) ($row['target_type'] ?? 'module_view'),
            targetEntityId: self::positiveIntOrNull($row['target_entity_id'] ?? null),
            templateId: self::positiveIntOrNull($row['template_id'] ?? null),
            routeUrl: $rawRouteUrl !== null ? SafeCmsUrlSanitizer::sanitize($rawRouteUrl, '#') : null,
            path: self::nonEmptyOrNull($row['path'] ?? null),
            languageCode: strtolower(trim((string) ($row['language_code'] ?? '*'))),
            associationKey: self::nonEmptyOrNull($row['association_key'] ?? null),
            viewAccess: strtolower(trim((string) ($row['view_access'] ?? 'guest'))),
            sortMode: strtolower(trim((string) ($row['sort_mode'] ?? 'use_default'))),
            isHome: !empty($row['is_home']),
            params: $params,
            moduleName: self::nonEmptyOrNull($row['module_name'] ?? null),
            sidebarPosition: in_array($rawSidebar, self::ALLOWED_SIDEBAR_POSITIONS, true) ? $rawSidebar : 'default',
            pageHeading: self::nonEmptyOrNull($row['page_heading'] ?? null),
            showPageHeading: !empty($row['show_page_heading']),
            pageHeadingTag: in_array($rawHeadingTag, self::ALLOWED_HEADING_TAGS, true) ? $rawHeadingTag : 'h1',
            showInMenu: !isset($row['show_in_menu']) || (bool) $row['show_in_menu'],
            openInNewTab: !empty($row['open_in_new_tab']),
            metaTitle: self::nonEmptyOrNull($row['meta_title'] ?? null),
            metaDescription: self::nonEmptyOrNull($row['meta_description'] ?? null),
            metaRobots: self::nonEmptyOrNull($row['meta_robots'] ?? null) ?? 'index, follow',
            storefrontThemeId: self::positiveIntOrNull($row['cms_theme_id'] ?? null)
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'menu_item_id'        => $this->menuItemId,
            'label'               => $this->label,
            'target_type'         => $this->targetType,
            'target_entity_id'    => $this->targetEntityId,
            'template_id'         => $this->templateId,
            'cms_theme_id' => $this->storefrontThemeId,
            'route_url'           => $this->routeUrl,
            'path'              => $this->path,
            'language_code'     => $this->languageCode,
            'association_key'   => $this->associationKey,
            'view_access'       => $this->viewAccess,
            'sort_mode'         => $this->sortMode,
            'is_home'           => $this->isHome,
            'params'            => $this->params,
            'module_name'       => $this->moduleName,
            'sidebar_position'  => $this->sidebarPosition,
            'page_heading'      => $this->pageHeading,
            'show_page_heading' => $this->showPageHeading,
            'page_heading_tag'  => $this->pageHeadingTag,
            'show_in_menu'      => $this->showInMenu,
            'open_in_new_tab'   => $this->openInNewTab,
            'meta_title'        => $this->metaTitle,
            'meta_description'  => $this->metaDescription,
            'meta_robots'       => $this->metaRobots,
        ];
    }

    private static function positiveIntOrNull(mixed $value): ?int
    {
        $intVal = (int) ($value ?? 0);
        return $intVal > 0 ? $intVal : null;
    }

    private static function nonEmptyOrNull(mixed $value): ?string
    {
        $str = trim((string) ($value ?? ''));
        return $str !== '' ? $str : null;
    }

    public function menuItemId(): int { return $this->menuItemId; }
    public function targetType(): string { return $this->targetType; }
    public function targetEntityId(): ?int { return $this->targetEntityId; }
    public function templateId(): ?int { return $this->templateId; }
    public function routeUrl(): ?string { return $this->routeUrl; }
    public function routePath(): ?string { return $this->path; }
    public function sidebarPosition(): string { return $this->sidebarPosition; }
    public function sortMode(): string { return $this->sortMode; }
    public function metaTitle(): ?string { return $this->metaTitle; }
    public function metaDescription(): ?string { return $this->metaDescription; }
    public function metaRobots(): string { return $this->metaRobots; }
    public function moduleName(): ?string { return $this->moduleName; }

    /** @return array<string, mixed> */
    public function routeParams(): array
    {
        return $this->params;
    }
}
