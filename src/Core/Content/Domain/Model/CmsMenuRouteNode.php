<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Security\Http\SafeRedirectPathNormalizer;

/**
 * Tier-agnostic immutable Menu Route Node (`MenuRouteNodeInterface`) hydrated from `<prefix>core_menu_records`.
 */
final readonly class CmsMenuRouteNode implements MenuRouteNodeInterface
{
    private const array ALLOWED_SIDEBAR_POSITIONS = ['default', 'left', 'right', 'both', 'none'];
    private const array ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'hidden'];

    public string $sidebarPosition;
    public string $pageHeadingTag;

    /**
     * @param array<string, mixed> $params
     * @param list<int>            $menuLineageIds
     */
    public function __construct(
        public int $id,
        public string $label,
        public string $targetType,
        public ?int $targetEntityId = null,
        public ?int $templateId = null,
        public ?string $routeUrl = null,
        public ?string $path = null,
        public string $languageCode = '*',
        public string $viewAccess = 'public',
        public string $sortMode = 'use_default',
        public bool $isHome = false,
        public ?string $moduleName = null,
        string $sidebarPosition = 'default',
        public ?string $pageHeading = null,
        public bool $showPageHeading = false,
        string $pageHeadingTag = 'h1',
        public ?string $metaTitle = null,
        public ?string $metaDescription = null,
        public string $metaRobots = 'index, follow',
        public array $params = [],
        public array $menuLineageIds = [],
        public ?string $allowedProfileIds = null,
        public ?string $allowedAccessIds = null,
    ) {
        $normSide = strtolower(trim($sidebarPosition));
        $this->sidebarPosition = in_array($normSide, self::ALLOWED_SIDEBAR_POSITIONS, true) ? $normSide : 'default';
        $normTag = strtolower(trim($pageHeadingTag));
        $this->pageHeadingTag = in_array($normTag, self::ALLOWED_HEADING_TAGS, true) ? $normTag : 'h1';
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $rawParams = $row['params_json'] ?? null;
        $decoded = is_string($rawParams) && trim($rawParams) !== '' ? json_decode($rawParams, true) : $rawParams;
        $rawUrl = self::nullStr($row['route_url'] ?? null);
        $safeUrl = $rawUrl !== null ? SafeRedirectPathNormalizer::normalize($rawUrl, '#') : null;
        $eid = (int) ($row['target_entity_id'] ?? 0);
        $tid = (int) ($row['template_id'] ?? 0);

        return new self(
            id: (int) ($row['id'] ?? 0),
            label: (string) ($row['label'] ?? ''),
            targetType: (string) ($row['target_type'] ?? 'module_view'),
            targetEntityId: $eid > 0 ? $eid : null,
            templateId: $tid > 0 ? $tid : null,
            routeUrl: $safeUrl !== '' ? $safeUrl : null,
            path: self::nullStr($row['path'] ?? null),
            languageCode: strtolower(trim((string) ($row['language_code'] ?? '*'))),
            viewAccess: strtolower(trim((string) ($row['view_access'] ?? 'public'))),
            sortMode: strtolower(trim((string) ($row['sort_mode'] ?? 'use_default'))),
            isHome: !empty($row['is_home']),
            moduleName: self::nullStr($row['module_name'] ?? null),
            sidebarPosition: (string) ($row['sidebar_position'] ?? 'default'),
            pageHeading: self::nullStr($row['page_heading'] ?? null),
            showPageHeading: !empty($row['show_page_heading']),
            pageHeadingTag: (string) ($row['page_heading_tag'] ?? 'h1'),
            metaTitle: self::nullStr($row['meta_title'] ?? null),
            metaDescription: self::nullStr($row['meta_description'] ?? null),
            metaRobots: self::nullStr($row['meta_robots'] ?? null) ?? 'index, follow',
            params: is_array($decoded) ? $decoded : [],
            menuLineageIds: (int) ($row['id'] ?? 0) > 0 ? [(int) $row['id']] : [],
            allowedProfileIds: self::nullStr($row['allowed_profile_ids'] ?? null),
            allowedAccessIds: self::nullStr($row['allowed_access_ids'] ?? null),
        );
    }

    /** @param list<int> $lineageIds */
    public function withLineageIds(array $lineageIds, bool $clearPageSpecificMeta = false): self
    {
        return new self(
            $this->id, $this->label, $this->targetType, $this->targetEntityId, $this->templateId,
            $this->routeUrl, $this->path, $this->languageCode, $this->viewAccess, $this->sortMode,
            $clearPageSpecificMeta ? false : $this->isHome, $this->moduleName, $this->sidebarPosition,
            $clearPageSpecificMeta ? null : $this->pageHeading,
            $clearPageSpecificMeta ? false : $this->showPageHeading, $this->pageHeadingTag,
            $clearPageSpecificMeta ? null : $this->metaTitle,
            $clearPageSpecificMeta ? null : $this->metaDescription, $this->metaRobots,
            $this->params, $lineageIds, $this->allowedProfileIds, $this->allowedAccessIds
        );
    }

    /** @return list<int> */
    public function effectiveLineageIds(): array
    {
        if ($this->menuLineageIds !== []) {
            return $this->menuLineageIds;
        }

        return $this->id > 0 ? [$this->id] : [];
    }

    public function menuItemId(): int { return $this->id; }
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

    private static function nullStr(mixed $val): ?string
    {
        if (!is_scalar($val)) {
            return null;
        }
        $str = trim((string) $val);

        return $str !== '' ? $str : null;
    }
}
