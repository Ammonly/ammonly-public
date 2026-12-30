<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\PageNodeInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;

/**
 * Tier-agnostic immutable Article / Blog Post node (`PageNodeInterface`) hydrated from `<prefix>mod_pages_records`.
 */
final readonly class CmsArticleNode implements PageNodeInterface
{
    private const array ALLOWED_INTRO_MODES = ['both', 'list_only', 'article_only', 'hidden'];
    private const array ALLOWED_INTRO_TAGS = ['callout', 'p_lead', 'blockquote', 'h2_lead'];
    private const array ALLOWED_INFO_POSITIONS = ['above', 'below', 'both', 'hidden'];

    public string $content;
    public string $introDisplayMode;
    public string $introTag;
    public string $infoBlockPosition;
    public ?string $iconClass;

    public function __construct(
        public int $id,
        public string $title,
        public string $slug,
        string $content,
        public ?string $excerpt = null,
        public ?int $categoryId = null,
        public string $languageCode = '*',
        public string $viewAccess = 'public',
        public ?int $templateId = null,
        public ?string $metaTitle = null,
        public ?string $metaDescription = null,
        public string $metaRobots = 'index, follow',
        public ?string $canonicalUrl = null,
        public string $schemaType = 'Article',
        public ?string $authorName = null,
        public ?string $imageUrl = null,
        public ?string $imageAlt = null,
        public ?string $publishUp = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        public string $sidebarPosition = 'default',
        public ?string $subtitle = null,
        public bool $showToc = false,
        public bool $isFeatured = false,
        public int $hits = 0,
        public ?string $tags = null,
        public ?string $layoutConfigJson = null,
        bool $alreadySanitized = false,
        string $introDisplayMode = 'both',
        string $introTag = 'callout',
        string $infoBlockPosition = 'above',
        ?string $iconClass = null,
        public ?string $displayOptionsJson = null,
        public ?string $allowedProfileIds = null,
        public ?string $allowedAccessIds = null,
        public ?string $formSchemaJson = null,
    ) {
        $this->content = $alreadySanitized ? $content : HtmlSanitizerService::sanitizeRichText($content);
        $this->introDisplayMode = self::choice($introDisplayMode, self::ALLOWED_INTRO_MODES, 'both');
        $this->introTag = self::choice($introTag, self::ALLOWED_INTRO_TAGS, 'callout');
        $this->infoBlockPosition = self::choice($infoBlockPosition, self::ALLOWED_INFO_POSITIONS, 'above');
        $sanIcon = MenuPresentationParamsDto::sanitizeIconClass($iconClass);
        $this->iconClass = $sanIcon !== '' ? $sanIcon : null;
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $cid = (int) ($row['category_id'] ?? 0);
        $tid = (int) ($row['template_id'] ?? 0);

        return new self(
            id: (int) ($row['id'] ?? 0),
            title: (string) ($row['title'] ?? ''),
            slug: (string) ($row['slug'] ?? ''),
            content: HtmlSanitizerService::sanitizeRichText((string) ($row['content'] ?? '')),
            excerpt: self::nullStr($row['excerpt'] ?? null),
            categoryId: $cid > 0 ? $cid : null,
            languageCode: self::nullStr($row['language_code'] ?? null) ?? '*',
            viewAccess: self::nullStr($row['view_access'] ?? null) ?? 'public',
            templateId: $tid > 0 ? $tid : null,
            metaTitle: self::nullStr($row['meta_title'] ?? null),
            metaDescription: self::nullStr($row['meta_description'] ?? null),
            metaRobots: self::nullStr($row['meta_robots'] ?? null) ?? 'index, follow',
            canonicalUrl: self::nullStr($row['canonical_url'] ?? null),
            schemaType: self::nullStr($row['schema_type'] ?? null) ?? 'Article',
            authorName: self::nullStr($row['author_name'] ?? null),
            imageUrl: self::nullStr($row['image_url'] ?? null),
            imageAlt: self::nullStr($row['image_alt'] ?? null),
            publishUp: self::nullStr($row['publish_up'] ?? null),
            createdAt: self::nullStr($row['created_at'] ?? null),
            updatedAt: self::nullStr($row['updated_at'] ?? null),
            sidebarPosition: self::nullStr($row['sidebar_position'] ?? null) ?? 'default',
            subtitle: self::nullStr($row['subtitle'] ?? null),
            showToc: !empty($row['show_toc']),
            isFeatured: !empty($row['is_featured']),
            hits: (int) ($row['hits'] ?? 0),
            tags: self::nullStr($row['tags'] ?? null),
            layoutConfigJson: self::nullStr($row['layout_config_json'] ?? null),
            alreadySanitized: true,
            introDisplayMode: (string) ($row['intro_display_mode'] ?? 'both'),
            introTag: (string) ($row['intro_tag'] ?? 'callout'),
            infoBlockPosition: (string) ($row['info_block_position'] ?? 'above'),
            iconClass: self::nullStr($row['icon_class'] ?? null),
            displayOptionsJson: self::nullStr($row['display_options_json'] ?? null),
            allowedProfileIds: self::nullStr($row['allowed_profile_ids'] ?? null),
            allowedAccessIds: self::nullStr($row['allowed_access_ids'] ?? null),
            formSchemaJson: self::nullStr($row['form_schema_json'] ?? null),
        );
    }

    public function withProcessedContent(string $processedHtml): self
    {
        return new self(
            $this->id, $this->title, $this->slug, $processedHtml, $this->excerpt, $this->categoryId,
            $this->languageCode, $this->viewAccess, $this->templateId, $this->metaTitle, $this->metaDescription,
            $this->metaRobots, $this->canonicalUrl, $this->schemaType, $this->authorName, $this->imageUrl,
            $this->imageAlt, $this->publishUp, $this->createdAt, $this->updatedAt, $this->sidebarPosition,
            $this->subtitle, $this->showToc, $this->isFeatured, $this->hits, $this->tags, $this->layoutConfigJson,
            true, $this->introDisplayMode, $this->introTag, $this->infoBlockPosition, $this->iconClass,
            $this->displayOptionsJson, $this->allowedProfileIds, $this->allowedAccessIds, $this->formSchemaJson
        );
    }

    public function shouldShowIntroInList(): bool
    {
        return $this->excerpt !== null
            && $this->excerpt !== ''
            && in_array($this->introDisplayMode, ['both', 'list_only'], true);
    }

    public function pageId(): int { return $this->id; }
    public function pageSlug(): string { return $this->slug; }
    public function pageTitle(): string { return $this->title; }
    public function pageExcerpt(): ?string { return $this->excerpt; }
    public function pageContent(): string { return $this->content; }
    public function pageCategoryId(): ?int { return $this->categoryId; }
    public function pageLanguageCode(): string { return $this->languageCode; }
    public function pageViewAccess(): string { return $this->viewAccess; }
    public function pageTemplateId(): ?int { return $this->templateId; }
    public function pageMetaTitle(): ?string { return $this->metaTitle; }
    public function pageMetaDescription(): ?string { return $this->metaDescription; }
    public function pageMetaRobots(): string { return $this->metaRobots; }
    public function pageCanonicalUrl(): ?string { return $this->canonicalUrl; }
    public function pageSchemaType(): string { return $this->schemaType; }
    public function pageAuthorName(): ?string { return $this->authorName; }
    public function pageImageUrl(): ?string { return $this->imageUrl; }
    public function pagePublishUp(): ?string { return $this->publishUp; }
    public function pageCreatedAt(): ?string { return $this->createdAt; }
    public function pageUpdatedAt(): ?string { return $this->updatedAt; }
    public function pageIconClass(): ?string { return $this->iconClass; }
    public function pageIntroDisplayMode(): string { return $this->introDisplayMode; }
    public function pageIntroTag(): string { return $this->introTag; }
    public function pageInfoBlockPosition(): string { return $this->infoBlockPosition; }
    public function pageHits(): int { return $this->hits; }
    public function pageDisplayOptionsJson(): ?string { return $this->displayOptionsJson; }

    /** @return list<string> */
    public function pageTags(): array
    {
        if ($this->tags === null || trim($this->tags) === '') {
            return [];
        }
        $trimmed = trim($this->tags);
        $rawList = (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']'))
            ? json_decode($trimmed, true)
            : preg_split('/[,;]+/', $trimmed);
        [$seen, $out] = [[], []];
        foreach (is_array($rawList) ? $rawList : [] as $item) {
            $clean = is_scalar($item) ? trim(strip_tags((string) $item)) : '';
            $key = mb_strtolower($clean, 'UTF-8');
            if ($clean !== '' && !isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = mb_substr($clean, 0, 64, 'UTF-8');
            }
        }

        return $out;
    }

    public function effectiveSidebarPosition(string $fallback = 'left'): string
    {
        return $this->sidebarPosition !== 'default' ? $this->sidebarPosition : $fallback;
    }

    /** @return array<string, mixed> */
    public function toAccessRow(): array
    {
        return [
            'id'                   => $this->id,
            'title'                => $this->title,
            'subtitle'             => $this->subtitle,
            'slug'                 => $this->slug,
            'category_id'          => $this->categoryId,
            'view_access'          => $this->viewAccess,
            'allowed_profile_ids'  => $this->allowedProfileIds,
            'allowed_access_ids'   => $this->allowedAccessIds,
            'tags'                 => $this->tags,
            'icon_class'           => $this->iconClass,
            'layout_config_json'   => $this->layoutConfigJson,
            'display_options_json' => $this->displayOptionsJson,
            'form_schema_json'     => $this->formSchemaJson,
        ];
    }

    /** @param list<string> $allowed */
    private static function choice(string $val, array $allowed, string $default): string
    {
        $clean = strtolower(trim($val));

        return in_array($clean, $allowed, true) ? $clean : $default;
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
